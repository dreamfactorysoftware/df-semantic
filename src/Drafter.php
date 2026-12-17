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

    /** Characters of a sampled value sent to the model; longer text is cut. */
    public const SAMPLE_MAX_CHARS = 100;

    /**
     * Chat messages for the provider.
     *
     * @param array<string, mixed>              $model    the condensed data model (tables, columns, counts, samples)
     * @param array<int, array{kind: string, name: string}> $existing entries already in the catalog
     * @param string[]                          $focus    optional table names to concentrate on
     * @param bool                              $includeSamples send row values (sample_data, enum_values) too;
     *                                          off by default: schema, labels and descriptions only
     * @return array<int, array{role: string, content: string}>
     * @throws InvalidDefinition when the model cannot be encoded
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
- metric: {"table": string, "aggregates": [{"function": "SUM"|"COUNT"|"AVG"|"MIN"|"MAX", "field": string|"*", "alias"?: string}], "filter"?: string, "group_by"?: string[], "unit"?: string, "params"?: [{"name","type":"string"|"number"|"integer"|"boolean"|"date","description"?}], "examples"?: string[]}
  The arguments of the aggregate_data tool. Filters use DreamFactory syntax: field = value, field > 10, field IN (1,2),
  field LIKE 'x%', combined with AND/OR in parentheses. Each condition compares one column of the table with a literal or
  a parameter: no functions or expressions (no CURRENT_DATE, no date arithmetic), no columns of other tables.
  A parameter appears in the filter as {name}. Every declared parameter must be used in the filter and every one used must
  be declared; limit and offset are not allowed as parameter names.
- query: {"question": string, "table": string, "fields"?: string[], "filter"?: string, "order"?: string, "limit"?: int, "related"?: string, "params"?: [...], "examples"?: string[]}
  The arguments of the get_table_data tool for a question people actually ask. "related" lists relationship names
  exactly as they appear under "relationships" in the model, not table names.

Rules:
- Propose only what the schema, counts and samples support. Do not invent business rules.
- Explain a coded value only when the samples or column names make its meaning clear.
- When rows carry from/to dates, say which value means "current" and add a metric filter for it if a literal can express it.
- Give a term its maps_to and a note its applies_to whenever it is about particular tables: an entry that names no table is
  shown only to callers who can read every table. Leave out keys that have no value.
- Prefer a few precise entries over many vague ones. At most {$maxEntries} entries.
- Names are short business words with spaces, such as "active members", not camelCase or snake_case. Never reuse an existing entry name.
- Use table and column names exactly as given. Only reference tables and columns that exist in the model.
- Give each entry a confidence between 0 and 1 and a one-sentence description.

Output format, nothing else:
{"entries": [{"kind": "term|note|metric|query", "name": string, "description": string, "confidence": number, "definition": {...}}]}
TXT;

        $modelForPrompt = $model;
        // The stock description announces sample data whether or not it is sent.
        unset($modelForPrompt['query_templates'], $modelForPrompt['semantics'], $modelForPrompt['guidance'], $modelForPrompt['description']);
        if ($focus !== [] && isset($modelForPrompt['tables']) && is_array($modelForPrompt['tables'])) {
            $modelForPrompt['tables'] = array_intersect_key($modelForPrompt['tables'], array_flip($focus));
        }
        foreach (is_array($modelForPrompt['tables'] ?? null) ? $modelForPrompt['tables'] : [] as $t => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            foreach (['sample_data', 'enum_values'] as $key) {
                if (!$includeSamples) {
                    unset($entry[$key]);
                } elseif (is_array($entry[$key] ?? null)) {
                    $entry[$key] = array_map(static fn ($values) => is_array($values) ? array_map([self::class, 'sample'], $values) : self::sample($values), $entry[$key]);
                }
            }
            // Entries use the API names, so the database names behind aliases stay out.
            unset($entry['table']);
            foreach (is_array($entry['columns'] ?? null) ? $entry['columns'] : [] as $i => $column) {
                if (is_array($column)) {
                    unset($entry['columns'][$i]['column']);
                }
            }
            $modelForPrompt['tables'][$t] = $entry;
        }
        $json = json_encode($modelForPrompt, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            throw new InvalidDefinition(['the data model cannot be written as JSON: ' . json_last_error_msg()]);
        }
        $names = array_map(static fn ($e) => "{$e['kind']} \"{$e['name']}\"", $existing);
        $user = ($names !== [] ? 'Existing entries (do not repeat): ' . implode(', ', $names) . "\n\n" : '')
            . ($focus !== [] ? 'Concentrate on these tables: ' . implode(', ', $focus) . "\n\n" : '')
            . "Data model:\n" . $json;

        return [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ];
    }

    /** A sampled value as the model sees it: short text, and a placeholder for binary data. */
    private static function sample(mixed $value): mixed
    {
        if ($value === null || is_int($value) || is_float($value) || is_bool($value)) {
            return $value;
        }
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return '<binary>';
        }

        return mb_strlen($value) > self::SAMPLE_MAX_CHARS ? mb_substr($value, 0, self::SAMPLE_MAX_CHARS) . '…' : $value;
    }

    /**
     * The entries in a model reply. Tolerates code fences, a reasoning model's
     * <think> block and prose around the JSON. When the JSON as a whole cannot
     * be read (a reply cut off at its token limit, usually), the complete
     * entries are kept and $partial is set.
     *
     * @return array<int, array<string, mixed>>
     * @throws InvalidDefinition when no entries list can be found
     */
    public static function parse(string $text, ?bool &$partial = null): array
    {
        $partial = false;
        $text = trim($text);
        $decoded = json_decode($text, true);
        if (!is_array($decoded)) {
            $text = preg_replace('/<think>.*?(<\/think>|\z)/s', '', $text) ?? $text;
            $text = trim(preg_replace('/^```[a-zA-Z]*\s*|\s*```$/m', '', $text) ?? $text);
            $decoded = json_decode($text, true);
        }
        $between = static function (int|false $start, string $close) use ($text): mixed {
            $end = strrpos($text, $close);

            return $start !== false && $end !== false && $end > $start ? json_decode(substr($text, $start, $end - $start + 1), true) : null;
        };
        if (!is_array($decoded) && preg_match('/\{\s*"entries"\s*:/', $text, $m, PREG_OFFSET_CAPTURE)) {
            $decoded = $between((int) $m[0][1], '}');
        }
        if (!is_array($decoded)) {
            $decoded = $between(strpos($text, '{'), '}');
        }
        if (!is_array($decoded) && preg_match('/"entries"\s*:\s*\[/', $text, $m, PREG_OFFSET_CAPTURE)) {
            $decoded = ['entries' => self::completeEntries(substr($text, (int) $m[0][1] + strlen($m[0][0])), $partial)];
        }
        if (!is_array($decoded)) {
            $decoded = $between(strpos($text, '['), ']');
        }
        if (!is_array($decoded) && str_starts_with($text, '[')) {
            $decoded = self::completeEntries(substr($text, 1), $partial);
        }
        if (!is_array($decoded)) {
            throw new InvalidDefinition(['the model did not return JSON']);
        }
        if ($partial && ($decoded['entries'] ?? $decoded) === []) {
            throw new InvalidDefinition(['no complete entry could be read from the reply']);
        }
        $entries = $decoded['entries'] ?? (array_is_list($decoded) ? $decoded : null);
        if (!is_array($entries)) {
            throw new InvalidDefinition(['the model reply has no "entries" list']);
        }

        return array_values(array_filter($entries, 'is_array'));
    }

    /**
     * The complete objects at the start of a JSON list whose end may be missing.
     *
     * @param string $list    the text after the opening bracket
     * @param bool   $partial set when the list has no end, or holds an object that cannot be read
     * @return array<int, array<string, mixed>>
     */
    private static function completeEntries(string $list, ?bool &$partial): array
    {
        $entries = [];
        $depth = $start = 0;
        $inString = false;
        for ($i = 0, $n = strlen($list); $i < $n; $i++) {
            $c = $list[$i];
            if ($inString) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === '"') {
                    $inString = false;
                }
            } elseif ($c === '"') {
                $inString = true;
            } elseif ($c === '{' || $c === '[') {
                if ($depth++ === 0) {
                    $start = $i;
                }
            } elseif ($c === '}' || $c === ']') {
                if ($depth === 0) {
                    return $entries; // the end of the list
                }
                if (--$depth === 0) {
                    $entry = json_decode(substr($list, $start, $i - $start + 1), true);
                    if (is_array($entry)) {
                        $entries[] = $entry;
                    } else {
                        $partial = true;
                    }
                }
            }
        }
        $partial = true;

        return $entries;
    }

    /**
     * What to try after a draft ran out of time, leaving out what cannot help.
     *
     * @param int $tables how many tables were sent to the model
     */
    public static function timeoutAdvice(int $tables, int $maxEntries): string
    {
        $try = array_filter([$tables > 1 ? 'fewer tables' : '', $maxEntries > 10 ? 'fewer drafts' : '', 'a faster model']);
        $last = array_pop($try);

        return 'Try ' . ($try === [] ? '' : implode(', ', $try) . ' or ') . "$last.";
    }

    /** The remark a stored draft's description ends with, for the admin who reviews it. */
    public static function withConfidence(?string $description, ?float $confidence): ?string
    {
        return $confidence === null ? $description : trim(($description ?? '') . ' (AI draft, confidence ' . round($confidence, 2) . ')');
    }

    /** The description without that remark: what agents read once the entry is approved. */
    public static function withoutConfidence(?string $description): ?string
    {
        $text = preg_replace('/\s*\(AI draft, confidence [0-9.]+\)\s*$/', '', $description ?? '');

        return $text === '' ? null : $text;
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
            $taken[mb_strtolower($e['kind'] . "\0" . $e['name'])] = true;
        }
        $accepted = $rejected = [];
        foreach ($entries as $i => $e) {
            $kind = is_string($e['kind'] ?? null) ? strtolower(trim($e['kind'])) : '';
            $name = is_string($e['name'] ?? null) || is_int($e['name'] ?? null) ? trim((string) $e['name']) : '';
            $reject = static function (string $why) use (&$rejected, $kind, $name, $i) {
                $rejected[] = ['index' => $i, 'kind' => $kind, 'name' => $name, 'reason' => $why];
            };
            if ($name === '' || mb_strlen($name) > 128) {
                $reject('name is required (max 128 characters)');
                continue;
            }
            $key = mb_strtolower($kind . "\0" . $name);
            if (isset($taken[$key])) {
                $reject('an entry with this kind and name already exists');
                continue;
            }
            $e = self::misplacedText($kind, $e);
            // Models often write the relationships as a list.
            $related = $e['definition']['related'] ?? null;
            if (is_array($related) && array_filter($related, 'is_string') === $related) {
                $e['definition']['related'] = implode(',', $related);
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
                'index' => $i,
                'kind' => $kind,
                'name' => $name,
                'description' => $description !== '' ? $description : null,
                'confidence' => $confidence,
                'definition' => $def,
            ];
        }

        return ['accepted' => $accepted, 'rejected' => $rejected];
    }

    /**
     * Smaller models often write the one sentence an entry is about next to the
     * definition instead of in it. Move it there rather than reject the entry.
     *
     * @param array<string, mixed> $e
     * @return array<string, mixed>
     */
    private static function misplacedText(string $kind, array $e): array
    {
        $key = ['term' => 'meaning', 'query' => 'question', 'note' => 'text'][$kind] ?? null;
        $def = $e['definition'] ?? [];
        if ($key === null || !is_array($def) || isset($def[$key])) {
            return $e;
        }
        foreach ([$key, 'description'] as $from) {
            if (is_string($e[$from] ?? null) && trim($e[$from]) !== '') {
                $e['definition'] = [$key => $e[$from]] + $def;
                unset($e[$from]);
                break;
            }
        }

        return $e;
    }
}
