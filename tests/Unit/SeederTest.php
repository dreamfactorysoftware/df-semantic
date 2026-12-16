<?php

namespace DreamFactory\Core\Semantic\Tests\Unit;

use DreamFactory\Core\Semantic\Definition;
use DreamFactory\Core\Semantic\Seeder;
use PHPUnit\Framework\TestCase;

class SeederTest extends TestCase
{
    private static function tables(): array
    {
        return [
            ['name' => 'dept_emp', 'label' => null, 'description' => 'Which department each employee belongs to, with dates.', 'columns' => [
                ['name' => 'emp_no', 'label' => null, 'description' => null, 'comment' => null],
                ['name' => 'to_date', 'label' => null, 'description' => "9999-01-01 means the assignment is current.", 'comment' => 'end of assignment'],
                ['name' => 'from_date', 'label' => null, 'description' => null, 'comment' => 'start of assignment'],
            ]],
            ['name' => 'customers', 'label' => 'Customers', 'description' => '', 'columns' => [
                ['name' => 'last_name', 'label' => 'Surname', 'description' => null, 'comment' => null],
                ['name' => 'status', 'label' => 'Status', 'description' => 'Account status code.', 'comment' => null],
            ]],
            ['name' => 'orders', 'label' => null, 'description' => null, 'columns' => [
                ['name' => 'status', 'label' => null, 'description' => 'Order status: pending, shipped, cancelled.', 'comment' => null],
            ]],
        ];
    }

    public function testDescriptionsLabelsAndCommentsBecomeTerms(): void
    {
        $c = Seeder::candidates(self::tables());
        $byName = array_column($c, null, 'name');

        $this->assertSame(['dept emp', 'to date', 'from date', 'Surname', 'Status', 'status (orders)'], array_keys($byName));
        $this->assertSame(['table' => 'dept_emp'], $byName['dept emp']['definition']['maps_to']);
        $this->assertSame(['dept_emp'], $byName['dept emp']['definition']['synonyms'], 'the raw table name rides along as a synonym');

        $this->assertSame('9999-01-01 means the assignment is current.', $byName['to date']['definition']['meaning'], 'extras description beats the DB comment');
        $this->assertSame('start of assignment', $byName['from date']['definition']['meaning'], 'the DB comment is used when there is no description');
        $this->assertStringContainsString('database comment', $byName['from date']['description']);

        $this->assertSame('The Surname: column last_name of customers.', $byName['Surname']['definition']['meaning'], 'a label alone still maps the human word to the column');
        $this->assertSame(['last_name'], $byName['Surname']['definition']['synonyms']);
        $this->assertSame(['table' => 'customers', 'field' => 'last_name'], $byName['Surname']['definition']['maps_to']);

        $this->assertSame(['table' => 'orders', 'field' => 'status'], $byName['status (orders)']['definition']['maps_to'], 'a name clash gets the table appended');
        $this->assertArrayNotHasKey('emp_no', $byName, 'columns with nothing recorded produce nothing');
        $this->assertArrayNotHasKey('Customers', $byName, 'a table label without a description produces nothing');

        foreach ($c as $entry) {
            $this->assertSame('term', $entry['kind']);
            Definition::normalize('term', $entry['definition']);
        }
    }

    public function testNothingRecordedMeansNoCandidates(): void
    {
        $this->assertSame([], Seeder::candidates([['name' => 't', 'label' => null, 'description' => null, 'columns' => [['name' => 'id', 'label' => null, 'description' => null, 'comment' => '']]]]));
        $this->assertSame([], Seeder::candidates([]));
    }

    public function testLongNamesAreClipped(): void
    {
        $long = str_repeat('x', 200);
        $c = Seeder::candidates([['name' => 't', 'label' => $long, 'description' => 'd', 'columns' => []]]);
        $this->assertLessThanOrEqual(128, strlen($c[0]['name']));
    }

    private static function column(string $table, string $column, ?string $label, string $comment = 'c'): array
    {
        return ['name' => $table, 'label' => null, 'description' => null, 'columns' => [['name' => $column, 'label' => $label, 'description' => null, 'comment' => $comment]]];
    }

    public function testLongLabelsStayDistinctAndValid(): void
    {
        foreach ([str_repeat('x', 165), str_repeat('語', 200), str_repeat('😀', 130)] as $label) {
            $tables = [self::column('a', 'x', $label), self::column('b', 'x', $label), self::column(str_repeat('t', 150), 'x', $label)];
            $tables[1]['columns'][] = ['name' => 'y', 'label' => $label, 'description' => null, 'comment' => null];
            $names = array_column(Seeder::candidates($tables), 'name');
            $this->assertCount(4, array_unique($names));
            foreach ($names as $n) {
                $this->assertTrue(mb_check_encoding($n, 'UTF-8'));
                $this->assertLessThanOrEqual(128, mb_strlen($n));
            }
        }
        $this->assertSame(str_repeat('語', 50), Seeder::candidates([self::column('a', 'x', str_repeat('語', 50))])[0]['name'], '128 counts characters');
    }

    public function testNamesDifferingOnlyInCaseClash(): void
    {
        $c = Seeder::candidates([self::column('a', 'x', 'Über'), self::column('b', 'x', 'über')]);
        $this->assertSame(['Über', 'über (b)'], array_column($c, 'name'));
    }

    public function testWhatTheCatalogDescribesIsSkippedAndItsNamesAreTaken(): void
    {
        $existing = [
            ['name' => 'Status', 'definition' => ['meaning' => 'm', 'maps_to' => ['table' => 'loans', 'field' => 'status']]],
            ['name' => 'open', 'definition' => ['meaning' => 'm', 'maps_to' => ['table' => 'members', 'field' => 'state', 'value' => null]]],
            ['name' => 'no mapping', 'definition' => ['meaning' => 'm']],
        ];
        $tables = [self::column('applications', 'status', null), self::column('loans', 'status', null), self::column('members', 'state', null)];
        $c = Seeder::candidates($tables, $existing, $skipped);
        $this->assertSame(['status (applications)', 'state'], array_column($c, 'name'), 'a term for one value does not describe the column');
        $this->assertSame(1, $skipped);
    }
}
