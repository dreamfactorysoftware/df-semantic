<?php

namespace DreamFactory\Core\Semantic\Tests\Unit;

use DreamFactory\Core\Semantic\Definition;
use DreamFactory\Core\Semantic\DryRun;
use DreamFactory\Core\Semantic\EntryRequest;
use DreamFactory\Core\Semantic\InvalidDefinition;
use PHPUnit\Framework\TestCase;

class EntryRequestTest extends TestCase
{
    private static function build(string $kind, array $def, array $values = [], int $limit = 10, bool $aggregates = true): array
    {
        return EntryRequest::build('claims', $kind, Definition::normalize($kind, $def), $values, $limit, $aggregates);
    }

    private static function term(array $map): array
    {
        return self::build('term', ['meaning' => 'm', 'maps_to' => $map + ['table' => 'claims']])['query'];
    }

    private function assertRefused(string $message, callable $build): void
    {
        try {
            $build();
        } catch (InvalidDefinition $e) {
            $this->assertSame($message, $e->getMessage());

            return;
        }
        $this->fail("expected: $message");
    }

    public function testAMetricAsksForItsGroupsThenItsAggregates(): void
    {
        $def = [
            'table' => 'claims',
            'aggregates' => [
                ['function' => 'sum', 'field' => 'paid_cents', 'alias' => 'paid'], ['function' => 'COUNT', 'field' => '*'], ['function' => 'COUNT', 'field' => 'denial_code'],
                ['function' => 'AVG', 'field' => 'billed_cents'], ['function' => 'MIN', 'field' => 'Sent On'], ['function' => 'MAX', 'field' => 'Sent On'],
            ],
            'group_by' => ['status', 'state'],
            'filter' => '(status = 2) and (service_date >= {since})',
            'params' => [['name' => 'since', 'type' => 'date']],
        ];
        $this->assertSame([
            'method' => 'GET',
            'path' => 'claims/_table/claims',
            'query' => [
                'fields' => 'status,state,SUM(paid_cents),COUNT(*),COUNT(denial_code),AVG(billed_cents),MIN(Sent On),MAX(Sent On)',
                'filter' => "(status = 2) and (service_date >= '2026-01-01')",
                'group' => 'status,state',
                'order' => 'status,state',
                'limit' => 10,
            ],
            'columns' => [
                ['key' => 'status', 'label' => 'status', 'aggregate' => false], ['key' => 'state', 'label' => 'state', 'aggregate' => false],
                ['key' => 'SUM_paid_cents', 'label' => 'paid', 'aggregate' => true], ['key' => 'COUNT_ALL', 'label' => 'Count', 'aggregate' => true], ['key' => 'COUNT_denial_code', 'label' => 'Count of denial_code', 'aggregate' => true],
                ['key' => 'AVG_billed_cents', 'label' => 'Average billed_cents', 'aggregate' => true], ['key' => 'MIN_Sent_On', 'label' => 'Smallest Sent On', 'aggregate' => true], ['key' => 'MAX_Sent_On', 'label' => 'Largest Sent On', 'aggregate' => true],
            ],
        ], self::build('metric', $def, ['since' => '2026-01-01']));
    }

    /** The service returns a column asked for twice once, so it is named once. */
    public function testRepeatedColumnsAreNamedOnce(): void
    {
        $r = self::build('metric', ['table' => 't', 'aggregates' => [['function' => 'COUNT', 'field' => '*', 'alias' => 'a'], ['function' => 'COUNT', 'field' => '*', 'alias' => 'b']], 'group_by' => ['2024', '2024']]);
        $this->assertSame('2024,COUNT(*)', $r['query']['fields']);
        $this->assertSame([['key' => '2024', 'label' => '2024', 'aggregate' => false], ['key' => 'COUNT_ALL', 'label' => 'a', 'aggregate' => true]], $r['columns']);
        $this->assertSame('2024', $r['query']['order'], 'some databases refuse a column ordered by twice');
    }

    /** PostgreSQL folds and cuts the names df-sqldb gives aggregates; a group column keeps its name. */
    public function testKeysAreTheOnesTheDatabaseReturns(): void
    {
        $long = str_repeat('Paid', 20);
        $def = Definition::normalize('metric', ['table' => 't', 'aggregates' => [['function' => 'COUNT', 'field' => '*'], ['function' => 'SUM', 'field' => 'Paid-Größe'], ['function' => 'MAX', 'field' => $long]], 'group_by' => ['Plan']]);
        $keys = static fn (bool $lower) => array_column(EntryRequest::build('claims', 'metric', $def, [], 10, true, $lower)['columns'], 'key');
        $this->assertSame(['Plan', 'COUNT_ALL', 'SUM_Paid_Gr____e', "MAX_$long"], $keys(false));
        $this->assertSame(['Plan', 'count_all', 'sum_paid_gr____e', substr('max_' . strtolower($long), 0, 63)], $keys(true));
    }

    public function testGroupsAreOrderedWhereTheirColumnsCanBe(): void
    {
        $query = static fn (array $more, bool $aggregates = true) => EntryRequest::read('metric', $more + ['table' => 't', 'aggregates' => [['function' => 'COUNT', 'field' => '*']]], static fn (string $f) => $f, $aggregates)['query'];
        $this->assertSame('status,state', $query(['group_by' => ['status', 'state']])['order']);
        $this->assertArrayNotHasKey('order', $query(['group_by' => ['status', 'Sent On']]), 'DreamFactory splits the order on spaces');
        $this->assertArrayNotHasKey('order', $query([]));
        $this->assertArrayNotHasKey('order', $query(['group_by' => ['status']], false));
    }

    public function testAQueryKeepsItsPartsAndTheSmallerLimit(): void
    {
        $def = [
            'question' => 'q', 'table' => 'Appeal Letters', 'fields' => ['Letter Id', 'outcome'], 'filter' => "outcome = '{o}'", 'order' => 'outcome desc', 'related' => 'claims_by_id',
            'limit' => 25, 'params' => [['name' => 'o', 'type' => 'string']],
        ];
        $r = self::build('query', $def, ['o' => 'upheld'], 100);
        $this->assertSame('claims/_table/Appeal%20Letters', $r['path']);
        $this->assertSame(['fields' => 'Letter Id,outcome', 'filter' => "outcome = 'upheld'", 'order' => 'outcome desc', 'related' => 'claims_by_id', 'limit' => 25, 'include_count' => true], $r['query']);
        $this->assertArrayNotHasKey('columns', $r);
        $this->assertSame(5, self::build('query', $def, ['o' => 'upheld'], 5)['query']['limit']);
        $this->assertSame(['limit' => 10, 'include_count' => true], self::build('query', ['question' => 'q', 'table' => 't'])['query'], 'a query may be the table alone');
    }

    public function testATermReadsTheRowsItsMappingPicks(): void
    {
        $this->assertSame(['filter' => 'status < 2', 'limit' => 10, 'include_count' => true], self::term(['filter' => 'status < 2']));
        foreach ([
            'status = 3' => ['field' => 'status', 'value' => 3],
            'status = 0' => ['field' => 'status', 'value' => 0],
            'rate = 1.5' => ['field' => 'rate', 'value' => 1.5],
            'is_test = false' => ['field' => 'is_test', 'value' => false],
            'decided_at is null' => ['field' => 'decided_at', 'value' => null],
            "Unit Name = 'Approved (partial)'" => ['field' => 'Unit Name', 'value' => 'Approved (partial)'],
            'name = "O\'Brien"' => ['field' => 'name', 'value' => "O'Brien"],
            '(paid = 0 or paid is null) and (status = 3)' => ['field' => 'status', 'value' => 3, 'filter' => 'paid = 0 or paid is null'],
        ] as $filter => $map) {
            $this->assertSame($filter, self::term($map)['filter']);
        }
    }

    /** DreamFactory's filter parser would split these values, quoted or not. */
    public function testAValueTheFilterLanguageCannotHoldIsRefused(): void
    {
        foreach (['a >= b', '(a) and (b)', '(a)OR(b)', 'aged between 5 and 10', "it's \"x\"", "a\nb"] as $value) {
            $this->assertRefused('The value of status cannot be written in a filter.', static fn () => self::term(['field' => 'status', 'value' => $value]));
        }
    }

    public function testWhatCannotRunSaysWhy(): void
    {
        $this->assertRefused('A note has nothing to run.', static fn () => self::build('note', ['text' => 't', 'applies_to' => [['table' => 'claims']]]));
        $unmapped = 'A term can be run only when it is mapped to a value or a filter.';
        $this->assertRefused($unmapped, static fn () => self::build('term', ['meaning' => 'm']));
        $this->assertRefused($unmapped, static fn () => self::term(['field' => 'status']));
        $this->assertRefused(
            "Service 'claims' does not calculate counts and sums itself, so a metric cannot be run as one request.",
            static fn () => self::build('metric', ['table' => 't', 'aggregates' => [['function' => 'COUNT', 'field' => '*']]], [], 10, false)
        );
    }

    public function testEveryBadParamValueIsNamed(): void
    {
        $def = ['question' => 'q', 'table' => 't', 'filter' => 'a = {a} and b = {b} and c = {c}', 'params' => [['name' => 'a', 'type' => 'string'], ['name' => 'b', 'type' => 'integer'], ['name' => 'c', 'type' => 'date']]];
        $this->assertRefused(
            'param a must not contain ( ) \' " \\ or control characters; param b needs a value; param c must be a date (YYYY-MM-DD, optionally with HH:MM[:SS])',
            static fn () => self::build('query', $def, ['a' => "x') or (1=1", 'c' => 'soon', 'unused' => 1])
        );
    }

    /** What approval proves is what runs: the same request, but for the values and the limit. */
    public function testTheDryRunTriesTheSameRequest(): void
    {
        foreach ([
            ['metric', ['table' => 'claims', 'aggregates' => [['function' => 'SUM', 'field' => 'paid_cents']], 'group_by' => ['status'], 'filter' => 'service_date > {d}', 'params' => [['name' => 'd', 'type' => 'date']]], ['d' => '2000-01-01']],
            ['query', ['question' => 'q', 'table' => 'Appeal Letters', 'fields' => ['outcome'], 'filter' => 'outcome like \'%{o}%\'', 'order' => 'outcome', 'params' => [['name' => 'o', 'type' => 'string']]], ['o' => 'x']],
            ['term', ['meaning' => 'm', 'maps_to' => ['table' => 'claims', 'filter' => 'status < 2']], []],
        ] as [$kind, $def, $samples]) {
            $built = self::build($kind, $def, $samples, 1);
            unset($built['query']['include_count']);
            $this->assertSame([['table' => $kind === 'query' ? 'Appeal Letters' : 'claims', 'query' => $built['query']]], DryRun::requests($kind, Definition::normalize($kind, $def)), $kind);
        }
        $this->assertSame([], DryRun::requests('term', ['meaning' => 'm', 'maps_to' => ['table' => 'claims', 'field' => 'status', 'value' => 3]]), 'a value is checked by its column only');
        $this->assertSame([], DryRun::requests('note', ['text' => 't']));
    }
}
