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
}
