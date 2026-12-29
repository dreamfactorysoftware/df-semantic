<?php

namespace DreamFactory\Core\Semantic;

use DreamFactory\Core\Enums\DbSimpleTypes;
use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Facades\ServiceManager;
use DreamFactory\Core\Semantic\Enricher\SemanticModelEnricher;
use DreamFactory\Core\Utility\Session;

/**
 * Proves an entry against the service itself: the service is asked to run the
 * request an agent would send (a metric with its aggregates and grouping; a
 * query or term with its fields, filter, order and related) with limit 1, and
 * whatever it rejects becomes an issue. {param} placeholders are filled with
 * harmless samples of their declared type first. Everything runs with the
 * caller's own access: an entry on a table the caller cannot read is not checked.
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
     * The read requests that exercise an entry: the one EntryRequest builds, with
     * sample values and one row.
     *
     * $aggregates: whether the service computes aggregates itself (SQL services do).
     * Elsewhere the MCP daemon reads the columns and computes them, so that read is
     * what gets tried.
     *
     * @return array<int, array{table: string, query: array<string, mixed>}>
     */
    public static function requests(string $kind, array $def, bool $aggregates = true): array
    {
        $read = EntryRequest::read($kind, $def, self::fill(...), $aggregates);

        return $read === null || $read['query'] === [] ? [] : [['table' => $read['table'], 'query' => $read['query'] + ['limit' => 1]]];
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
     * What the schema alone shows to be wrong beyond missing tables and columns
     * (SchemaCheck), which the service would not refuse: SUM and AVG over dates, and
     * relationships the table does not have.
     *
     * @param callable|null $mayKnow fn (string $relationship): bool; one that fails it counts as one the table does not have
     * @return string[]
     * @throws \DreamFactory\Core\Exceptions\ServiceUnavailableException when the database cannot be reached
     */
    public static function schemaIssues(object $svc, string $kind, array $def, ?callable $mayKnow = null): array
    {
        if ($kind === 'metric') {
            $schema = SchemaCheck::tableSchema($svc, $def['table']);

            return self::unsummable($def['aggregates'], static fn ($f) => $schema?->getColumn($f, true)?->type);
        }
        if ($kind !== 'query' || empty($def['related'])) {
            return [];
        }
        try {
            $schema = SchemaCheck::tableSchema($svc, $def['table']);
        } catch (\Throwable $e) {
            SchemaCheck::failIfUnreachable($svc->getName(), $e->getMessage());
            $schema = null;
        }
        // Database name => the name the API uses: an aliased relationship is returned only under its alias.
        $known = [];
        foreach ($schema ? $schema->getRelations(true) : [] as $r) {
            $name = (string) $r->getName(true);
            if ($mayKnow === null || $mayKnow($name)) {
                $known[(string) $r->name] = $name;
            }
        }
        $issues = [];
        foreach (self::unknownRelated($def['related'], $known) as $name) {
            $apiName = SchemaCheck::apiName($known, $name);
            $issues[] = $apiName !== null
                ? SchemaCheck::missing("relationship $name of {$def['table']}", $apiName)
                : "related $name is not a relationship of {$def['table']}" . ($known ? ' (known: ' . implode(', ', $known) . ')' : '');
        }

        return $issues;
    }

    /** Whether the service computes SUM, COUNT, AVG, MIN and MAX itself, as a `fields` parameter asks for them. */
    public static function computesAggregates(object $svc): bool
    {
        return $svc instanceof \DreamFactory\Core\SqlDb\Services\SqlDb;
    }

    /** Whether the database folds the names it gives aggregates to lower case. Told from the type, without connecting. */
    public static function lowersAggregateKeys(object $svc): bool
    {
        return $svc instanceof \DreamFactory\Core\SqlDb\Services\PostgreSqlDb
            || $svc instanceof \DreamFactory\Core\Aws\Services\RedshiftDb;
    }

    /**
     * Tables the dry run reads for this entry: the table of its request, and a
     * metric's or query's table when its schema is looked up.
     *
     * @return string[]
     */
    public static function tables(string $kind, array $def): array
    {
        $tables = array_column(self::requests($kind, $def), 'table');
        if ($kind === 'metric' || ($kind === 'query' && !empty($def['related']))) {
            $tables[] = $def['table'];
        }

        return array_values(array_unique(array_map('strval', $tables)));
    }

    /**
     * Tables the dry run would read that this session may not GET through
     * _table. $canRead (service, table) => bool defaults to the session's role.
     *
     * @return string[]
     */
    public static function unreadable(string $service, string $kind, array $def, ?callable $canRead = null): array
    {
        $canRead ??= static fn (string $s, string $t): bool => Session::isSysAdmin()
            || (bool) Session::checkServicePermission(Verbs::GET, $s, '_table/' . $t, Session::getRequestor(), false);

        return array_values(array_filter(self::tables($kind, $def), static fn ($t) => !$canRead($service, $t)));
    }

    public static function notCheckable(string $service, array $tables): string
    {
        $list = implode(', ', array_map(static fn ($t) => "_table/$t", $tables));

        return "not checked: the entry reads $list of $service, which needs GET access to "
            . (count($tables) === 1 ? 'that resource' : 'those resources') . ' in this role';
    }

    /**
     * @return string[] what the service rejected, empty when every request ran
     * @throws NotCheckable when the current role's limits, not the entry, stopped a request
     * @throws \DreamFactory\Core\Exceptions\ServiceUnavailableException when the database cannot be reached
     */
    public static function issues(string $service, string $kind, array $def): array
    {
        $unreadable = self::unreadable($service, $kind, $def);
        if ($unreadable !== []) {
            throw new NotCheckable(self::notCheckable($service, $unreadable));
        }
        $svc = ServiceManager::getService($service);
        $issues = self::schemaIssues($svc, $kind, $def);
        if ($issues !== []) {
            return $issues;
        }
        // the last argument: only ask whether there are filters
        $filtersOf = static fn (string $table) => Session::getServiceFilters(Verbs::GET, $service, '_table/' . $table, ServiceRequestorTypes::API, false);
        foreach (self::requests($kind, $def, self::computesAggregates($svc)) as $r) {
            $status = 200;
            $message = '';
            try {
                // An inner request with no content of its own reads the OUTER HTTP request body,
                // so during a batch create ({resource:[...]}) this read became "retrieve these
                // records". An empty resource list is content that unwraps to no records.
                $response = ServiceManager::handleRequest($service, Verbs::GET, '_table/' . $r['table'], $r['query'], [], ['resource' => []]);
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
