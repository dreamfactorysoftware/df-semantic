<?php

namespace DreamFactory\Core\Semantic;

/**
 * Checks an entry's references against a service's live schema.
 *
 * $columnsOf(table) returns the table's column names, or null when the table
 * does not exist (or cannot be read). Pure apart from that callback.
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
            $columns = $columnsOf($table);
            if ($columns === null) {
                $issues[] = "table $table does not exist";
                continue;
            }
            foreach ($fields as $field) {
                if (!in_array($field, $columns, true)) {
                    $issues[] = "column $table.$field does not exist";
                }
            }
        }

        return $issues;
    }

    /** Column lookup against a DreamFactory database service. */
    public static function forService(object $service): callable
    {
        $cache = [];

        return static function (string $table) use ($service, &$cache): ?array {
            if (!array_key_exists($table, $cache)) {
                try {
                    $schema = method_exists($service, 'getTableSchema') ? $service->getTableSchema($table) : null;
                    // The names the API accepts: an aliased field is read, filtered and returned
                    // only under its alias, so that is what an entry must reference.
                    $cache[$table] = $schema
                        ? array_values(array_map(static fn ($c) => (string) $c->getName(true), $schema->getColumns(true)))
                        : null;
                } catch (\Throwable $e) {
                    $cache[$table] = null;
                }
            }

            return $cache[$table];
        };
    }
}
