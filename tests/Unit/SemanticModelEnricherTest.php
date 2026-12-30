<?php

namespace DreamFactory\Core\Semantic\Tests\Unit;

use DreamFactory\Core\Database\Schema\RelationSchema;
use DreamFactory\Core\Database\Schema\TableSchema;
use DreamFactory\Core\Semantic\Enricher\SemanticModelEnricher;
use PHPUnit\Framework\TestCase;

class SemanticModelEnricherTest extends TestCase
{
    private static function model(): array
    {
        return ['tables' => [
            'orders' => ['columns' => [['name' => 'id'], ['name' => 'status'], ['name' => 'total'], ['name' => 'customer_id']]],
            'customers' => ['columns' => [['name' => 'id'], ['name' => 'email']]],
            'invoices' => ['columns' => [['name' => 'id'], ['name' => 'total']]],
        ]];
    }

    private static function entries(): array
    {
        return [
            ['kind' => 'term', 'name' => 'cancelled order', 'description' => null,
                'definition' => ['meaning' => 'Cancelled before shipping', 'maps_to' => ['table' => 'orders', 'field' => 'status', 'value' => 3]]],
            ['kind' => 'metric', 'name' => 'revenue', 'description' => 'Sum of order totals',
                'definition' => ['table' => 'orders', 'aggregates' => [['function' => 'SUM', 'field' => 'total']], 'unit' => 'USD', 'examples' => ['How much did we sell?']]],
            ['kind' => 'query', 'name' => 'customer by email', 'description' => null,
                'definition' => ['question' => 'Find a customer by email', 'table' => 'customers', 'fields' => ['id', 'email'], 'filter' => 'email = {email}',
                    'params' => [['name' => 'email', 'type' => 'string', 'required' => true]]]],
            ['kind' => 'note', 'name' => 'test orders', 'description' => null,
                'definition' => ['text' => 'Rows with total = 0 are test orders; exclude them from revenue.', 'severity' => 'warning', 'applies_to' => [['table' => 'orders', 'field' => 'total']]]],
            ['kind' => 'note', 'name' => 'currency', 'description' => null,
                'definition' => ['text' => 'All amounts are USD.', 'severity' => 'info']],
            // references a table this caller cannot see (absent from the model)
            ['kind' => 'metric', 'name' => 'payroll', 'description' => 'secret', 'definition' => ['table' => 'salaries', 'aggregates' => [['function' => 'SUM', 'field' => 'amount']]]],
            ['kind' => 'note', 'name' => 'salary caveat', 'description' => null, 'definition' => ['text' => 'secret note', 'severity' => 'warning', 'applies_to' => [['table' => 'salaries']]]],
            // stale: names a column that no longer exists
            ['kind' => 'query', 'name' => 'old', 'description' => null, 'definition' => ['question' => 'q', 'table' => 'orders', 'fields' => ['legacy_code']]],
        ];
    }

    public function testApprovedEntriesJoinTheModelWithRunnableHints(): void
    {
        $m = SemanticModelEnricher::apply(self::model(), self::entries(), 'db', true);
        $s = $m['semantics'];

        $this->assertSame(['term' => 'cancelled order', 'meaning' => 'Cancelled before shipping', 'table' => 'orders', 'field' => 'status', 'value' => 3], $s['glossary'][0], 'mapping is inlined, nulls dropped');
        $this->assertSame('{"3":"cancelled order"}', json_encode($m['tables']['orders']['columns'][1]['value_meanings']));

        $this->assertSame('aggregate_data', $s['metrics'][0]['run_with']['tool']);
        $this->assertSame(['table_name' => 'orders', 'aggregates' => [['function' => 'SUM', 'field' => 'total']]], $s['metrics'][0]['run_with']['arguments']);
        $this->assertSame('db', $s['metrics'][0]['run_with']['service']);
        $this->assertSame(['How much did we sell?'], $s['metrics'][0]['examples']);

        $this->assertSame('get_table_data', $s['verified_queries'][0]['run_with']['tool']);
        $this->assertSame('email = {email}', $s['verified_queries'][0]['run_with']['arguments']['filter']);
        $this->assertArrayNotHasKey('description', $s['verified_queries'][0], 'null description dropped');
        $this->assertStringContainsString('{param}', $s['guidance']);
        $this->assertStringNotContainsString('prefixed', $s['guidance'], 'tool style is the daemon\'s business');
    }

    public function testATermForAColumnIsItsMeaning(): void
    {
        $term = static fn (string $name, array $definition) => ['kind' => 'term', 'name' => $name, 'description' => null, 'definition' => $definition];
        $status = ['table' => 'orders', 'field' => 'status'];
        $columns = static fn (array ...$entries) => SemanticModelEnricher::apply(self::model(), $entries, 'db', true)['tables']['orders']['columns'];

        $column = $columns($term('order state', ['meaning' => 'Where the order is', 'maps_to' => $status]))[1];
        $this->assertSame('order state: Where the order is', $column['meaning']);
        $this->assertArrayNotHasKey('value_meanings', $column);

        $both = $columns($term('order state', ['meaning' => 'Where it is', 'maps_to' => $status]), $term('phase', ['maps_to' => $status]))[1];
        $this->assertSame('order state: Where it is; phase', $both['meaning']);

        // A filter or a value says something about some rows, not about the column.
        $some = $columns($term('open', ['meaning' => 'm', 'maps_to' => $status + ['filter' => 'status < 3']]))[1];
        $this->assertArrayNotHasKey('meaning', $some);
    }

    public function testEntriesAreTakenAsApprovedOnlyForThePreview(): void
    {
        $ids = new \ReflectionProperty(SemanticModelEnricher::class, 'asApproved');
        $this->assertSame([12, 15], SemanticModelEnricher::withApproved([12, '15', 12], static fn () => $ids->getValue()));
        $this->assertSame([], $ids->getValue());
        try {
            SemanticModelEnricher::withApproved([1], static fn () => throw new \RuntimeException('x'));
        } catch (\RuntimeException) {
        }
        $this->assertSame([], $ids->getValue());
    }

    public function testValueMeaningsIsAnObjectAndNullIsAValue(): void
    {
        $term = static fn (string $name, mixed $value) => ['kind' => 'term', 'name' => $name, 'description' => null,
            'definition' => ['meaning' => 'm', 'maps_to' => ['table' => 'orders', 'field' => 'status', 'value' => $value]]];
        $column = static fn (array $entries) => json_encode(SemanticModelEnricher::apply(self::model(), $entries, 'db', true)['tables']['orders']['columns'][1]['value_meanings']);
        $this->assertSame('{"0":"received","1":"in review"}', $column([$term('received', 0), $term('in review', 1)]));
        $this->assertSame('{"null":"undecided"}', $column([$term('undecided', null)]));

        $s = SemanticModelEnricher::apply(self::model(), [$term('undecided', null)], 'db', true)['semantics'];
        $this->assertSame(['term' => 'undecided', 'meaning' => 'm', 'table' => 'orders', 'field' => 'status', 'value' => null], $s['glossary'][0]);
    }

    public function testRelatedTablesAreResolvedByApiNames(): void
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
                return $this->tables[$name] ?? null;
            }
        };
        $resolve = SemanticModelEnricher::relatedResolver($service);
        $this->assertSame(['customers'], $resolve('orders', 'customer'));
        $this->assertSame(['customers'], $resolve('orders', '*'));
        $this->assertSame(['tbl_customers_by_customer_id'], $resolve('orders', 'tbl_customers_by_customer_id'), 'the database name reaches nothing');
    }

    public function testNotesBecomeWarningsAheadOfMetricsAndInfoNotesTrail(): void
    {
        $s = SemanticModelEnricher::apply(self::model(), self::entries(), 'db', true)['semantics'];
        $this->assertSame(['test orders (orders.total): Rows with total = 0 are test orders; exclude them from revenue.'], $s['warnings']);
        $this->assertSame(['currency: All amounts are USD.'], $s['notes']);
        $this->assertSame(['guidance', 'warnings', 'glossary', 'metrics', 'verified_queries', 'notes', 'other_tables', 'omitted'], array_keys($s));
    }

    public function testANameThatOnlyRepeatsTheTextIsNotSentTwice(): void
    {
        $lines = static fn (string $name, string $text, array $tables = ['orders']) => SemanticModelEnricher::apply(self::model(), [['kind' => 'note', 'name' => $name, 'description' => null,
            'definition' => ['text' => $text, 'severity' => 'warning', 'applies_to' => array_map(static fn ($t) => ['table' => $t], $tables)]]], 'db', true)['semantics']['warnings'];
        $text = "total is in basis points. Divide by 100\nto get percent.";
        foreach (['total is in basis points', 'Total is in basis points.', 'total is in basis poi…', 'total is in basis ...', 'total is in basis points. Divide by 100 to get'] as $name) {
            $this->assertSame(["orders: $text"], $lines($name, $text), $name);
        }
        $this->assertSame(["orders, invoices: $text"], $lines('total is in basis points', $text, ['orders', 'invoices']));
        $this->assertSame([$text], $lines('total is in basis points', $text, []));
        $this->assertSame(["basis points (orders): $text"], $lines('basis points', $text), 'a name of its own stays');
        $this->assertSame(["… (orders): $text"], $lines('…', $text));
    }

    public function testTablesWithoutDefinitionsAreListedSoTheAgentLooksThemUp(): void
    {
        $s = SemanticModelEnricher::apply(self::model(), self::entries(), 'db', true)['semantics'];
        $this->assertSame(['invoices'], $s['other_tables'], 'orders and customers are covered; invoices is not');
        $this->assertStringContainsString('other_tables', $s['guidance']);

        $many = ['tables' => []];
        for ($i = 0; $i < 70; $i++) {
            $many['tables']["t$i"] = ['columns' => [['name' => 'id']]];
        }
        $s = SemanticModelEnricher::apply($many, [['kind' => 'note', 'name' => 'n', 'description' => null, 'definition' => ['text' => 'x', 'severity' => 'info']]], 'db', true)['semantics'];
        $this->assertCount(61, $s['other_tables']);
        $this->assertSame('… 10 more', end($s['other_tables']));
    }

    public function testOutOfScopeAndStaleEntriesAreOmittedWithoutNames(): void
    {
        $s = SemanticModelEnricher::apply(self::model(), self::entries(), 'db', true)['semantics'];
        $this->assertSame(['revenue'], array_column($s['metrics'], 'name'), 'payroll references a table the caller cannot see');
        $this->assertSame(['customer by email'], array_column($s['verified_queries'], 'name'), 'old names a dropped column');
        $this->assertSame(3, $s['omitted']);
        $this->assertStringNotContainsString('payroll', json_encode($s));
        $this->assertStringNotContainsString('salaries', json_encode($s));
        $this->assertStringNotContainsString('secret note', json_encode($s));
    }

    public function testNothingApprovedLeavesTheModelUntouched(): void
    {
        $this->assertSame(self::model(), SemanticModelEnricher::apply(self::model(), [], 'db'));
        $onlyHidden = [['kind' => 'metric', 'name' => 'payroll', 'description' => null, 'definition' => ['table' => 'salaries', 'aggregates' => [['function' => 'SUM', 'field' => 'amount']]]]];
        $this->assertSame(self::model(), SemanticModelEnricher::apply(self::model(), $onlyHidden, 'db'));
    }

    /** An entry with no table reference: full readers, or anyone when an admin marked it service_wide. */
    public function testEntriesWithoutATableNeedFullReadOrServiceWide(): void
    {
        $entries = [
            ['kind' => 'note', 'name' => 'currency', 'description' => null, 'definition' => ['text' => 'All amounts are USD.', 'severity' => 'info']],
            ['kind' => 'term', 'name' => 'churn', 'description' => null, 'definition' => ['meaning' => 'Customers lost in a period']],
            ['kind' => 'note', 'name' => 'fiscal year', 'description' => null, 'definition' => ['text' => 'FY starts in July.', 'severity' => 'info', 'service_wide' => true]],
            ['kind' => 'metric', 'name' => 'revenue', 'description' => null, 'definition' => ['table' => 'orders', 'aggregates' => [['function' => 'SUM', 'field' => 'total']]]],
        ];
        $partial = SemanticModelEnricher::apply(self::model(), $entries, 'db', false)['semantics'];
        $this->assertSame(['fiscal year: FY starts in July.'], $partial['notes']);
        $this->assertArrayNotHasKey('glossary', $partial, 'churn has no table and is not service_wide');
        $this->assertSame(2, $partial['omitted']);
        $this->assertStringNotContainsString('USD', json_encode($partial));

        $full = SemanticModelEnricher::apply(self::model(), $entries, 'db', true)['semantics'];
        $this->assertSame(['currency: All amounts are USD.', 'fiscal year: FY starts in July.'], $full['notes']);
        $this->assertSame(['churn'], array_column($full['glossary'], 'term'));
        $this->assertArrayNotHasKey('omitted', $full);
    }

    public function testTablesReachedThroughRelatedAreScoped(): void
    {
        $entries = [['kind' => 'query', 'name' => 'orders with pay', 'description' => null,
            'definition' => ['question' => 'q', 'table' => 'orders', 'fields' => ['id'], 'related' => 'salaries_by_order_id']]];
        $resolve = static fn (string $t, string $rel) => ['salaries_by_order_id' => ['salaries']][$rel] ?? [$rel];
        $s = SemanticModelEnricher::apply(self::model(), $entries, 'db', true, $resolve)['semantics'] ?? null;
        $this->assertNull($s, 'salaries is not in the caller\'s model, so the query is left out');

        $entries[0]['definition']['related'] = 'customers_by_customer_id';
        $resolve = static fn (string $t, string $rel) => ['customers_by_customer_id' => ['customers']][$rel] ?? [$rel];
        $s = SemanticModelEnricher::apply(self::model(), $entries, 'db', true, $resolve)['semantics'];
        $this->assertSame(['orders with pay'], array_column($s['verified_queries'], 'name'));
    }

    /** Visibility comes from the model received: a column an earlier enricher hid counts as gone. */
    public function testColumnsRemovedFromTheModelHideTheEntriesThatNameThem(): void
    {
        $model = self::model();
        $model['tables']['orders']['columns'] = [['name' => 'id'], ['name' => 'total']]; // status hidden by a contract
        $s = SemanticModelEnricher::apply($model, self::entries(), 'db', true)['semantics'];
        $this->assertArrayNotHasKey('glossary', $s, 'the term on orders.status is left out');
        $columns = SemanticModelEnricher::apply($model, self::entries(), 'db', true)['tables']['orders']['columns'];
        $this->assertSame([], array_filter($columns, static fn ($c) => isset($c['value_meanings'])));
    }

    /** A bad row stored before validation existed must not erase the block (df-core drops a throwing enricher). */
    public function testAMalformedStoredEntryCostsOnlyItself(): void
    {
        $entries = self::entries();
        $entries[] = ['kind' => 'term', 'name' => 'listy', 'description' => null,
            'definition' => ['meaning' => 'm', 'maps_to' => ['table' => 'orders', 'field' => 'status', 'value' => ['a', 'b']]]];
        $entries[] = ['kind' => 'metric', 'name' => 'broken', 'description' => ['x'], 'definition' => ['table' => 'orders']];
        $m = SemanticModelEnricher::apply(self::model(), $entries, 'db', true);
        $this->assertSame(['revenue'], array_column($m['semantics']['metrics'], 'name'));
        $this->assertContains('cancelled order', array_column($m['semantics']['glossary'], 'term'));
    }
}
