<?php

namespace DreamFactory\Core\Semantic\Tests\Unit;

use DreamFactory\Core\Semantic\Drafter;
use DreamFactory\Core\Semantic\InvalidDefinition;
use PHPUnit\Framework\TestCase;

class DrafterTest extends TestCase
{
    private static function columnsOf(): callable
    {
        $tables = ['orders' => ['id', 'status', 'total_amount'], 'customers' => ['id', 'email']];

        return static fn (string $t) => $tables[$t] ?? null;
    }

    public function testPromptCarriesTheModelTheShapesAndTheExistingNames(): void
    {
        $model = ['service' => 'db', 'tables' => ['orders' => ['columns' => [['name' => 'status']]], 'secret' => ['columns' => []]], 'query_templates' => ['x' => 1], 'semantics' => ['glossary' => []]];
        $m = Drafter::prompt($model, [['kind' => 'term', 'name' => 'open order']], ['orders'], 12);
        $this->assertSame('system', $m[0]['role']);
        $this->assertStringContainsString('"maps_to"', $m[0]['content']);
        $this->assertStringContainsString('At most 12 entries', $m[0]['content']);
        $this->assertStringContainsString('term "open order"', $m[1]['content']);
        $this->assertStringContainsString('Concentrate on these tables: orders', $m[1]['content']);
        $this->assertStringContainsString('"orders"', $m[1]['content']);
        $this->assertStringNotContainsString('secret', $m[1]['content'], 'focus trims the model to the named tables');
        $this->assertStringNotContainsString('query_templates', $m[1]['content']);
        $this->assertStringNotContainsString('semantics', $m[1]['content']);
    }

    public function testParseTolerantOfFencesAndProse(): void
    {
        $fenced = "Here you go:\n```json\n{\"entries\": [{\"kind\": \"term\", \"name\": \"a\", \"definition\": {\"meaning\": \"m\"}}]}\n```\nDone.";
        $this->assertCount(1, Drafter::parse($fenced));
        $this->assertCount(2, Drafter::parse('[{"kind":"term","name":"a","definition":{"meaning":"m"}},{"kind":"note","name":"b","definition":{"text":"t"}}]'), 'a bare list is accepted too');
        $this->expectException(InvalidDefinition::class);
        Drafter::parse('I cannot help with that.');
    }

    public function testScreenNormalisesChecksTheSchemaAndDropsRepeats(): void
    {
        $entries = [
            ['kind' => 'Term', 'name' => 'cancelled order', 'description' => 'd', 'confidence' => 0.9, 'definition' => ['meaning' => 'Cancelled before shipping', 'maps_to' => ['table' => 'orders', 'field' => 'status', 'value' => 'cancelled']]],
            ['kind' => 'metric', 'name' => 'revenue', 'confidence' => 1.7, 'definition' => ['table' => 'orders', 'aggregates' => [['function' => 'sum', 'field' => 'total_amount']]]],
            ['kind' => 'metric', 'name' => 'bad column', 'definition' => ['table' => 'orders', 'aggregates' => [['function' => 'SUM', 'field' => 'amount']]]],
            ['kind' => 'query', 'name' => 'bad table', 'definition' => ['question' => 'q', 'table' => 'invoices']],
            ['kind' => 'note', 'name' => 'broken', 'definition' => ['severity' => 'warning']],
            ['kind' => 'term', 'name' => 'open order', 'definition' => ['meaning' => 'already there']],
            ['kind' => 'term', 'name' => 'cancelled order', 'definition' => ['meaning' => 'duplicate within the reply']],
            ['kind' => 'term', 'name' => '', 'definition' => ['meaning' => 'nameless']],
        ];
        $r = Drafter::screen($entries, self::columnsOf(), [['kind' => 'term', 'name' => 'Open Order']]);

        $this->assertSame(['cancelled order', 'revenue'], array_column($r['accepted'], 'name'));
        $this->assertSame('term', $r['accepted'][0]['kind'], 'kind is lower-cased');
        $this->assertSame(0.9, $r['accepted'][0]['confidence']);
        $this->assertSame(1.0, $r['accepted'][1]['confidence'], 'confidence is clamped');
        $this->assertSame('SUM', $r['accepted'][1]['definition']['aggregates'][0]['function']);
        $this->assertNull($r['accepted'][1]['description']);

        $reasons = array_column($r['rejected'], 'reason', 'name');
        $this->assertSame('column orders.amount does not exist', $reasons['bad column']);
        $this->assertSame('table invoices does not exist', $reasons['bad table']);
        $this->assertStringContainsString('text is required', $reasons['broken']);
        $this->assertSame('an entry with this kind and name already exists', $reasons['open order']);
        $this->assertSame('an entry with this kind and name already exists', $reasons['cancelled order']);
        $this->assertSame('name is required (max 128 characters)', $reasons['']);
    }

    /** Row values reach the LLM only when the request opts in with include_samples. */
    public function testSamplesAndEnumValuesAreLeftOutUnlessAskedFor(): void
    {
        $model = ['service' => 'db', 'tables' => ['customers' => [
            'description' => 'People who ordered', 'row_count' => 2,
            'columns' => [['name' => 'email', 'type' => 'string', 'label' => 'Contact email']],
            'sample_data' => [['email' => 'ada@example.com']],
            'enum_values' => ['tier' => ['gold', 'silver']],
        ]]];
        $off = Drafter::prompt($model, [], [], 10)[1]['content'];
        $this->assertStringNotContainsString('ada@example.com', $off);
        $this->assertStringNotContainsString('silver', $off);
        $this->assertStringNotContainsString('sample_data', $off);
        $this->assertStringContainsString('Contact email', $off, 'labels and descriptions still go');
        $this->assertStringContainsString('People who ordered', $off);

        $on = Drafter::prompt($model, [], [], 10, true)[1]['content'];
        $this->assertStringContainsString('ada@example.com', $on);
        $this->assertStringContainsString('silver', $on);
    }

    public function testScreenRejectsNonTextNamesInsteadOfCasting(): void
    {
        $r = Drafter::screen([['kind' => ['term'], 'name' => ['a'], 'definition' => ['meaning' => 'm']], ['kind' => 'term', 'name' => 'ok', 'description' => ['x'], 'definition' => ['meaning' => 'm']]], self::columnsOf(), []);
        $this->assertSame(['ok'], array_column($r['accepted'], 'name'));
        $this->assertNull($r['accepted'][0]['description']);
        $this->assertCount(1, $r['rejected']);
    }
}
