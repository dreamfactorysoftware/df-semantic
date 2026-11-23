<?php

namespace DreamFactory\Core\Semantic;

/**
 * Drafts catalog entries with an LLM through a df-ai connection. Pure parts:
 * the prompt, the response parser and the screen that turns model output into
 * valid draft candidates. The resource wires them to a service, an AI
 * connection and the database.
 *
 * Everything the model proposes stays a draft: an admin approves it, and the
 * usual schema check and dry run gate the approval.
 */
final class Drafter
{
    public const SOURCE = 'drafted';
    public const DEFAULT_MAX_ENTRIES = 40;

    /**
     * Chat messages for the provider.
     *
     * @param array<string, mixed>              $model    the condensed data model (tables, columns, counts, samples)
     * @param array<int, array{kind: string, name: string}> $existing entries already in the catalog
     * @param string[]                          $focus    optional table names to concentrate on
     * @param bool                              $includeSamples send row values (sample_data, enum_values) too;
     *                                          off by default: schema, labels and descriptions only
     * @return array<int, array{role: string, content: string}>
     */
    public static function prompt(array $model, array $existing, array $focus = [], int $maxEntries = self::DEFAULT_MAX_ENTRIES, bool $includeSamples = false): array
    {
        $system = <<<TXT
You document databases for AI agents that query them through DreamFactory's REST API and MCP tools.
Given a condensed data model (tables, columns, row counts, foreign keys, and sample values and enumerations when provided), propose
semantic catalog entries that help an agent answer business questions correctly. Reply with JSON only.

Kinds and their exact definition shapes:
- term: {"meaning": string, "synonyms"?: string[], "maps_to"?: {"table": string, "field"?: string, "value"?: scalar, "filter"?: string}}
  A business word or a coded value. For a coded value set maps_to.field and maps_to.value (e.g. status 3 = cancelled).
- note: {"text": string, "severity": "warning"|"info", "applies_to"?: [{"table": string, "field"?: string}]}
  A trap the agent must know: test rows, sentinel dates such as 9999-01-01 or 0000-00-00, a view or table whose name
  misleads, a history table holding several rows per entity, amounts in cents, time zones.
- metric: {"table": string, "aggregates": [{"function": "SUM"|"COUNT"|"AVG"|"MIN"|"MAX", "field": string|"*", "alias"?: string}], "filter"?: string, "group_by"?: string[], "unit"?: string, "params"?: [{"name","type":"string"|"number"|"integer"|"boolean"|"date","required"?,"description"?}], "examples"?: string[]}
  The arguments of the aggregate_data tool. Filters use DreamFactory syntax: field = value, field > 10, field IN (1,2),
  field LIKE 'x%', combined with AND/OR in parentheses. A parameter appears in the filter as {name} and must be declared.
- query: {"question": string, "table": string, "fields"?: string[], "filter"?: string, "order"?: string, "limit"?: int, "related"?: string, "params"?: [...], "examples"?: string[]}
  The arguments of the get_table_data tool for a question people actually ask.

Rules:
- Propose only what the schema, counts and samples support. Do not invent business rules.
- Explain a coded value only when the samples or column names make its meaning clear.
- When rows carry from/to dates, say which value means "current" and add a metric filter for it.
- Prefer a few precise entries over many vague ones. At most {$maxEntries} entries.
- Names are short business words. Never reuse an existing entry name.
- Use table and column names exactly as given. Only reference tables and columns that exist in the model.
- Give each entry a confidence between 0 and 1 and a one-sentence description.

Output format, nothing else:
{"entries": [{"kind": "term|note|metric|query", "name": string, "description": string, "confidence": number, "definition": {...}}]}
TXT;

        $modelForPrompt = $model;
        unset($modelForPrompt['query_templates'], $modelForPrompt['semantics'], $modelForPrompt['guidance']);
        if ($focus !== [] && isset($modelForPrompt['tables']) && is_array($modelForPrompt['tables'])) {
            $modelForPrompt['tables'] = array_intersect_key($modelForPrompt['tables'], array_flip($focus));
        }
        if (!$includeSamples && isset($modelForPrompt['tables']) && is_array($modelForPrompt['tables'])) {
            foreach ($modelForPrompt['tables'] as $t => $entry) {
                if (is_array($entry)) {
                    unset($entry['sample_data'], $entry['enum_values']);
                    $modelForPrompt['tables'][$t] = $entry;
                }
            }
        }
        $names = array_map(static fn ($e) => "{$e['kind']} \"{$e['name']}\"", $existing);
        $user = ($names !== [] ? 'Existing entries (do not repeat): ' . implode(', ', $names) . "\n\n" : '')
            . ($focus !== [] ? 'Concentrate on these tables: ' . implode(', ', $focus) . "\n\n" : '')
            . "Data model:\n" . json_encode($modelForPrompt, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ];
    }

    /**
     * The entries in a model reply. Tolerates code fences and prose around the JSON.
     *
     * @return array<int, array<string, mixed>>
     * @throws InvalidDefinition when no JSON object with an entries list can be found
     */
    public static function parse(string $text): array
    {
        $text = trim($text);
        $text = preg_replace('/^```[a-zA-Z]*\s*|\s*```$/m', '', $text) ?? $text;
        $decoded = json_decode($text, true);
        foreach ([['{', '}'], ['[', ']']] as [$open, $close]) {
            if (is_array($decoded)) {
                break;
            }
            $start = strpos($text, $open);
            $end = strrpos($text, $close);
            if ($start !== false && $end !== false && $end > $start) {
                $decoded = json_decode(substr($text, $start, $end - $start + 1), true);
            }
        }
        if (!is_array($decoded)) {
            throw new InvalidDefinition(['the model did not return JSON']);
        }
        $entries = $decoded['entries'] ?? (array_is_list($decoded) ? $decoded : null);
        if (!is_array($entries)) {
            throw new InvalidDefinition(['the model reply has no "entries" list']);
        }

        return array_values(array_filter($entries, 'is_array'));
    }

    /**
     * Turn model output into draft candidates: normalise each definition, check
     * its tables and columns against the schema, drop repeats of existing names.
     *
     * @param array<int, array<string, mixed>> $entries   parsed model output
     * @param callable                         $columnsOf table => column names|null (SchemaCheck::forService)
     * @param array<int, array{kind: string, name: string}> $existing
     * @return array{accepted: array<int, array<string, mixed>>, rejected: array<int, array{name: string, kind: string, reason: string}>}
     */
    public static function screen(array $entries, callable $columnsOf, array $existing): array
    {
        $taken = [];
        foreach ($existing as $e) {
            $taken[strtolower($e['kind'] . "\0" . $e['name'])] = true;
        }
        $accepted = $rejected = [];
        foreach ($entries as $i => $e) {
            $kind = is_string($e['kind'] ?? null) ? strtolower(trim($e['kind'])) : '';
            $name = is_string($e['name'] ?? null) || is_int($e['name'] ?? null) ? trim((string) $e['name']) : '';
            $reject = static function (string $why) use (&$rejected, $kind, $name, $i) {
                $rejected[] = ['index' => $i, 'kind' => $kind, 'name' => $name, 'reason' => $why];
            };
            if ($name === '' || strlen($name) > 128) {
                $reject('name is required (max 128 characters)');
                continue;
            }
            $key = strtolower($kind . "\0" . $name);
            if (isset($taken[$key])) {
                $reject('an entry with this kind and name already exists');
                continue;
            }
            try {
                $def = Definition::normalize($kind, $e['definition'] ?? null);
            } catch (InvalidDefinition $ex) {
                $reject($ex->getMessage());
                continue;
            }
            $issues = SchemaCheck::issues(Definition::references($kind, $def), $columnsOf);
            if ($issues !== []) {
                $reject(implode('; ', $issues));
                continue;
            }
            $taken[$key] = true;
            $confidence = isset($e['confidence']) && is_numeric($e['confidence']) ? (float) max(0.0, min(1.0, (float) $e['confidence'])) : null;
            $description = is_string($e['description'] ?? null) ? trim($e['description']) : '';
            $accepted[] = [
                'kind' => $kind,
                'name' => $name,
                'description' => $description !== '' ? $description : null,
                'confidence' => $confidence,
                'definition' => $def,
            ];
        }

        return ['accepted' => $accepted, 'rejected' => $rejected];
    }
}
