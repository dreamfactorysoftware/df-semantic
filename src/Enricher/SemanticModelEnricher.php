<?php

namespace DreamFactory\Core\Semantic\Enricher;

use DreamFactory\Core\Contracts\DataModelEnricherInterface;
use DreamFactory\Core\Enums\VerbsMask;
use DreamFactory\Core\Semantic\Definition;
use DreamFactory\Core\Semantic\Drafter;
use DreamFactory\Core\Semantic\Models\SemanticEntry;
use DreamFactory\Core\Semantic\SchemaCheck;
use DreamFactory\Core\Services\BaseRestService;

/**
 * Adds a service's APPROVED catalog entries to its condensed data model (the
 * model MCP get_data_model serves), under `semantics`, and annotates columns
 * with the meaning of the column and of mapped values.
 *
 * The block is what an agent reads, so it is kept flat and short: one object
 * per glossary term with the mapping inlined, warnings as plain sentences
 * ahead of the metrics, and no null keys. Tool-style details (prefixed vs
 * merged names, the service argument) are the MCP daemon's job: it rewrites
 * `run_with` for the endpoint it serves.
 *
 * Scoping: the model reaching an enricher lists only tables the caller can
 * read, so an entry is included only when every table it references is in the
 * model, and every column it names is still there (a stale entry is left out
 * rather than misleading the agent). Visibility is computed from the model it
 * receives, so columns an earlier enricher removed (df-schema-contracts runs
 * first) count as gone. Tables a query reaches through `related` are
 * references too. An entry that references no table at all (a note without
 * applies_to, a term without maps_to) reaches only callers that can read
 * every table of the service, unless an admin marked it service_wide.
 */
class SemanticModelEnricher implements DataModelEnricherInterface
{
    public const GUIDANCE = 'Approved business definitions for this data. Follow them instead of guessing: read business terms '
        . 'and coded values from the glossary, heed the warnings, and when a question matches a metric or verified query '
        . 'run it with its run_with tool and arguments, filling {param} placeholders with the caller\'s values (quote '
        . 'strings and dates unless the filter already quotes them). Tables under other_tables have no definitions '
        . 'here but do exist: call get_data_model before answering about them. If a question uses a term '
        . 'not defined here, say which interpretation you took.';

    /** Uncovered table names listed in the block before the list is cut with a count. */
    public const OTHER_TABLES_MAX = 60;

    /** @var int[] entries read as if approved, see withApproved() */
    private static array $asApproved = [];

    /**
     * Runs $fn with these entries taken as approved, for a preview of what
     * approving them would change. Nothing is stored.
     *
     * @param int[] $ids
     */
    public static function withApproved(array $ids, callable $fn): mixed
    {
        $before = self::$asApproved;
        self::$asApproved = array_values(array_unique(array_map('intval', $ids)));
        try {
            return $fn();
        } finally {
            self::$asApproved = $before;
        }
    }

    /** df-core runs enrichers by priority, lowest first; after shaping ones such as contracts (-100). */
    public function priority(): int
    {
        return 0;
    }

    public function enrich(array $model, BaseRestService $service): array
    {
        $entries = SemanticEntry::where('service_id', $service->getServiceId())
            ->where(static fn ($q) => $q->where('status', 'approved')
                ->when(self::$asApproved !== [], static fn ($q) => $q->orWhereIn('id', self::$asApproved)))
            ->orderBy('kind')->orderBy('name')
            ->get()
            ->map(static fn (SemanticEntry $e) => [
                'kind' => $e->kind, 'name' => $e->name, 'description' => $e->description, 'definition' => $e->definition ?? [],
            ])->all();

        if ($entries === []) {
            return $model;
        }

        return self::apply($model, $entries, $service->getName(), self::readsEveryTable($service), self::relatedResolver($service));
    }

    /** Whether the current session can GET every table of the service (as GET _table lists them). */
    public static function readsEveryTable(BaseRestService $service): bool
    {
        if (\DreamFactory\Core\Utility\Session::isSysAdmin()) {
            return true;
        }
        if (!method_exists($service, 'getTableNames')) {
            return false;
        }
        try {
            foreach ($service->getTableNames() as $t) {
                $name = is_object($t) ? (string) $t->getName(true) : (string) $t;
                if (!(VerbsMask::GET_MASK & (int) $service->getPermissions('_table/' . $name))) {
                    return false;
                }
            }
        } catch (\Throwable $e) {
            return false;
        }

        return true;
    }

    /**
     * Relationship name => the tables it reaches (ref_table, junction_table),
     * from the service schema, all by the names the API uses (aliases). An unknown name resolves to itself, which is
     * not a table in the model, so the entry is left out.
     */
    public static function relatedResolver(object $service): callable
    {
        $relations = SchemaCheck::relations($service);

        return static function (string $table, string $relationship) use ($relations): array {
            $known = $relations($table) ?? [];
            if ($relationship === '*') {
                return array_values(array_unique(array_merge([], ...array_values($known))));
            }

            return $known[$relationship] ?? [$relationship];
        };
    }

    /**
     * Pure form of enrich(), for tests.
     *
     * @param array<string, mixed>              $model
     * @param array<int, array<string, mixed>>  $entries approved entries: kind, name, description, definition
     * @param bool                              $readsEveryTable whether the caller can read every table of the
     *                                          service (entries without a table reference need it, unless service_wide)
     * @param callable|null                     $relatedTables see Definition::references
     * @return array<string, mixed>
     */
    public static function apply(array $model, array $entries, string $serviceName, bool $readsEveryTable = false, ?callable $relatedTables = null): array
    {
        if ($entries === []) {
            return $model;
        }
        $tables = $model['tables'] ?? [];
        $columnsOf = static function (string $table) use ($tables): ?array {
            if (!isset($tables[$table])) {
                return null;
            }

            return array_map(static fn ($c) => (string) ($c['name'] ?? ''), $tables[$table]['columns'] ?? []);
        };

        $sections = ['warnings' => [], 'glossary' => [], 'metrics' => [], 'verified_queries' => [], 'notes' => []];
        $omitted = 0;
        $covered = [];
        foreach ($entries as $e) {
            // One malformed stored entry must never cost the agent the whole block.
            try {
                $kind = (string) $e['kind'];
                $def = is_array($e['definition'] ?? null) ? $e['definition'] : [];
                $refs = Definition::references($kind, $def, $relatedTables);
                $hidden = array_diff(array_keys($refs), array_keys($tables));
                if ($hidden !== [] || SchemaCheck::issues($refs, $columnsOf) !== []) {
                    $omitted++;
                    continue;
                }
                if ($refs === [] && empty($def['service_wide']) && !$readsEveryTable) {
                    $omitted++;
                    continue;
                }
                $built = self::build($e, $kind, $def, $serviceName);
            } catch (\Throwable $ex) {
                $omitted++;
                continue;
            }
            if ($built === null) {
                $omitted++;
                continue;
            }
            foreach (array_keys($refs) as $t) {
                $covered[$t] = true;
            }
            $sections[$built[0]][] = $built[1];
            if ($kind === 'term') {
                $map = is_array($def['maps_to'] ?? null) ? $def['maps_to'] : [];
                if (isset($map['field']) && array_key_exists('value', $map)) {
                    $model['tables'] = self::annotateValue($model['tables'], $map['table'], $map['field'], $map['value'], (string) $e['name']);
                } elseif (isset($map['field']) && empty($map['filter'])) {
                    $meaning = is_string($def['meaning'] ?? null) && $def['meaning'] !== '' ? ": {$def['meaning']}" : '';
                    $model['tables'] = self::annotateColumn($model['tables'], $map['table'], $map['field'], $e['name'] . $meaning);
                }
            }
        }

        // Always a JSON object keyed by the stored value, also when the values are 0, 1, 2, ...
        foreach ($model['tables'] ?? [] as $t => $table) {
            foreach ($table['columns'] ?? [] as $i => $col) {
                if (isset($col['value_meanings'])) {
                    $model['tables'][$t]['columns'][$i]['value_meanings'] = (object) $col['value_meanings'];
                }
            }
        }

        if (array_merge(...array_values($sections)) === []) {
            return $model;
        }
        // Tables the catalog says nothing about, so the agent knows they exist and
        // where to look, instead of concluding from the block that the data is absent.
        $other = array_values(array_filter(array_keys($tables), static fn ($t) => !isset($covered[(string) $t])));
        if (count($other) > self::OTHER_TABLES_MAX) {
            $rest = count($other) - self::OTHER_TABLES_MAX;
            $other = array_merge(array_slice($other, 0, self::OTHER_TABLES_MAX), ["… $rest more"]);
        }
        $model['semantics'] = self::compact([
            'guidance' => self::GUIDANCE,
            'warnings' => $sections['warnings'] ?: null,
            'glossary' => $sections['glossary'] ?: null,
            'metrics' => $sections['metrics'] ?: null,
            'verified_queries' => $sections['verified_queries'] ?: null,
            'notes' => $sections['notes'] ?: null,
            'other_tables' => $other ?: null,
        ]);
        if ($omitted > 0) {
            // Count only: names of out-of-scope entries could leak what other tables hold.
            $model['semantics']['omitted'] = $omitted;
        }

        return $model;
    }

    /**
     * The block section and item for one in-scope entry, or null when the
     * stored definition is unusable.
     *
     * @return array{0: string, 1: mixed}|null
     */
    private static function build(array $e, string $kind, array $def, string $serviceName): ?array
    {
        $name = (string) $e['name'];
        $description = is_string($e['description'] ?? null) ? Drafter::withoutConfidence($e['description']) : null;
        switch ($kind) {
            case 'term':
                $map = is_array($def['maps_to'] ?? null) ? $def['maps_to'] : [];
                // A mapped value of null is a value ("no payment yet"), so it is kept.
                return ['glossary', self::compact([
                    'term' => $name,
                    'meaning' => $def['meaning'] ?? null,
                    'synonyms' => $def['synonyms'] ?? null,
                    'table' => $map['table'] ?? null,
                    'field' => $map['field'] ?? null,
                ]) + (array_key_exists('value', $map) ? ['value' => $map['value']] : []) + self::compact([
                    'filter' => $map['filter'] ?? null,
                ])];
            case 'metric':
                if (!is_string($def['table'] ?? null) || !is_array($def['aggregates'] ?? null)) {
                    return null;
                }
                return ['metrics', self::compact([
                    'name' => $name,
                    'description' => $description,
                    'unit' => $def['unit'] ?? null,
                    'examples' => $def['examples'] ?? null,
                    'params' => $def['params'] ?? null,
                    'run_with' => [
                        'tool' => 'aggregate_data',
                        'service' => $serviceName,
                        'arguments' => self::compact([
                            'table_name' => $def['table'],
                            'aggregates' => $def['aggregates'],
                            'filter' => $def['filter'] ?? null,
                            'group_by' => $def['group_by'] ?? null,
                        ]),
                    ],
                ])];
            case 'query':
                if (!is_string($def['table'] ?? null)) {
                    return null;
                }
                return ['verified_queries', self::compact([
                    'name' => $name,
                    'question' => $def['question'] ?? null,
                    'description' => $description,
                    'examples' => $def['examples'] ?? null,
                    'params' => $def['params'] ?? null,
                    'run_with' => [
                        'tool' => 'get_table_data',
                        'service' => $serviceName,
                        'arguments' => self::compact([
                            'table_name' => $def['table'],
                            'fields' => $def['fields'] ?? null,
                            'filter' => $def['filter'] ?? null,
                            'order' => $def['order'] ?? null,
                            'limit' => $def['limit'] ?? null,
                            'related' => $def['related'] ?? null,
                        ]),
                    ],
                ])];
            case 'note':
                return [($def['severity'] ?? 'warning') === 'info' ? 'notes' : 'warnings', self::noteLine($name, $def)];
        }

        return null;
    }

    /**
     * "name (tables it is about): text", a sentence the agent can act on without parsing.
     * A name that only repeats how the text begins is left out: "tables it is about: text".
     */
    private static function noteLine(string $name, array $def): string
    {
        $about = [];
        foreach ($def['applies_to'] ?? [] as $t) {
            if (is_array($t) && isset($t['table'])) {
                $about[] = isset($t['field']) ? "{$t['table']}.{$t['field']}" : $t['table'];
            }
        }
        $scope = implode(', ', array_unique($about));
        $text = is_string($def['text'] ?? null) ? $def['text'] : '';
        if (self::beginsWith($text, $name)) {
            return $scope === '' ? $text : "$scope: $text";
        }

        return $name . ($scope === '' ? '' : " ($scope)") . ": $text";
    }

    /** Whether $text begins with $name, whatever the letter case, spacing and the punctuation $name ends with. */
    private static function beginsWith(string $text, string $name): bool
    {
        $plain = static fn (string $s) => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $s)));
        $start = (string) preg_replace('/[\s\p{P}]+\z/u', '', $plain($name));

        return $start !== '' && str_starts_with($plain($text), $start);
    }

    /** Drop null keys so the block stays small. */
    private static function compact(array $a): array
    {
        return array_filter($a, static fn ($v) => $v !== null);
    }

    /** @param array<string, array<string, mixed>> $tables */
    private static function annotateColumn(array $tables, string $table, string $field, string $meaning): array
    {
        foreach ($tables[$table]['columns'] ?? [] as $i => $col) {
            if (($col['name'] ?? null) === $field) {
                $tables[$table]['columns'][$i]['meaning'] = isset($col['meaning']) ? "{$col['meaning']}; $meaning" : $meaning;
            }
        }

        return $tables;
    }

    /** @param array<string, array<string, mixed>> $tables */
    private static function annotateValue(array $tables, string $table, string $field, mixed $value, string $term): array
    {
        if ($value !== null && !is_scalar($value)) {
            return $tables; // stored before maps_to.value was validated; nothing sensible to key it by
        }
        foreach ($tables[$table]['columns'] ?? [] as $i => $col) {
            if (($col['name'] ?? null) === $field) {
                $tables[$table]['columns'][$i]['value_meanings'][is_bool($value) || $value === null ? strtolower(var_export($value, true)) : (string) $value] = $term;
            }
        }

        return $tables;
    }
}
