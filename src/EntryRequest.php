<?php

namespace DreamFactory\Core\Semantic;

/**
 * The read an entry stands for, as a request on the service's own _table API. Pure:
 * it builds the request and never sends it. The one place that turns a definition
 * into query parameters, for the dry run (sample values, one row) and for
 * POST {service}/_request (the caller's values), whose caller sends the request as
 * itself, so roles, masking, limits and audit apply to it like to any other read.
 */
final class EntryRequest
{
    public const DEFAULT_LIMIT = 10;
    public const MAX_LIMIT = 100;

    /** What DreamFactory's filter parser acts on even inside a quoted value. */
    private const NOT_A_LITERAL = '/[<>!]=|\)\s*(?:and|or|nor|xor|&&|\|\|)\s*\(|\bbetween\s.+\sand\s|[\x00-\x1F\x7F]/i';

    /**
     * The table an entry reads and the parameters that say what: no limit, no count.
     *
     * @param array<string, mixed> $def        as Definition::normalize returns it
     * @param callable             $fill       fn (string $filter, array $params): string, fills {param} placeholders
     * @param bool                 $aggregates whether the service computes aggregates itself (SQL services do);
     *                                         elsewhere a metric reads the columns it needs
     * @return array{table: string, query: array<string, string>}|null null when the entry reads no rows of its own
     */
    public static function read(string $kind, array $def, callable $fill, bool $aggregates = true): ?array
    {
        $filter = static fn () => ($def['filter'] ?? '') === '' ? '' : $fill($def['filter'], $def['params'] ?? []);
        switch ($kind) {
            case 'query':
                $q = [
                    'fields' => implode(',', $def['fields'] ?? []),
                    'filter' => $filter(),
                    'order' => $def['order'] ?? '',
                    'related' => $def['related'] ?? '',
                ];
                break;
            case 'metric':
                $group = $def['group_by'] ?? [];
                $read = array_filter(array_column($def['aggregates'] ?? [], 'field'), static fn ($f) => $f !== '*');
                $q = [
                    'fields' => implode(',', $aggregates ? array_keys(self::columns($def)) : array_unique([...$group, ...$read])),
                    'filter' => $filter(),
                    'group' => $aggregates ? implode(',', $group) : '',
                    'order' => $aggregates ? self::order($group) : '',
                ];
                break;
            case 'term':
                $def = $def['maps_to'] ?? [];
                $q = ['filter' => $def['filter'] ?? ''];
                break;
            default:
                return null;
        }
        $q = array_filter($q, static fn ($v) => $v !== '');

        return $q === [] && $kind !== 'query' ? null : ['table' => $def['table'], 'query' => $q];
    }

    /**
     * The request to send for an entry, filled with the caller's values.
     *
     * @param array<string, mixed> $def        as Definition::normalize returns it
     * @param array<string, mixed> $values     param name => value
     * @param int                  $limit      rows to ask for; a query that asks for fewer keeps its own limit
     * @param bool                 $aggregates whether the service computes aggregates itself
     * @param bool                 $lowerKeys  whether the database folds unquoted names to lower case (PostgreSQL)
     * @return array{method: string, path: string, query: array<string, mixed>, columns?: array<int, array{key: string, label: string, aggregate: bool}>}
     *         path is relative to /api/v2 and URL-encoded; columns name a metric's result columns, in their order
     * @throws InvalidDefinition when the entry has nothing to run, or naming each param value that is missing or wrong
     */
    public static function build(string $service, string $kind, array $def, array $values, int $limit, bool $aggregates, bool $lowerKeys = false): array
    {
        if ($kind === 'note') {
            throw new InvalidDefinition(['A note has nothing to run.']);
        }
        if ($kind === 'metric' && !$aggregates) {
            throw new InvalidDefinition(["Service '$service' does not calculate counts and sums itself, so a metric cannot be run as one request."]);
        }
        if ($kind === 'term') {
            $def = self::withValueInFilter($def);
        }
        $read = self::read($kind, $def, static fn (string $filter, array $params) => Placeholders::fill($filter, $params, $values));
        if ($read === null) {
            throw new InvalidDefinition(['A term can be run only when it is mapped to a value or a filter.']);
        }

        $request = [
            'method' => 'GET',
            'path' => rawurlencode($service) . '/_table/' . rawurlencode($read['table']),
            'query' => $read['query'] + ['limit' => min($limit, $def['limit'] ?? $limit)],
        ];
        if ($kind === 'metric') {
            return $request + ['columns' => array_values(self::columns($def, $lowerKeys))];
        }
        $request['query']['include_count'] = true;

        return $request;
    }

    /**
     * A metric's result columns in order, keyed by what to ask for in `fields`:
     * the group columns, then the aggregates. Asked for twice, a column comes back once.
     *
     * `key` is what the column is called in each result row. Other databases than PostgreSQL may
     * fold an aggregate's key too, so compare it ignoring letter case.
     *
     * @return array<int|string, array{key: string, label: string, aggregate: bool}>
     */
    private static function columns(array $def, bool $lowerKeys = false): array
    {
        $out = [];
        foreach ($def['group_by'] ?? [] as $column) {
            $out[$column] ??= ['key' => $column, 'label' => $column, 'aggregate' => false];
        }
        foreach ($def['aggregates'] ?? [] as $a) {
            $key = self::aggregateKey($a['function'], $a['field']);
            $out["{$a['function']}({$a['field']})"] ??= [
                // PostgreSQL also cuts a name to 63 bytes.
                'key' => $lowerKeys ? substr(strtolower($key), 0, 63) : $key,
                'label' => $a['alias'] ?? self::label($a['function'], $a['field']),
                'aggregate' => true,
            ];
        }

        return $out;
    }

    /** The name df-sqldb selects an aggregate AS (Table::parseAggregateExpression). */
    private static function aggregateKey(string $function, string $field): string
    {
        return $function . '_' . ($field === '*' ? 'ALL' : preg_replace('/[^a-zA-Z0-9_]/', '_', $field));
    }

    /**
     * Groups in the order of their columns, so the same request always gives the same rows.
     * None when a column's name cannot be written in `order`, which is split on spaces.
     *
     * @param string[] $group
     */
    private static function order(array $group): string
    {
        return preg_grep('/[\s;]/', $group) === [] ? implode(',', array_unique($group)) : '';
    }

    private static function label(string $function, string $field): string
    {
        if ($field === '*') {
            return 'Count';
        }

        return ['COUNT' => 'Count of', 'SUM' => 'Sum of', 'AVG' => 'Average', 'MIN' => 'Smallest', 'MAX' => 'Largest'][$function] . " $field";
    }

    /** A term's mapped value as a condition of its filter, next to the filter it may have besides. */
    private static function withValueInFilter(array $def): array
    {
        $map = $def['maps_to'] ?? [];
        if (array_key_exists('value', $map)) {
            $is = self::equals($map['field'], $map['value']);
            $def['maps_to']['filter'] = isset($map['filter']) ? "({$map['filter']}) and ($is)" : $is;
        }

        return $def;
    }

    private static function equals(string $field, mixed $value): string
    {
        if ($value === null) {
            return "$field is null";
        }
        if (!is_string($value)) {
            $type = is_bool($value) ? 'boolean' : 'number';

            return "$field = " . Placeholders::fill('{value}', [['name' => 'value', 'type' => $type]], ['value' => $value]);
        }
        $quote = str_contains($value, "'") ? '"' : "'";
        if (str_contains($value, $quote) || preg_match(self::NOT_A_LITERAL, $value)) {
            throw new InvalidDefinition(["The value of $field cannot be written in a filter."]);
        }

        return "$field = $quote$value$quote";
    }
}
