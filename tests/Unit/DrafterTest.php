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

    public function testParseSkipsThinkingAndBracketsInProse(): void
    {
        $json = '{"entries": [{"kind": "term", "name": "a", "definition": {"meaning": "m"}}]}';
        foreach ([
            "<think>Tables: [claims, members]. Status is coded {0,1,2,3}.</think>\n$json",
            "Status is coded {0,1}. Here it is: $json",
            "$json\nStatus is coded {0,1}.",
        ] as $reply) {
            $this->assertSame(['a'], array_column(Drafter::parse($reply, $partial), 'name'), $reply);
            $this->assertFalse($partial);
        }
        $literal = '{"entries": [{"kind": "term", "name": "<think>", "definition": {"meaning": "a tag"}}]}';
        $this->assertSame('<think>', Drafter::parse($literal)[0]['name'], 'valid JSON is taken as it is');
    }

    public function testParseKeepsTheCompleteEntriesOfATruncatedReply(): void
    {
        $entry = static fn (string $n) => '{"kind": "term", "name": "' . $n . '", "definition": {"meaning": "a } and \" in text", "synonyms": ["x"]}}';
        $cut = '{"entries": [' . $entry('a') . ', ' . $entry('b') . ', ' . substr($entry('c'), 0, 60);
        foreach ([$cut, "```json\n$cut", substr($cut, strlen('{"entries": '))] as $reply) {
            $this->assertSame(['a', 'b'], array_column(Drafter::parse($reply, $partial), 'name'), $reply);
            $this->assertTrue($partial);
        }
        Drafter::parse('{"entries": [' . $entry('a') . ']}', $partial);
        $this->assertFalse($partial, 'a whole reply is not partial');

        try {
            Drafter::parse('{"entries": [{"kind": "term", "na', $partial);
            $this->fail('nothing to keep');
        } catch (InvalidDefinition $e) {
            $this->assertTrue($partial);
            $this->assertStringContainsString('no complete entry could be read', $e->getMessage());
        }
    }

    public function testSamplesAreShortTextWithBinaryReplaced(): void
    {
        $model = ['service' => 'db', 'tables' => ['notes' => [
            'columns' => [['name' => 'body']],
            'sample_data' => [['id' => 7, 'body' => str_repeat('é', 5000), 'hash' => "\xff\xfe\x00", 'tags' => ['a' => str_repeat('b', 500)], 'gone' => null]],
            'enum_values' => ['kind' => [str_repeat('k', 300), 'short']],
        ]]];
        $user = Drafter::prompt($model, [], [], 10, true)[1]['content'];
        $sent = json_decode(substr($user, strpos($user, '{')), true)['tables']['notes'];
        $this->assertSame(str_repeat('é', 100) . '…', $sent['sample_data'][0]['body']);
        $this->assertSame('<binary>', $sent['sample_data'][0]['hash']);
        $this->assertSame(101, mb_strlen($sent['sample_data'][0]['tags']));
        $this->assertSame(7, $sent['sample_data'][0]['id']);
        $this->assertNull($sent['sample_data'][0]['gone']);
        $this->assertSame([str_repeat('k', 100) . '…', 'short'], $sent['enum_values']['kind']);

        $model['tables']['notes']['columns'][0]['description'] = "caf\xe9";
        $this->assertStringContainsString('"notes"', Drafter::prompt($model, [])[1]['content'], 'undecodable text elsewhere does not empty the model');
    }

    public function testPromptNamesObjectsOnlyAsTheApiDoes(): void
    {
        $model = ['description' => 'Shows sample data', 'tables' => ['people' => ['table' => 'tbl_members', 'columns' => [['name' => 'fullName', 'column' => 'full_nm']]]]];
        $user = Drafter::prompt($model, [])[1]['content'];
        $this->assertStringContainsString('"people"', $user);
        $this->assertStringContainsString('fullName', $user);
        $this->assertStringNotContainsString('tbl_members', $user);
        $this->assertStringNotContainsString('full_nm', $user);
        $this->assertStringNotContainsString('Shows sample data', $user);
    }

    public function testScreenComparesNamesIgnoringCaseInEveryScript(): void
    {
        $entry = static fn (string $n) => ['kind' => 'term', 'name' => $n, 'definition' => ['meaning' => 'm']];
        $r = Drafter::screen([$entry('über'), $entry('Öl'), $entry('öl')], self::columnsOf(), [['kind' => 'term', 'name' => 'ÜBER']]);
        $this->assertSame(['Öl'], array_column($r['accepted'], 'name'));
        $this->assertSame([1], array_column($r['accepted'], 'index'));
        $this->assertSame(['über', 'öl'], array_column($r['rejected'], 'name'));
    }

    public function testTimeoutAdviceNamesOnlyWhatCanHelp(): void
    {
        $this->assertSame('Try fewer tables, fewer drafts or a faster model.', Drafter::timeoutAdvice(5, 40));
        $this->assertSame('Try fewer drafts or a faster model.', Drafter::timeoutAdvice(1, 11));
        $this->assertSame('Try fewer tables or a faster model.', Drafter::timeoutAdvice(2, 10));
        $this->assertSame('Try a faster model.', Drafter::timeoutAdvice(1, 3));
    }

    public function testTheConfidenceRemarkCanBeTakenOffAgain(): void
    {
        $this->assertSame('Total paid. (AI draft, confidence 0.9)', Drafter::withConfidence('Total paid.', 0.9));
        $this->assertSame('Total paid.', Drafter::withConfidence('Total paid.', null));
        $this->assertSame('Total paid.', Drafter::withoutConfidence('Total paid. (AI draft, confidence 0.9)'));
        $this->assertNull(Drafter::withoutConfidence(Drafter::withConfidence(null, 1.0)));
        $this->assertNull(Drafter::withoutConfidence(null));
        $this->assertSame('An (AI draft, confidence 0.9) inside stays.', Drafter::withoutConfidence('An (AI draft, confidence 0.9) inside stays.'));
    }

    public function testTextWrittenBesideTheDefinitionIsMovedIntoIt(): void
    {
        $r = Drafter::screen([
            ['kind' => 'term', 'name' => 'a', 'description' => 'What it is', 'definition' => []],
            ['kind' => 'note', 'name' => 'b', 'text' => 'Mind this', 'description' => 'Kept', 'definition' => ['severity' => 'info']],
            ['kind' => 'term', 'name' => 'c', 'description' => 'Extra', 'definition' => ['meaning' => 'Own']],
            ['kind' => 'term', 'name' => 'd', 'definition' => []],
        ], self::columnsOf(), []);
        $this->assertSame(['What it is', null], [$r['accepted'][0]['definition']['meaning'], $r['accepted'][0]['description']]);
        $this->assertSame(['Mind this', 'Kept'], [$r['accepted'][1]['definition']['text'], $r['accepted'][1]['description']]);
        $this->assertSame(['Own', 'Extra'], [$r['accepted'][2]['definition']['meaning'], $r['accepted'][2]['description']]);
        $this->assertSame(['d'], array_column($r['rejected'], 'name'));
    }

    public function testRelationshipsWrittenAsAListAreAccepted(): void
    {
        $query = static fn ($related) => ['kind' => 'query', 'name' => 'q' . json_encode($related), 'definition' => ['question' => 'Which?', 'table' => 'orders', 'related' => $related]];
        $r = Drafter::screen([$query(['a_by_id', 'b_by_id']), $query([]), $query([['x']])], static fn () => ['id'], []);
        $this->assertSame(['a_by_id,b_by_id', null], [$r['accepted'][0]['definition']['related'], $r['accepted'][1]['definition']['related'] ?? null]);
        $this->assertCount(1, $r['rejected']);
    }
}
