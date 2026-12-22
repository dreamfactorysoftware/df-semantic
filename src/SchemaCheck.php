<?php

namespace DreamFactory\Core\Semantic;

use DreamFactory\Core\Exceptions\ServiceUnavailableException;

/**
 * Checks an entry's references against a service's schema.
 *
 * $columnsOf(table) returns the table's column names (keyed by database name
 * where known), null when the table does not exist, or, when the table exists
 * but the API knows it by another name (an alias, or other letter case), that
 * name as a string. Pure apart from that callback.
 */
final class SchemaCheck
{
    /**
     * @param array<string, string[]> $references table => fields (Definition::references)
     * @return string[] human-readable problems; empty when the entry matches the schema
     */
    public static function issues(array $references, callable $columnsOf): array
    {
        $issues = [];
        foreach ($references as $table => $fields) {
            $columns = $columnsOf((string) $table);
            if (!is_array($columns)) {
                $issues[] = self::missing("table $table", $columns);
                continue;
            }
            foreach ($fields as $field) {
                if (!in_array($field, $columns, true)) {
                    $issues[] = self::missing("column $table.$field", self::apiName($columns, $field));
                }
            }
        }

        return $issues;
    }

    /** "table x does not exist", plus the name to use when the API has the object under another one. */
    public static function missing(string $what, ?string $apiName): string
    {
        return $apiName === null ? "$what does not exist" : "$what does not exist under that name; the API calls it '$apiName'";
    }

    /**
     * The API name of an object given by its database name or in another letter case.
     *
     * @param array<int|string, string> $databaseToApi
     */
    public static function apiName(array $databaseToApi, string $name): ?string
    {
        foreach ($databaseToApi as $database => $api) {
            if (strcasecmp((string) $database, $name) === 0 || strcasecmp($api, $name) === 0) {
                return $api;
            }
        }

        return null;
    }

    /** Column lookup against a DreamFactory database service. */
    public static function forService(object $service): callable
    {
        $cache = [];
        $names = null;

        return static function (string $table) use ($service, &$cache, &$names): array|string|null {
            if (!array_key_exists($table, $cache)) {
                try {
                    $names ??= self::tableNames($service);
                    $schema = self::tableSchema($service, $table, $names);
                    if ($schema) {
                        // The names the API accepts: an aliased field is read, filtered and returned
                        // only under its alias, so that is what an entry must reference.
                        $cache[$table] = [];
                        foreach ($schema->getColumns(true) as $c) {
                            $cache[$table][(string) $c->name] = (string) $c->getName(true);
                        }
                    } else {
                        $cache[$table] = isset($names[$table])
                            ? null
                            : self::apiName(array_combine(array_values($names), array_map('strval', array_keys($names))), $table);
                    }
                } catch (\Throwable $e) {
                    self::failIfUnreachable($service->getName(), $e->getMessage());
                    $cache[$table] = null;
                }
            }

            return $cache[$table];
        };
    }

    /** @return array<int|string, string> API name => database name of every table of the service */
    public static function tableNames(object $service): array
    {
        $names = [];
        foreach (method_exists($service, 'getTableNames') ? $service->getTableNames() : [] as $t) {
            $names[is_object($t) ? (string) $t->getName(true) : (string) $t] = is_object($t) ? (string) $t->name : (string) $t;
        }

        return $names;
    }

    /**
     * The schema of the table the API serves as $table (exact name), or null.
     *
     * @param array<int|string, string>|null $names tableNames(), when already at hand
     */
    public static function tableSchema(object $service, string $table, ?array $names = null): ?object
    {
        $names ??= self::tableNames($service);

        return isset($names[$table]) ? $service->getTableSchema($names[$table]) : null;
    }

    /**
     * The relationships of a service's tables, all by the names the API uses (aliases).
     *
     * @return callable fn (string $table): ?array<string, string[]>, relationship name => the tables it
     *                  reaches (ref_table, junction_table); null when there is no such table or it cannot be read
     */
    public static function relations(object $service): callable
    {
        $cache = [];
        $names = null;

        return static function (string $table) use ($service, &$cache, &$names): ?array {
            if (!array_key_exists($table, $cache)) {
                $cache[$table] = null;
                try {
                    $names ??= self::tableNames($service);
                    if ($schema = self::tableSchema($service, $table, $names)) {
                        $apiNames = array_flip($names);
                        $relations = [];
                        foreach ($schema->getRelations(true) as $rel) {
                            $r = $rel->toArray();
                            $reached = array_filter([$r['ref_table'] ?? null, $r['junction_table'] ?? null], static fn ($t) => is_string($t) && $t !== '');
                            $relations[(string) $rel->getName(true)] = array_values(array_map(static fn ($t) => (string) ($apiNames[$t] ?? $t), $reached));
                        }
                        $cache[$table] = $relations;
                    }
                } catch (\Throwable $e) {
                    // stays null
                }
            }

            return $cache[$table];
        };
    }

    /**
     * Throw when a failure is about reaching the database rather than about the
     * schema: it says nothing about whether an entry is right.
     *
     * @throws ServiceUnavailableException
     */
    public static function failIfUnreachable(string $service, string $message): void
    {
        $detector = new class {
            use \Illuminate\Database\DetectsLostConnections;

            public function lost(string $message): bool
            {
                return (bool) preg_match('/SQLSTATE\[08|SQLSTATE\[HY000\] \[(1040|2002|2003|2006|2013)\]/', $message)
                    || $this->causedByLostConnection(new \Exception($message));
            }
        };
        if ($detector->lost($message)) {
            throw new ServiceUnavailableException("The database of '$service' cannot be reached: $message");
        }
    }
}
