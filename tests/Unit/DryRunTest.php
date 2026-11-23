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

    public function testRequestsCoverTheFreeTextParts(): void
    {
        $this->assertSame([], DryRun::requests('query', ['question' => 'q', 'table' => 'orders', 'fields' => ['id']]), 'nothing free-text to prove');
        $this->assertSame(
            [['table' => 'orders', 'query' => ['filter' => 'customer_id = 1', 'order' => 'order_date desc', 'limit' => 1]]],
            DryRun::requests('query', ['question' => 'q', 'table' => 'orders', 'filter' => 'customer_id = {c}', 'order' => 'order_date desc', 'params' => [['name' => 'c', 'type' => 'integer']]])
        );
        $this->assertSame(
            [['table' => 'orders', 'query' => ['filter' => "status in ('pending','processing')", 'limit' => 1]]],
            DryRun::requests('term', ['meaning' => 'm', 'maps_to' => ['table' => 'orders', 'field' => 'status', 'filter' => "status in ('pending','processing')"]])
        );
        $this->assertSame([], DryRun::requests('metric', ['table' => 'orders', 'aggregates' => [['function' => 'SUM', 'field' => 'total_amount']]]));
    }

    public function testUnknownRelatedNamesAreReported(): void
    {
        $known = ['customers_by_customer_id', 'order_items_by_order_id'];
        $this->assertSame([], DryRun::unknownRelated('customers_by_customer_id, order_items_by_order_id', $known));
        $this->assertSame([], DryRun::unknownRelated('*', $known));
        $this->assertSame(['nope_rel'], DryRun::unknownRelated('customers_by_customer_id,nope_rel', $known));
        $this->assertSame([], DryRun::unknownRelated(null, $known));
    }
}
