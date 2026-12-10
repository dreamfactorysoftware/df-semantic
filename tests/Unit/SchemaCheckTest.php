<?php

namespace DreamFactory\Core\Semantic\Tests\Unit;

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
}
