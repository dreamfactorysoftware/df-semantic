<?php

namespace DreamFactory\Core\Semantic;

use DreamFactory\Core\Enums\VerbsMask;

/**
 * Which entries of one service's catalog a caller may know about: those whose every
 * table, the ones a query reaches through `related` included, the caller's role can
 * read. An entry that names no table is visible to all who may read the catalog. Pure
 * apart from the two callbacks; each table's permission is looked up once.
 */
final class Visibility
{
    /** @var array<int|string, bool> */
    private array $readable = [];

    private \Closure $mayGet;
    private \Closure $relations;

    /**
     * @param bool          $everything the caller reads every table, so nothing needs looking up
     * @param callable      $mayGet     fn (string $component): bool, whether the role has GET on a component of the service
     * @param callable|null $relations  SchemaCheck::relations of the service. Without it, as where the
     *                                  database must not be contacted, a query with `related` is not visible.
     */
    public function __construct(private readonly bool $everything, callable $mayGet, ?callable $relations = null)
    {
        $this->mayGet = $mayGet(...);
        $this->relations = $relations === null ? static fn () => null : $relations(...);
    }

    /**
     * Whether a role reads every table of a service: GET on _table/* or _schema/*, and
     * no rule of its own for a part of it that leaves GET out.
     *
     * @param array<int, array<string, mixed>> $rules the role's service access rules
     */
    public static function coversEveryTable(string $service, callable $mayGet, array $rules): bool
    {
        foreach (['_table/', '_schema/'] as $prefix) {
            if (!$mayGet("$prefix*")) {
                continue;
            }
            $exceptions = array_filter($rules, static fn ($r) => strcasecmp((string) ($r['service'] ?? ''), $service) === 0
                && stripos((string) ($r['component'] ?? ''), $prefix) === 0
                && $r['component'] !== "$prefix*"
                && !(VerbsMask::GET_MASK & (int) ($r['verb_mask'] ?? 0)));
            if ($exceptions === []) {
                return true;
            }
        }

        return false;
    }

    public function seesEverything(): bool
    {
        return $this->everything;
    }

    public function seesTable(string $table): bool
    {
        return $this->everything
            || ($this->readable[$table] ??= ($this->mayGet)("_schema/$table") || ($this->mayGet)("_table/$table"));
    }

    public function seesEntry(string $kind, array $def): bool
    {
        if ($this->everything) {
            return true;
        }
        try {
            foreach (array_keys(Definition::references($kind, $def)) as $table) {
                if (!$this->seesTable((string) $table)) {
                    return false;
                }
            }
            foreach ($kind === 'query' ? array_filter(array_map('trim', explode(',', $def['related'] ?? '')), 'strlen') : [] as $relationship) {
                if (!$this->seesRelationship($def['table'], $relationship)) {
                    return false;
                }
            }
        } catch (\TypeError $e) {
            return false; // a malformed stored definition: what it refers to cannot be told
        }

        return true;
    }

    /** Whether every table a relationship (`*`: all of them) reaches is readable. Not when that cannot be told. */
    public function seesRelationship(string $table, string $relationship): bool
    {
        if ($this->everything) {
            return true;
        }
        $relations = ($this->relations)($table);
        if ($relations === null || ($relationship !== '*' && !isset($relations[$relationship]))) {
            return false;
        }
        foreach ($relationship === '*' ? array_merge([], ...array_values($relations)) : $relations[$relationship] as $reached) {
            if (!$this->seesTable($reached)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A SchemaCheck column lookup in which a table the caller cannot read does not exist.
     *
     * @param callable $columnsOf SchemaCheck::forService
     */
    public function columnsOf(callable $columnsOf): callable
    {
        return function (string $table) use ($columnsOf): array|string|null {
            $found = $this->seesTable($table) ? $columnsOf($table) : null;

            return is_string($found) && !$this->seesTable($found) ? null : $found;
        };
    }
}
