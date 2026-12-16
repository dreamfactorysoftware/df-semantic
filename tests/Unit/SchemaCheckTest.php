<?php

namespace DreamFactory\Core\Semantic\Tests\Unit;

use DreamFactory\Core\Database\Schema\ColumnSchema;
use DreamFactory\Core\Database\Schema\TableSchema;
use DreamFactory\Core\Exceptions\ServiceUnavailableException;
use DreamFactory\Core\Semantic\SchemaCheck;
use PHPUnit\Framework\TestCase;

class SchemaCheckTest extends TestCase
{
    public function testReportsMissingTablesAndColumns(): void
    {
        $schema = ['orders' => ['id', 'status', 'total']];
        $columnsOf = static fn (string $t) => $schema[$t] ?? null;

        $this->assertSame([], SchemaCheck::issues(['orders' => ['status', 'total']], $columnsOf));
        $this->assertSame(
            ['column orders.amount does not exist', 'table refunds does not exist'],
            SchemaCheck::issues(['orders' => ['amount'], 'refunds' => ['id']], $columnsOf)
        );
    }

    /** Entries name tables and columns as the API does: the alias when there is one, in the exact case. */
    public function testOnlyTheApiNameIsAcceptedAndTheMessageGivesIt(): void
    {
        $columnsOf = SchemaCheck::forService(self::service());
        $this->assertSame([], SchemaCheck::issues(['first_table' => ['state'], 'Order Details' => ['Unit Price'], '2024' => ['id']], $columnsOf));
        $this->assertSame(["table aaa does not exist under that name; the API calls it 'first_table'"], SchemaCheck::issues(['aaa' => []], $columnsOf));
        $this->assertSame(["table order details does not exist under that name; the API calls it 'Order Details'"], SchemaCheck::issues(['order details' => []], $columnsOf));
        $this->assertSame(
            ["column first_table.status does not exist under that name; the API calls it 'state'", "column first_table.STATE does not exist under that name; the API calls it 'state'", 'column first_table.nope does not exist'],
            SchemaCheck::issues(['first_table' => ['status', 'STATE', 'nope']], $columnsOf)
        );
        $this->assertSame(['table nope does not exist'], SchemaCheck::issues(['nope' => []], $columnsOf));
    }

    public function testAnUnreachableDatabaseIsNotASchemaProblem(): void
    {
        $down = new class {
            public function getName(): string
            {
                return 'crm';
            }

            public function getTableNames(): array
            {
                throw new \RuntimeException('SQLSTATE[08006] [7] connection to server at "pg" failed');
            }
        };
        $this->expectException(ServiceUnavailableException::class);
        SchemaCheck::issues(['orders' => []], SchemaCheck::forService($down));
    }

    private static function service(): object
    {
        $table = static function (string $name, array $columns, ?string $alias = null): TableSchema {
            $t = new TableSchema(['name' => $name, 'alias' => $alias]);
            foreach ($columns as $column => $columnAlias) {
                $t->addColumn(new ColumnSchema(['name' => (string) $column, 'alias' => $columnAlias]));
            }

            return $t;
        };

        return new class(['aaa' => $table('aaa', ['id' => null, 'status' => 'state'], 'first_table'), 'order details' => $table('Order Details', ['Unit Price' => null]), '2024' => $table('2024', ['id' => null])]) {
            public function __construct(private array $tables)
            {
            }

            public function getName(): string
            {
                return 'crm';
            }

            public function getTableNames(): array
            {
                return $this->tables;
            }

            public function getTableSchema(string $name): ?TableSchema
            {
                return $this->tables[strtolower($name)] ?? null;
            }
        };
    }
}
