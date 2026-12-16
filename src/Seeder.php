<?php

namespace DreamFactory\Core\Semantic;

/**
 * Draft glossary terms from what the database already says about itself:
 * table and column descriptions and labels recorded in DreamFactory's schema
 * extras (db_table_extras / db_field_extras) and column comments the SQL
 * driver reads from the database (MySQL, PostgreSQL). Nothing here is
 * invented: a candidate exists only where someone wrote a description, a
 * label or a comment.
 *
 * collect() reads a service; candidates() is pure and unit-testable.
 */
final class Seeder
{
    public const SOURCE = 'seeded';

    /**
     * Descriptive metadata of every table the service exposes.
     *
     * @return array<int, array{name: string, label: ?string, description: ?string,
     *   columns: array<int, array{name: string, label: ?string, description: ?string, comment: ?string}>}>
     */
    public static function collect(object $svc): array
    {
        $tables = [];
        foreach ($svc->getTableNames() as $t) {
            $name = is_object($t) ? $t->name : (string) $t;
            try {
                $schema = $svc->getTableSchema($name);
            } catch (\Throwable $e) {
                continue;
            }
            if (!$schema) {
                continue;
            }
            $columns = [];
            foreach ($schema->getColumns(true) as $c) {
                $columns[] = [
                    'name' => (string) $c->getName(true),
                    'label' => isset($c->label) ? (string) $c->label : null,
                    'description' => isset($c->description) ? (string) $c->description : null,
                    'comment' => isset($c->comment) ? (string) $c->comment : null,
                ];
            }
            $tables[] = [
                'name' => (string) $schema->getName(true),
                'label' => isset($schema->label) ? (string) $schema->label : null,
                'description' => isset($schema->description) ? (string) $schema->description : null,
                'columns' => $columns,
            ];
        }

        return $tables;
    }

    /**
     * Draft term candidates for the tables collect() returns.
     *
     * - A table description becomes a term named after the table (its label when
     *   it has one) that maps to the table.
     * - A column description, or failing that its database comment, becomes a term
     *   named after the column (its label when it has one) that maps to the column.
     * - A column with only a label becomes a term whose meaning names the column,
     *   so the agent can resolve the human word to the stored name.
     * - Names are unique within the result and against $existing; a clash gets the
     *   table appended.
     * - A table or column that an entry of $existing already describes (a term
     *   mapped to it as a whole, under any name) yields no candidate and is
     *   counted in $skipped.
     *
     * Each candidate is {kind, name, description, definition} where description
     * records where it came from, and definition.synonyms carries the raw names.
     *
     * @param array<int, array<string, mixed>> $tables
     * @param array<int, array{name: string, definition: ?array<string, mixed>}> $existing terms already in the catalog
     * @return array<int, array<string, mixed>>
     */
    public static function candidates(array $tables, array $existing = [], ?int &$skipped = null): array
    {
        $out = [];
        $taken = $described = [];
        $skipped = 0;
        foreach ($existing as $e) {
            $taken[mb_strtolower((string) $e['name'])] = true;
            $map = $e['definition']['maps_to'] ?? null;
            if (is_array($map) && isset($map['table']) && !array_key_exists('value', $map) && !isset($map['filter'])) {
                $described[$map['table'] . "\0" . ($map['field'] ?? '')] = true;
            }
        }
        $claim = static function (string $name, string $table) use (&$taken): string {
            $base = $name;
            $name = self::clip($base);
            $scoped = '(' . self::clip($table, 60) . ')';
            for ($i = 1; isset($taken[mb_strtolower($name)]); $i++) {
                // The suffix goes on after the cut, so every try gives another name.
                $suffix = ' ' . $scoped . ($i > 1 ? " $i" : '');
                $name = self::clip($base, 128 - mb_strlen($suffix)) . $suffix;
            }
            $taken[mb_strtolower($name)] = true;

            return $name;
        };

        foreach ($tables as $t) {
            $table = (string) ($t['name'] ?? '');
            if ($table === '') {
                continue;
            }
            $label = self::clean($t['label'] ?? null);
            $desc = self::clean($t['description'] ?? null);
            if ($desc !== '' && isset($described["$table\0"])) {
                $skipped++;
            } elseif ($desc !== '') {
                $name = $label !== '' ? $label : self::humanize($table);
                $syn = array_values(array_unique(array_filter([$table, $label], static fn ($s) => $s !== '' && strcasecmp($s, $name) !== 0)));
                $out[] = [
                    'kind' => 'term',
                    'name' => $claim($name, $table),
                    'description' => "Seeded from the description of table $table.",
                    'definition' => array_filter([
                        'meaning' => $desc,
                        'synonyms' => $syn ?: null,
                        'maps_to' => ['table' => $table],
                    ], static fn ($v) => $v !== null),
                ];
            }
            foreach ($t['columns'] ?? [] as $c) {
                $column = (string) ($c['name'] ?? '');
                if ($column === '') {
                    continue;
                }
                $clabel = self::clean($c['label'] ?? null);
                $cdesc = self::clean($c['description'] ?? null);
                $comment = self::clean($c['comment'] ?? null);
                $meaning = $cdesc !== '' ? $cdesc : $comment;
                if ($meaning === '' && $clabel === '') {
                    continue;
                }
                if (isset($described["$table\0$column"])) {
                    $skipped++;
                    continue;
                }
                $name = $clabel !== '' ? $clabel : self::humanize($column);
                if ($meaning === '') {
                    $meaning = "The $clabel: column $column of $table.";
                    $from = "Seeded from the label of $table.$column.";
                } else {
                    $from = $cdesc !== '' ? "Seeded from the description of $table.$column." : "Seeded from the database comment on $table.$column.";
                }
                $syn = array_values(array_unique(array_filter([$column, $clabel], static fn ($s) => $s !== '' && strcasecmp($s, $name) !== 0)));
                $out[] = [
                    'kind' => 'term',
                    'name' => $claim($name, $table),
                    'description' => $from,
                    'definition' => array_filter([
                        'meaning' => $meaning,
                        'synonyms' => $syn ?: null,
                        'maps_to' => ['table' => $table, 'field' => $column],
                    ], static fn ($v) => $v !== null),
                ];
            }
        }

        return $out;
    }

    /** "dept_emp" -> "dept emp"; "OrderDate" is left alone. */
    public static function humanize(string $identifier): string
    {
        return trim(preg_replace('/[_\s]+/', ' ', $identifier));
    }

    private static function clean(mixed $v): string
    {
        return trim((string) ($v ?? ''));
    }

    private static function clip(string $name, int $max = 128): string
    {
        return mb_strlen($name) > $max ? rtrim(mb_substr($name, 0, $max - 3)) . '...' : $name;
    }
}
