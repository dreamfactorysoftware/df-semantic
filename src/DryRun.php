<?php

namespace DreamFactory\Core\Semantic;

use DreamFactory\Core\Enums\DbSimpleTypes;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Facades\ServiceManager;
use DreamFactory\Core\Semantic\Enricher\SemanticModelEnricher;
use DreamFactory\Core\Utility\Session;

/**
 * Proves an entry against the service itself: the service is asked to run the
 * request an agent would send (a metric with its aggregates and grouping; a
 * query or term with its fields, filter, order and related) with limit 1, and
 * whatever it rejects becomes an issue. {param} placeholders are filled with
 * harmless samples of their declared type first.
 */
final class DryRun
{
    /** Column types SUM and AVG have no meaning for; some databases compute a number from them anyway. */
    private const NOT_SUMMABLE = [
        DbSimpleTypes::TYPE_DATE, DbSimpleTypes::TYPE_DATETIME, DbSimpleTypes::TYPE_DATETIME_TZ,
        DbSimpleTypes::TYPE_TIME, DbSimpleTypes::TYPE_TIME_TZ, DbSimpleTypes::TYPE_TIMESTAMP,
        DbSimpleTypes::TYPE_TIMESTAMP_TZ, DbSimpleTypes::TYPE_TIMESTAMP_ON_CREATE,
        DbSimpleTypes::TYPE_TIMESTAMP_ON_UPDATE, DbSimpleTypes::TYPE_BINARY,
    ];

    private const SAMPLES = ['string' => 'x', 'number' => '1', 'integer' => '1', 'boolean' => 'true', 'date' => '2000-01-01'];

    /**
     * Fill {param} placeholders with harmless samples of their declared type,
     * by the same rule (Placeholders) that fills them with a caller's values,
     * so a filter that passes here is one the service accepts once filled.
     *
     * @param array<int, array<string, mixed>> $params
     */
    public static function fill(?string $filter, array $params): ?string
    {
        if ($filter === null || $filter === '') {
            return $filter;
        }
        $values = [];
        foreach (Definition::placeholders($filter) as $name) {
            $values[$name] = 'x';
        }
        foreach ($params as $p) {
            if (is_array($p) && isset($p['name'])) {
                $values[(string) $p['name']] = self::SAMPLES[(string) ($p['type'] ?? 'string')] ?? 'x';
            }
        }

        return Placeholders::fill($filter, $params, $values);
    }

    /**
     * The read requests that exercise an entry.
     *
     * $aggregates: whether the service computes aggregates itself (SQL services do).
     * Elsewhere the MCP daemon reads the columns and computes them, so that read is
     * what gets tried.
     *
     * @return array<int, array{table: string, query: array<string, mixed>}>
     */
    public static function requests(string $kind, array $def, bool $aggregates = true): array
    {
        $params = $def['params'] ?? [];
        switch ($kind) {
            case 'query':
                $q = array_filter([
                    'fields' => implode(',', $def['fields'] ?? []),
                    'filter' => self::fill($def['filter'] ?? null, $params),
                    'order' => $def['order'] ?? null,
                    'related' => $def['related'] ?? null,
                ], static fn ($v) => $v !== null && $v !== '');
                return $q === [] ? [] : [['table' => $def['table'], 'query' => $q + ['limit' => 1]]];
            case 'metric':
                $group = $def['group_by'] ?? [];
                $fields = $group;
                foreach ($def['aggregates'] ?? [] as $a) {
                    if ($aggregates) {
                        $fields[] = "{$a['function']}({$a['field']})";
                    } elseif ($a['field'] !== '*') {
                        $fields[] = $a['field'];
                    }
                }
                $q = array_filter([
                    'fields' => implode(',', array_unique($fields)),
                    'filter' => self::fill($def['filter'] ?? null, $params),
                    'group' => $aggregates ? implode(',', $group) : '',
                ], static fn ($v) => $v !== null && $v !== '');
                return $q === [] ? [] : [['table' => $def['table'], 'query' => $q + ['limit' => 1]]];
            case 'term':
                $map = $def['maps_to'] ?? null;
                return is_array($map) && !empty($map['filter'])
                    ? [['table' => $map['table'], 'query' => ['filter' => $map['filter'], 'limit' => 1]]]
                    : [];
        }

        return [];
    }

    /**
     * DreamFactory silently ignores unknown `related` names, so a dry run cannot
     * catch them: check each against the table's relationships instead.
     *
     * @param string[] $known relationship names on the table
     * @return string[] names in $related that are not relationships ('*' means all)
     */
    public static function unknownRelated(?string $related, array $known): array
    {
        if ($related === null || trim($related) === '') {
            return [];
        }
        $asked = array_filter(array_map('trim', explode(',', $related)), 'strlen');

        return array_values(array_filter($asked, static fn ($n) => $n !== '*' && !in_array($n, $known, true)));
    }

    /**
     * @param array<int, array<string, mixed>> $aggregates
     * @param callable                         $typeOf column name => its type, or null
     * @return string[] SUM and AVG over dates, times and binary data
     */
    public static function unsummable(array $aggregates, callable $typeOf): array
    {
        $issues = [];
        foreach ($aggregates as $a) {
            $type = in_array($a['function'], ['SUM', 'AVG'], true) ? $typeOf($a['field']) : null;
            if (in_array($type, self::NOT_SUMMABLE, true)) {
                $issues[] = "{$a['function']}({$a['field']}) has no meaning: the column holds $type values";
            }
        }

        return $issues;
    }

    /**
     * @return string[] what the service rejected, empty when every request ran
     * @throws NotCheckable when the current role's limits, not the entry, stopped a request
     * @throws \DreamFactory\Core\Exceptions\ServiceUnavailableException when the database cannot be reached
     */
    public static function issues(string $service, string $kind, array $def): array
    {
        $issues = [];
        $svc = ServiceManager::getService($service);
        if ($kind === 'metric') {
            $schema = SchemaCheck::tableSchema($svc, $def['table']);
            $issues = self::unsummable($def['aggregates'], static fn ($f) => $schema?->getColumn($f, true)?->type);
            if ($issues !== []) {
                return $issues;
            }
        }
        if ($kind === 'query' && !empty($def['related'])) {
            try {
                $schema = SchemaCheck::tableSchema($svc, $def['table']);
            } catch (\Throwable $e) {
                SchemaCheck::failIfUnreachable($service, $e->getMessage());
                $schema = null;
            }
            // Database name => the name the API uses: an aliased relationship is returned only under its alias.
            $known = [];
            foreach ($schema ? $schema->getRelations(true) : [] as $r) {
                $known[(string) $r->name] = (string) $r->getName(true);
            }
            foreach (self::unknownRelated($def['related'], $known) as $name) {
                $apiName = SchemaCheck::apiName($known, $name);
                $issues[] = $apiName !== null
                    ? SchemaCheck::missing("relationship $name of {$def['table']}", $apiName)
                    : "related $name is not a relationship of {$def['table']}" . ($known ? ' (known: ' . implode(', ', $known) . ')' : '');
            }
            if ($issues !== []) {
                return $issues;
            }
        }
        $filtersOf = static fn (string $table) => Session::getServiceFilters(Verbs::GET, $service, '_table/' . $table);
        $sql = $svc instanceof \DreamFactory\Core\SqlDb\Services\SqlDb;
        foreach (self::requests($kind, $def, $sql) as $r) {
            $status = 200;
            $message = '';
            try {
                // An inner request with no content of its own reads the OUTER HTTP request body,
                // so during a batch create ({resource:[...]}) this read became "retrieve these
                // records". An empty resource list is content that unwraps to no records.
                $response = ServiceManager::handleRequest($service, Verbs::GET, '_table/' . $r['table'], $r['query'], [], ['resource' => []], null, false);
                $status = method_exists($response, 'getStatusCode') ? (int) $response->getStatusCode() : 200;
                if ($status >= 400) {
                    // df-core escapes error messages for HTML; stored and returned reasons are plain text.
                    $content = method_exists($response, 'getContent') ? $response->getContent() : null;
                    $message = is_array($content) ? ($content['error']['message'] ?? json_encode($content)) : (string) $content;
                    $message = html_entity_decode($message, ENT_QUOTES) ?: "HTTP $status";
                }
            } catch (\Throwable $e) {
                $status = $e instanceof \DreamFactory\Core\Exceptions\RestException ? (int) $e->getStatusCode() : 500;
                $message = $e->getMessage() ?: get_class($e);
            }
            if ($status < 400) {
                continue;
            }
            SchemaCheck::failIfUnreachable($service, $message);
            $issue = "$service rejected " . self::describe($r['query']) . ': ' . $message;
            if (in_array($status, [401, 403], true) || self::readsFiltered($kind, $def, SemanticModelEnricher::relatedResolver($svc), $filtersOf)) {
                throw new NotCheckable($issue);
            }
            $issues[] = $issue;
        }

        return $issues;
    }

    /**
     * Whether a table the entry reads, those reached through `related` included, is record-filtered.
     *
     * @param callable $relatedTables see Definition::references
     * @param callable $filtersOf     table name => the role's record filters on it, empty when there are none
     */
    public static function readsFiltered(string $kind, array $def, callable $relatedTables, callable $filtersOf): bool
    {
        foreach (array_keys(Definition::references($kind, $def, $relatedTables)) as $table) {
            if (!empty($filtersOf((string) $table))) {
                return true;
            }
        }

        return false;
    }

    private static function describe(array $query): string
    {
        unset($query['limit']);

        return implode(', ', array_map(static fn ($k, $v) => "$k \"$v\"", array_keys($query), $query));
    }
}
