<?php

namespace DreamFactory\Core\Semantic\Tests\Unit;

use DreamFactory\Core\Database\Schema\RelationSchema;
use DreamFactory\Core\Database\Schema\TableSchema;
use DreamFactory\Core\Semantic\SchemaCheck;
use DreamFactory\Core\Semantic\Visibility;
use PHPUnit\Framework\TestCase;

class VisibilityTest extends TestCase
{
    private const RELATIONS = ['members' => ['claims_by_member_id' => ['claims'], 'ssn_vault_by_member_id' => ['ssn_vault'], 'plans_by_link' => ['plans', 'ssn_vault']], 'claims' => ['members' => ['members']]];

    /** @param string[] $components what the role has GET on */
    private static function role(array $components, bool $relations = true): Visibility
    {
        return new Visibility(false, static fn (string $c) => in_array($c, $components, true), $relations ? static fn (string $t) => self::RELATIONS[$t] ?? null : null);
    }

    public function testAnEntryIsVisibleWhenEveryTableItNamesIsReadable(): void
    {
        $role = self::role(['_table/members', '_schema/claims']);
        $metric = static fn (string $table) => ['table' => $table, 'aggregates' => [['function' => 'COUNT', 'field' => '*']]];
        $this->assertTrue($role->seesEntry('metric', $metric('members')));
        $this->assertTrue($role->seesEntry('metric', $metric('claims')), '_schema/{table} is enough, as for DreamFactory\'s own _schema listing');
        $this->assertFalse($role->seesEntry('metric', $metric('ssn_vault')));
        $this->assertFalse($role->seesEntry('term', ['meaning' => 'm', 'maps_to' => ['table' => 'ssn_vault']]));
        $this->assertTrue($role->seesEntry('note', ['text' => 't', 'applies_to' => [['table' => 'members'], ['table' => 'claims', 'field' => 'id']]]));
        $this->assertFalse($role->seesEntry('note', ['text' => 't', 'applies_to' => [['table' => 'members'], ['table' => 'ssn_vault']]]));
    }

    public function testAnEntryWithoutATableIsVisibleToAll(): void
    {
        $role = self::role([]);
        $this->assertTrue($role->seesEntry('note', ['text' => 't']));
        $this->assertTrue($role->seesEntry('term', ['meaning' => 'm']));
    }

    public function testTablesReachedThroughRelatedCount(): void
    {
        $query = static fn (string $related) => ['question' => 'q', 'table' => 'members', 'related' => $related];
        $role = self::role(['_table/members', '_table/claims', '_table/plans']);
        $this->assertTrue($role->seesEntry('query', $query('claims_by_member_id')));
        foreach (['ssn_vault_by_member_id', 'claims_by_member_id, ssn_vault_by_member_id', 'plans_by_link', '*', 'nope'] as $related) {
            $this->assertFalse($role->seesEntry('query', $query($related)), $related);
        }
        $this->assertTrue(self::role(['_table/members', '_table/claims', '_table/plans', '_table/ssn_vault'])->seesEntry('query', $query('*')));

        $offline = self::role(['_table/members', '_table/claims'], false);
        $this->assertFalse($offline->seesEntry('query', $query('claims_by_member_id')), 'where it leads cannot be told');
        $this->assertTrue($offline->seesEntry('query', ['question' => 'q', 'table' => 'members']));
    }

    public function testAMalformedStoredEntryIsHidden(): void
    {
        $this->assertFalse(self::role(['_table/members'])->seesEntry('metric', ['table' => 'members', 'aggregates' => [], 'group_by' => 'status']));
        $this->assertFalse(self::role(['_table/members'])->seesEntry('query', ['table' => 'members', 'related' => ['x']]));
    }

    public function testAnUnreadableTableLooksLikeAMissingOne(): void
    {
        $columnsOf = self::role(['_table/members'])->columnsOf(static fn (string $t) => ['members' => ['id'], 'ssn_vault' => ['ssn'], 'Members' => 'members', 'tbl_vault' => 'ssn_vault'][$t] ?? null);
        $this->assertSame(['table ssn_vault does not exist'], SchemaCheck::issues(['ssn_vault' => ['nope']], $columnsOf));
        $this->assertSame(['table gone does not exist'], SchemaCheck::issues(['gone' => ['nope']], $columnsOf));
        $this->assertSame(['column members.nope does not exist'], SchemaCheck::issues(['members' => ['id', 'nope']], $columnsOf));

        $byDatabaseName = self::role(['_table/tbl_vault'])->columnsOf(static fn () => 'ssn_vault');
        $this->assertNull($byDatabaseName('tbl_vault'), 'the API name of a hidden table is not given away');
    }

    public function testEachTableIsLookedUpOnceAndNoneForAFullReader(): void
    {
        $asked = [];
        $count = static function (string $c) use (&$asked): bool {
            $asked[] = $c;

            return false;
        };
        $role = new Visibility(false, $count);
        for ($i = 0; $i < 3; $i++) {
            $this->assertFalse($role->seesTable('claims'));
        }
        $this->assertSame(['_schema/claims', '_table/claims'], $asked);

        $asked = [];
        $full = new Visibility(true, $count);
        $this->assertTrue($full->seesEntry('query', ['question' => 'q', 'table' => 'claims', 'related' => '*']));
        $this->assertTrue($full->seesRelationship('claims', 'nope'));
        $this->assertSame([], $asked);
    }

    public function testFullAccessIsAWildcardWithoutExceptions(): void
    {
        $covers = static fn (array $rules, array $may) => Visibility::coversEveryTable('claims', static fn (string $c) => in_array($c, $may, true),
            array_map(static fn (string $c, int $mask) => ['service' => 'claims', 'component' => $c, 'verb_mask' => $mask], array_keys($rules), $rules));
        $this->assertTrue($covers(['_table/*' => 1], ['_table/*']));
        $this->assertTrue($covers(['_schema/*' => 31, '_schema/members' => 1], ['_schema/*']));
        $this->assertTrue($covers(['_table/*' => 1, '_table/ssn_vault' => 0, '_schema/*' => 1], ['_table/*', '_schema/*']), 'the other wildcard covers it');
        $this->assertFalse($covers(['_schema' => 1, '_table/members' => 1], []));
        $this->assertFalse($covers(['_table/*' => 1, '_table/ssn_vault' => 0], ['_table/*']));
        $this->assertFalse($covers(['_table/*' => 1, '_table/hr_*' => 8], ['_table/*']));
    }

    public function testRelationsUseApiNamesAndTellAFailureFromNone(): void
    {
        $orders = new TableSchema(['name' => 'tbl_orders', 'alias' => 'orders']);
        $orders->addRelation(new RelationSchema(['name' => 'tbl_customers_by_customer_id', 'alias' => 'customer', 'type' => RelationSchema::BELONGS_TO, 'field' => ['customer_id'], 'ref_table' => 'tbl_customers', 'ref_field' => ['id']]));
        $service = new class(['tbl_orders' => $orders, 'tbl_customers' => new TableSchema(['name' => 'tbl_customers', 'alias' => 'customers'])]) {
            public function __construct(private array $tables)
            {
            }

            public function getTableNames(): array
            {
                return $this->tables;
            }

            public function getTableSchema(string $name): ?TableSchema
            {
                return $name === 'tbl_customers' ? throw new \RuntimeException('offline') : $this->tables[$name] ?? null;
            }
        };
        $relations = SchemaCheck::relations($service);
        $this->assertSame(['customer' => ['customers']], $relations('orders'));
        $this->assertNull($relations('customers'));
        $this->assertNull($relations('nope'));
    }
}
