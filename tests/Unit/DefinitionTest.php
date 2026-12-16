<?php

namespace DreamFactory\Core\Semantic\Tests\Unit;

use DreamFactory\Core\Semantic\Definition;
use DreamFactory\Core\Semantic\InvalidDefinition;
use PHPUnit\Framework\TestCase;

class DefinitionTest extends TestCase
{
    private static function errors(string $kind, mixed $def): array
    {
        try {
            Definition::normalize($kind, $def);
        } catch (InvalidDefinition $e) {
            return $e->errors;
        }
        self::fail('expected InvalidDefinition');
    }

    public function testTermNormalisesAndReferencesItsMapping(): void
    {
        $def = Definition::normalize('term', [
            'meaning' => ' An order that was cancelled before shipping ',
            'synonyms' => ['cancelled', ' ', 'voided'],
            'maps_to' => ['table' => 'orders', 'field' => 'status', 'value' => 3],
        ]);
        $this->assertSame('An order that was cancelled before shipping', $def['meaning']);
        $this->assertSame(['cancelled', 'voided'], $def['synonyms']);
        $this->assertSame(['table' => 'orders', 'field' => 'status', 'value' => 3], $def['maps_to']);
        $this->assertSame(['orders' => ['status']], Definition::references('term', $def));
    }

    public function testMetricMatchesAggregateDataArguments(): void
    {
        $def = Definition::normalize('metric', [
            'table' => 'orders',
            'aggregates' => [['function' => 'sum', 'field' => 'total', 'alias' => 'revenue'], ['function' => 'COUNT', 'field' => '*']],
            'filter' => 'created_date >= {since}',
            'group_by' => ['customer_id'],
            'params' => [['name' => 'since', 'type' => 'date']],
            'unit' => 'USD',
        ]);
        $this->assertSame('SUM', $def['aggregates'][0]['function']);
        $this->assertSame(['name' => 'since', 'type' => 'date', 'required' => true], $def['params'][0]);
        $this->assertSame(['orders' => ['total', 'customer_id']], Definition::references('metric', $def), '* and filter text are not column references');
    }

    public function testQueryDefinition(): void
    {
        $def = Definition::normalize('query', ['question' => 'Top customers', 'table' => 'customers', 'fields' => ['id', 'email'], 'order' => 'id desc', 'limit' => '10']);
        $this->assertSame(10, $def['limit']);
        $this->assertArrayNotHasKey('params', $def);
        $this->assertSame(['customers' => ['id', 'email']], Definition::references('query', $def));
    }

    public function testEveryProblemIsReported(): void
    {
        $this->assertSame(['kind must be one of: term, metric, query, note'], self::errors('widget', []));
        $this->assertContains('meaning is required', self::errors('term', []));
        $errs = self::errors('metric', ['table' => ' ', 'aggregates' => [['function' => 'MEDIAN', 'field' => '*']]]);
        $this->assertContains('table must be a table name', $errs);
        $this->assertContains('aggregates[0].function must be one of SUM, COUNT, AVG, MIN, MAX', $errs);
        $this->assertContains('aggregates[0]: * only works with COUNT', $errs);
        $this->assertContains('maps_to.value needs maps_to.field', self::errors('term', ['meaning' => 'm', 'maps_to' => ['table' => 't', 'value' => 1]]));
        $this->assertContains('limit must be 1..1000', self::errors('query', ['question' => 'q', 'table' => 't', 'limit' => 5000]));
    }

    /** Whether a name exists is the schema check's business; only unusable text is refused here. */
    public function testAnyTableAndColumnNameADatabaseAllowsIsAccepted(): void
    {
        foreach (['Order Details', 'gl-entries', '2024_claims', 'cost$', 'Überweisung', 'dbo.orders', "it's (old)"] as $n) {
            $this->assertSame(['table' => $n, 'field' => $n], Definition::normalize('term', ['meaning' => 'm', 'maps_to' => ['table' => $n, 'field' => $n]])['maps_to']);
            $metric = Definition::normalize('metric', ['table' => $n, 'aggregates' => [['function' => 'SUM', 'field' => $n]], 'group_by' => [$n]]);
            $this->assertSame([$n, $n, [$n]], [$metric['table'], $metric['aggregates'][0]['field'], $metric['group_by']]);
            $this->assertSame([$n], Definition::normalize('query', ['question' => 'q', 'table' => $n, 'fields' => [$n]])['fields']);
            $this->assertSame([['table' => $n, 'field' => $n]], Definition::normalize('note', ['text' => 't', 'applies_to' => [['table' => $n, 'field' => $n]]])['applies_to']);
        }
        foreach (['', '  ', "a\nb", "a\x00b"] as $n) {
            $this->assertContains('maps_to needs a table', self::errors('term', ['meaning' => 'm', 'maps_to' => ['table' => $n]]));
            $this->assertContains('fields[0] must be a column name', self::errors('query', ['question' => 'q', 'table' => 't', 'fields' => [$n]]));
            $this->assertContains('group_by[0] must be a column name', self::errors('metric', ['table' => 't', 'aggregates' => [['function' => 'COUNT', 'field' => '*']], 'group_by' => [$n]]));
        }
    }

    public function testEmptyColumnListsAreLeftOut(): void
    {
        $this->assertArrayNotHasKey('fields', Definition::normalize('query', ['question' => 'q', 'table' => 't', 'fields' => []]));
        $this->assertArrayNotHasKey('group_by', Definition::normalize('metric', ['table' => 't', 'aggregates' => [['function' => 'COUNT', 'field' => '*']], 'group_by' => []]));
    }

    public function testParamsCannotBeOptional(): void
    {
        $query = static fn (array $param) => ['question' => 'q', 'table' => 't', 'filter' => 'a = {a}', 'params' => [['name' => 'a'] + $param]];
        $this->assertStringContainsString('params[0] (a) cannot be optional', implode('; ', self::errors('query', $query(['required' => false]))));
        $this->assertTrue(Definition::normalize('query', $query(['required' => true]))['params'][0]['required']);
        $this->assertTrue(Definition::normalize('query', $query([]))['params'][0]['required']);
    }

    public function testNoteDefinition(): void
    {
        $def = Definition::normalize('note', ['text' => ' departments has test rows ', 'applies_to' => [['table' => 'departments', 'field' => 'dept_no']]]);
        $this->assertSame(['text' => 'departments has test rows', 'severity' => 'warning', 'applies_to' => [['table' => 'departments', 'field' => 'dept_no']]], $def, 'warning is the default severity');
        $this->assertSame(['departments' => ['dept_no']], Definition::references('note', $def));

        $info = Definition::normalize('note', ['text' => 'Amounts are USD', 'severity' => 'INFO']);
        $this->assertSame(['text' => 'Amounts are USD', 'severity' => 'info'], $info);
        $this->assertSame([], Definition::references('note', $info), 'a note without applies_to is global');

        $this->assertContains('text is required', self::errors('note', ['severity' => 'warning']));
        $this->assertContains('severity must be one of info, warning', self::errors('note', ['text' => 't', 'severity' => 'fatal']));
        $this->assertContains('applies_to[0] needs a table', self::errors('note', ['text' => 't', 'applies_to' => [['field' => 'x']]]));
    }

    public function testExamplesAreKeptOnMetricsAndQueries(): void
    {
        $def = Definition::normalize('metric', ['table' => 'orders', 'aggregates' => [['function' => 'COUNT', 'field' => '*']], 'examples' => [' How many orders? ', '', 'Order count']]);
        $this->assertSame(['How many orders?', 'Order count'], $def['examples']);
        $this->assertArrayNotHasKey('examples', Definition::normalize('query', ['question' => 'q', 'table' => 't', 'examples' => []]));
        $this->assertContains('examples must be a list of strings', self::errors('query', ['question' => 'q', 'table' => 't', 'examples' => 'nope']));
    }

    public function testParamsAndPlaceholdersMustAgree(): void
    {
        $errs = self::errors('query', ['question' => 'q', 'table' => 't', 'filter' => 'region = {region}', 'params' => [['name' => 'since', 'type' => 'date']]]);
        $this->assertContains('filter uses {region} but no param declares it', $errs);
        $this->assertContains('param since is declared but the filter never uses {since}', $errs);
        $this->assertContains('params[0].type must be one of string, number, integer, boolean, date', self::errors('query', ['question' => 'q', 'table' => 't', 'filter' => 'a = {a}', 'params' => [['name' => 'a', 'type' => 'blob']]]));
    }

    /** A list or object where text or a single value belongs is a 400, never cast to "Array". */
    public function testNonTextValuesAreValidationErrors(): void
    {
        $this->assertContains('maps_to.value must be a single value (string, number, boolean or null)',
            self::errors('term', ['meaning' => 'm', 'maps_to' => ['table' => 'orders', 'field' => 'status', 'value' => ['a', 'b']]]));
        $this->assertContains('meaning must be text', self::errors('term', ['meaning' => ['x']]));
        $this->assertContains('maps_to.filter must be text', self::errors('term', ['meaning' => 'm', 'maps_to' => ['table' => 'orders', 'filter' => ['x']]]));
        $this->assertContains('filter must be text', self::errors('query', ['question' => 'q', 'table' => 't', 'filter' => ['a' => 1]]));
        $this->assertContains('order must be text', self::errors('query', ['question' => 'q', 'table' => 't', 'order' => ['id']]));
        $this->assertContains('fields[0] must be text', self::errors('query', ['question' => 'q', 'table' => 't', 'fields' => [['id']]]));
        $this->assertContains('group_by[0] must be text', self::errors('metric', ['table' => 't', 'aggregates' => [['function' => 'COUNT', 'field' => '*']], 'group_by' => [['a']]]));
        $this->assertContains('aggregates[0].field must be text', self::errors('metric', ['table' => 't', 'aggregates' => [['function' => 'SUM', 'field' => ['a']]]]));
        $this->assertContains('aggregates[0].alias must be text', self::errors('metric', ['table' => 't', 'aggregates' => [['function' => 'SUM', 'field' => 'a', 'alias' => ['x']]]]));
        $this->assertContains('unit must be text', self::errors('metric', ['table' => 't', 'aggregates' => [['function' => 'COUNT', 'field' => '*']], 'unit' => ['USD']]));
        $this->assertContains('synonyms[0] must be text', self::errors('term', ['meaning' => 'm', 'synonyms' => [['x']]]));
        $this->assertContains('severity must be text', self::errors('note', ['text' => 't', 'severity' => ['warning']]));
        $this->assertContains('params[0].description must be text', self::errors('query', ['question' => 'q', 'table' => 't', 'filter' => 'a = {a}', 'params' => [['name' => 'a', 'description' => ['x']]]]));
        $this->assertContains('params[0].name must be text', self::errors('query', ['question' => 'q', 'table' => 't', 'params' => [['name' => ['a']]]]));

        $ok = Definition::normalize('term', ['meaning' => 'm', 'maps_to' => ['table' => 'orders', 'field' => 'status', 'value' => 3]]);
        $this->assertSame(3, $ok['maps_to']['value'], 'scalars keep their type');
    }

    public function testLimitAndOffsetAreReservedParamNames(): void
    {
        foreach (['limit', 'offset', 'Limit'] as $name) {
            $errs = self::errors('query', ['question' => 'q', 'table' => 't', 'filter' => "id > {{$name}}", 'params' => [['name' => $name, 'type' => 'integer']]]);
            $this->assertStringContainsString("params[0].name '$name' is reserved", implode('; ', $errs));
        }
    }

    public function testServiceWideIsAnAdminFlagOnTermsAndNotes(): void
    {
        $this->assertSame(['text' => 't', 'severity' => 'info', 'service_wide' => true], Definition::normalize('note', ['text' => 't', 'severity' => 'info', 'service_wide' => true]));
        $this->assertSame(['meaning' => 'm', 'service_wide' => true], Definition::normalize('term', ['meaning' => 'm', 'service_wide' => true]));
        $this->assertSame(['meaning' => 'm'], Definition::normalize('term', ['meaning' => 'm', 'service_wide' => false]), 'false is the default and is not stored');
        $this->assertContains('service_wide must be true or false', self::errors('note', ['text' => 't', 'service_wide' => 'yes']));
        $this->assertArrayNotHasKey('service_wide', Definition::normalize('metric', ['table' => 't', 'aggregates' => [['function' => 'COUNT', 'field' => '*']], 'service_wide' => true]));
    }

    public function testRelatedTablesAreReferencesWhenResolved(): void
    {
        $def = Definition::normalize('query', ['question' => 'q', 'table' => 'orders', 'fields' => ['id'], 'related' => 'customers_by_customer_id, items_by_order_id']);
        $this->assertSame(['orders' => ['id']], Definition::references('query', $def), 'no resolver: related names are not tables');
        $resolve = static fn (string $table, string $rel) => ['customers_by_customer_id' => ['customers'], 'items_by_order_id' => ['order_items', 'products']][$rel] ?? [$rel];
        $this->assertSame(['orders' => ['id'], 'customers' => [], 'order_items' => [], 'products' => []], Definition::references('query', $def, $resolve));
    }

    public function testANullValueWithoutAFieldCountsAsLeftOut(): void
    {
        $def = Definition::normalize('term', ['meaning' => 'm', 'maps_to' => ['table' => 't', 'field' => null, 'value' => null, 'filter' => null]]);
        $this->assertSame(['table' => 't'], $def['maps_to']);
        $def = Definition::normalize('term', ['meaning' => 'm', 'maps_to' => ['table' => 't', 'field' => 'f', 'value' => null]]);
        $this->assertSame(['table' => 't', 'field' => 'f', 'value' => null], $def['maps_to']);
    }

    public function testColumnNamesWithADotAreCheckedAndAStarIsNotAColumn(): void
    {
        $this->assertSame(['t' => ['a.b']], Definition::references('term', ['maps_to' => ['table' => 't', 'field' => 'a.b']]));
        foreach ([['term', ['meaning' => 'm', 'maps_to' => ['table' => 't', 'field' => '*']]],
                     ['note', ['text' => 'x', 'applies_to' => [['table' => 't', 'field' => '*']]]]] as [$kind, $def]) {
            try {
                Definition::normalize($kind, $def);
                $this->fail("$kind accepted *");
            } catch (\Throwable $e) {
                $this->assertStringContainsString('must be a column name', $e->getMessage());
            }
        }
    }
}
