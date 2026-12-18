<?php

namespace DreamFactory\Core\Semantic\Tests\Unit;

use DreamFactory\Core\Semantic\DryRun;
use PHPUnit\Framework\TestCase;

class DryRunTest extends TestCase
{
    public function testPlaceholdersAreFilledWithQuotedSamplesByType(): void
    {
        $params = [
            ['name' => 'email', 'type' => 'string'], ['name' => 'n', 'type' => 'integer'],
            ['name' => 'since', 'type' => 'date'], ['name' => 'on', 'type' => 'boolean'],
        ];
        $this->assertSame("email = 'x' and qty > 1 and created > '2000-01-01' and active = true",
            DryRun::fill('email = {email} and qty > {n} and created > {since} and active = {on}', $params));
        $this->assertSame("email = 'x'", DryRun::fill("email = '{email}'", $params), 'already quoted: not quoted twice');
        $this->assertNull(DryRun::fill(null, $params));
    }

    /** Samples go in by the shared placeholder rule, so every valid shape gives a filter the service accepts. */
    public function testEveryValidShapeGetsAWellFormedSample(): void
    {
        $s = [['name' => 'd', 'type' => 'string']];
        $this->assertSame("(dept_no = 'x')", DryRun::fill("(dept_no = '{d}')", $s));
        $this->assertSame("(dept_no = 'x')", DryRun::fill('(dept_no = {d})', $s));
        $this->assertSame("(dept_name like '%x%')", DryRun::fill("(dept_name like '%{d}%')", $s), 'was %\'x\'%: matched nothing');
        $this->assertSame("(dept_no in ('x'))", DryRun::fill('(dept_no in ({d}))', $s));
        $this->assertSame('(emp_no = 1)', DryRun::fill('(emp_no = {n})', [['name' => 'n', 'type' => 'integer']]));
        $this->assertSame("(hire_date > '2000-01-01')", DryRun::fill('(hire_date > {t})', [['name' => 't', 'type' => 'date']]));
        $this->assertSame("(hire_date > '2000-01-01')", DryRun::fill("(hire_date > '{t}')", [['name' => 't', 'type' => 'date']]));
    }

    public function testRequestsCoverWhatTheEntryRuns(): void
    {
        $this->assertSame([], DryRun::requests('query', ['question' => 'q', 'table' => 'orders']), 'nothing to prove beyond the table');
        $this->assertSame([['table' => 'orders', 'query' => ['fields' => 'id,Unit Price', 'limit' => 1]]], DryRun::requests('query', ['question' => 'q', 'table' => 'orders', 'fields' => ['id', 'Unit Price']]));
        $this->assertSame(
            [['table' => 'orders', 'query' => ['filter' => 'customer_id = 1', 'order' => 'order_date desc', 'limit' => 1]]],
            DryRun::requests('query', ['question' => 'q', 'table' => 'orders', 'filter' => 'customer_id = {c}', 'order' => 'order_date desc', 'params' => [['name' => 'c', 'type' => 'integer']]])
        );
        $this->assertSame(
            [['table' => 'orders', 'query' => ['filter' => "status in ('pending','processing')", 'limit' => 1]]],
            DryRun::requests('term', ['meaning' => 'm', 'maps_to' => ['table' => 'orders', 'field' => 'status', 'filter' => "status in ('pending','processing')"]])
        );
    }

    public function testMetricsRunTheirAggregates(): void
    {
        $def = ['table' => 'orders', 'aggregates' => [['function' => 'SUM', 'field' => 'Unit Price'], ['function' => 'COUNT', 'field' => '*']]];
        $this->assertSame([['table' => 'orders', 'query' => ['fields' => 'SUM(Unit Price),COUNT(*)', 'limit' => 1]]], DryRun::requests('metric', $def));

        $grouped = $def + ['group_by' => ['status', 'region'], 'filter' => 'created > {since}', 'params' => [['name' => 'since', 'type' => 'date']]];
        $this->assertSame(
            [['table' => 'orders', 'query' => ['fields' => 'status,region,SUM(Unit Price),COUNT(*)', 'filter' => "created > '2000-01-01'", 'group' => 'status,region',
                'order' => 'status,region', 'limit' => 1]]],
            DryRun::requests('metric', $grouped)
        );
        $this->assertSame(
            [['table' => 'orders', 'query' => ['fields' => 'status,region,Unit Price', 'filter' => "created > '2000-01-01'", 'limit' => 1]]],
            DryRun::requests('metric', $grouped, false),
            'a service without aggregates of its own only reads the columns'
        );
        $this->assertSame([], DryRun::requests('metric', ['table' => 'orders', 'aggregates' => [['function' => 'COUNT', 'field' => '*']]], false));
    }

    public function testSumAndAverageOfDatesAreRefused(): void
    {
        $types = ['paid_on' => 'date', 'total' => 'decimal', 'is_open' => 'boolean', 'code' => 'string'];
        $check = static fn (string $fn, string $field) => DryRun::unsummable([['function' => $fn, 'field' => $field]], static fn ($f) => $types[$f] ?? null);
        $this->assertSame(['AVG(paid_on) has no meaning: the column holds date values'], $check('AVG', 'paid_on'));
        $this->assertSame([], $check('MAX', 'paid_on'));
        $this->assertSame([], $check('COUNT', 'paid_on'));
        foreach (['total', 'is_open', 'code', 'unknown'] as $f) {
            $this->assertSame([], $check('SUM', $f), $f);
        }
    }

    public function testUnknownRelatedNamesAreReported(): void
    {
        $known = ['customers_by_customer_id', 'order_items_by_order_id'];
        $this->assertSame([], DryRun::unknownRelated('customers_by_customer_id, order_items_by_order_id', $known));
        $this->assertSame([], DryRun::unknownRelated('*', $known));
        $this->assertSame(['nope_rel'], DryRun::unknownRelated('customers_by_customer_id,nope_rel', $known));
        $this->assertSame([], DryRun::unknownRelated(null, $known));
    }

    /** A failure under a record filter says nothing about the entry, also when the filtered table is reached through related. */
    public function testRecordFiltersAreFoundOnEveryTableAnEntryReads(): void
    {
        $related = static fn (string $table, string $rel) => ['orders_by_customer_id' => ['orders'], '*' => ['orders']][$rel] ?? [$rel];
        $filters = static fn (string $table) => $table === 'orders' ? [['filters' => []]] : null;
        $query = ['question' => 'q', 'table' => 'customers'];
        $this->assertFalse(DryRun::readsFiltered('query', $query, $related, $filters));
        $this->assertTrue(DryRun::readsFiltered('query', $query + ['related' => 'orders_by_customer_id'], $related, $filters));
        $this->assertTrue(DryRun::readsFiltered('query', $query + ['related' => '*'], $related, $filters));
        $this->assertTrue(DryRun::readsFiltered('metric', ['table' => 'orders', 'aggregates' => [['function' => 'COUNT', 'field' => '*']]], $related, $filters));
    }

    public function testTablesListsWhatTheDryRunReads(): void
    {
        $this->assertSame([], DryRun::tables('query', ['question' => 'q', 'table' => 'orders']));
        $this->assertSame(['orders'], DryRun::tables('query', ['question' => 'q', 'table' => 'orders', 'order' => 'id desc']));
        $this->assertSame(['orders'], DryRun::tables('query', ['question' => 'q', 'table' => 'orders', 'related' => 'customers_by_customer_id']));
        $this->assertSame(['orders'], DryRun::tables('metric', ['table' => 'orders', 'aggregates' => [['function' => 'SUM', 'field' => 'total']]]));
        $this->assertSame(['order_status'], DryRun::tables('term', ['meaning' => 'm', 'maps_to' => ['table' => 'order_status', 'filter' => "code = 'P'"]]));
        $this->assertSame([], DryRun::tables('note', ['text' => 'n']));
    }

    public function testUnreadableUsesTheCallersTableAccess(): void
    {
        $def = ['question' => 'q', 'table' => 'orders', 'filter' => 'total > 0'];
        $asked = [];
        $readsNothing = static function (string $s, string $t) use (&$asked): bool {
            $asked[] = "$s/$t";
            return false;
        };
        $this->assertSame(['orders'], DryRun::unreadable('db', 'query', $def, $readsNothing));
        $this->assertSame(['db/orders'], $asked);
        $this->assertSame([], DryRun::unreadable('db', 'query', $def, static fn () => true));
        $this->assertSame([], DryRun::unreadable('db', 'query', ['question' => 'q', 'table' => 'orders'], $readsNothing), 'nothing to run, nothing to read');
    }

    public function testNotCheckableNamesTheResourcesToGrant(): void
    {
        $this->assertSame(
            'not checked: the entry reads _table/orders of db, which needs GET access to that resource in this role',
            DryRun::notCheckable('db', ['orders'])
        );
        $this->assertStringContainsString('_table/a, _table/b of db', DryRun::notCheckable('db', ['a', 'b']));
    }
}
