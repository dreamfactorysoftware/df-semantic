<?php

namespace DreamFactory\Core\Semantic;

/**
 * Shape and meaning of the four kinds of catalog entry. Pure: no Laravel, no
 * database, so it is unit-testable and reusable by drafting code.
 *
 * term    {meaning, synonyms?: string[], maps_to?: {table, field?, value?: scalar, filter?}, service_wide?: bool}
 * metric  {table, aggregates: [{function, field, alias?}], filter?, group_by?: string[], unit?, params?, examples?}
 *         (the arguments of the MCP aggregate_data tool)
 * query   {question, table, fields?: string[], filter?, order?, limit?, related?, params?, examples?}
 *         (the arguments of the MCP get_table_data tool)
 * note    {text, severity?: info|warning, applies_to?: [{table, field?}], service_wide?: bool}
 *         (a caveat or trap the agent must know: test rows, a misleading view name, a sentinel date)
 *
 * service_wide (terms and notes only): an entry that references no table is shown only to
 * callers that can read every table of the service, unless an admin marks it service_wide,
 * in which case anyone who can read the service's data model sees it.
 *
 * params: [{name, type: string|number|integer|boolean|date, description?}]. A filter refers to a
 * param as {name}; every placeholder must be declared and every declared param used. Every param
 * must be supplied when the entry runs: `required` is stored as true and false is refused.
 * `limit` and `offset` are reserved (the query tool's paging arguments).
 *
 * Table, column and relationship names are the ones the REST API accepts (the alias when one is
 * set). Any non-empty name without control characters is well formed; SchemaCheck decides whether
 * the service has it.
 *
 * Every text value must be a string (numbers are accepted and kept as text); a list or object
 * where text is expected is a validation error, never cast.
 * examples: question phrasings this metric or query answers, for matching a user's question.
 */
final class Definition
{
    public const KINDS = ['term', 'metric', 'query', 'note'];
    public const FUNCTIONS = ['SUM', 'COUNT', 'AVG', 'MIN', 'MAX'];
    public const PARAM_TYPES = ['string', 'number', 'integer', 'boolean', 'date'];
    public const SEVERITIES = ['info', 'warning'];
    public const RESERVED_PARAMS = ['limit', 'offset'];

    /**
     * Validate and normalise a definition.
     *
     * @return array<string, mixed>
     * @throws InvalidDefinition
     */
    public static function normalize(string $kind, mixed $def): array
    {
        $errors = [];
        if (!in_array($kind, self::KINDS, true)) {
            throw new InvalidDefinition(["kind must be one of: " . implode(', ', self::KINDS)]);
        }
        if (!is_array($def)) {
            throw new InvalidDefinition(['definition must be an object']);
        }

        $out = match ($kind) {
            'term' => self::term($def, $errors),
            'metric' => self::metric($def, $errors),
            'query' => self::query($def, $errors),
            'note' => self::note($def, $errors),
        };
        if (($kind === 'term' || $kind === 'note') && array_key_exists('service_wide', $def)) {
            if (!is_bool($def['service_wide'])) {
                $errors[] = 'service_wide must be true or false';
            } elseif ($def['service_wide']) {
                $out['service_wide'] = true;
            }
        }
        if ($kind === 'metric' || $kind === 'query') {
            $out['params'] = self::params($def['params'] ?? [], $out['filter'] ?? null, $errors);
            if ($out['params'] === []) {
                unset($out['params']);
            }
            $examples = self::strings($def['examples'] ?? null, 'examples', $errors);
            if ($examples !== []) {
                $out['examples'] = $examples;
            }
        }
        if ($errors !== []) {
            throw new InvalidDefinition($errors);
        }

        return $out;
    }

    /**
     * Tables and fields an entry depends on, for schema checks and role scoping.
     * Fields named inside a free-text filter are not parsed out.
     *
     * $relatedTables resolves a query's `related` relationship names to the
     * tables they reach: fn (string $table, string $relationship) => string[]
     * (`*` stands for every relationship of the table). Without it, `related`
     * adds nothing (the dry run checks the names instead).
     *
     * @return array<string, string[]> table => fields
     */
    public static function references(string $kind, array $def, ?callable $relatedTables = null): array
    {
        $refs = [];
        $add = static function (?string $table, array $fields = []) use (&$refs) {
            if ($table === null || $table === '') {
                return;
            }
            $refs[$table] = array_values(array_unique(array_merge($refs[$table] ?? [], array_filter($fields, static fn ($f) => $f !== '*'))));
        };
        switch ($kind) {
            case 'term':
                $map = $def['maps_to'] ?? null;
                if (is_array($map)) {
                    $add($map['table'] ?? null, isset($map['field']) ? [$map['field']] : []);
                }
                break;
            case 'metric':
                $add($def['table'] ?? null, array_merge(
                    array_map(static fn ($a) => (string) ($a['field'] ?? '*'), $def['aggregates'] ?? []),
                    $def['group_by'] ?? []
                ));
                break;
            case 'query':
                $add($def['table'] ?? null, $def['fields'] ?? []);
                if ($relatedTables !== null && is_string($def['related'] ?? null) && is_string($def['table'] ?? null)) {
                    foreach (array_filter(array_map('trim', explode(',', $def['related'])), 'strlen') as $rel) {
                        foreach ($relatedTables($def['table'], $rel) as $t) {
                            $add(is_string($t) ? $t : null);
                        }
                    }
                }
                break;
            case 'note':
                foreach ($def['applies_to'] ?? [] as $target) {
                    if (is_array($target)) {
                        $add($target['table'] ?? null, isset($target['field']) ? [$target['field']] : []);
                    }
                }
                break;
        }

        return $refs;
    }

    /** @return string[] placeholder names in a filter, e.g. "created_date > {since}" -> ["since"] */
    public static function placeholders(?string $filter): array
    {
        if ($filter === null || $filter === '') {
            return [];
        }
        preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $filter, $m);

        return array_values(array_unique($m[1]));
    }

    private static function term(array $def, array &$errors): array
    {
        $out = ['meaning' => self::text($def, 'meaning', true, $errors)];
        $syn = self::strings($def['synonyms'] ?? null, 'synonyms', $errors);
        if ($syn !== []) {
            $out['synonyms'] = $syn;
        }
        if (isset($def['maps_to'])) {
            $map = $def['maps_to'];
            if (!is_array($map) || !self::isName($map['table'] ?? null)) {
                $errors[] = 'maps_to needs a table';
            } else {
                $clean = ['table' => $map['table']];
                if (isset($map['field'])) {
                    if (self::isName($map['field']) && $map['field'] !== '*') {
                        $clean['field'] = $map['field'];
                    } else {
                        $errors[] = 'maps_to.field must be a column name';
                    }
                }
                // Without a field, a null value says nothing and counts as left out.
                if (array_key_exists('value', $map) && ($map['value'] !== null || isset($map['field']))) {
                    if (!isset($clean['field'])) {
                        $errors[] = 'maps_to.value needs maps_to.field';
                    } elseif ($map['value'] !== null && !is_scalar($map['value'])) {
                        $errors[] = 'maps_to.value must be a single value (string, number, boolean or null)';
                    } else {
                        $clean['value'] = $map['value'];
                    }
                }
                if (isset($map['filter'])) {
                    $filter = self::scalarText($map['filter'], 'maps_to.filter', $errors);
                    if ($filter !== null && trim($filter) !== '') {
                        $clean['filter'] = $filter;
                    }
                }
                $out['maps_to'] = $clean;
            }
        }

        return $out;
    }

    private static function metric(array $def, array &$errors): array
    {
        $out = ['table' => self::ident($def, 'table', $errors)];
        $aggs = $def['aggregates'] ?? null;
        if (!is_array($aggs) || $aggs === []) {
            $errors[] = 'aggregates needs at least one {function, field}';
            $aggs = [];
        }
        $out['aggregates'] = [];
        foreach ($aggs as $i => $a) {
            if (!is_array($a)) {
                $errors[] = "aggregates[$i] must be {function, field, alias?}";
                continue;
            }
            $fn = strtoupper((string) self::scalarText($a['function'] ?? '', "aggregates[$i].function", $errors));
            $field = (string) self::scalarText($a['field'] ?? '', "aggregates[$i].field", $errors);
            if (!in_array($fn, self::FUNCTIONS, true)) {
                $errors[] = "aggregates[$i].function must be one of " . implode(', ', self::FUNCTIONS);
            }
            if (!self::isName($field)) {
                $errors[] = "aggregates[$i].field must be a column name or *";
            } elseif ($field === '*' && $fn !== 'COUNT') {
                $errors[] = "aggregates[$i]: * only works with COUNT";
            }
            $agg = ['function' => $fn, 'field' => $field];
            if (!empty($a['alias'])) {
                $alias = self::scalarText($a['alias'], "aggregates[$i].alias", $errors);
                if ($alias !== null) {
                    $agg['alias'] = $alias;
                }
            }
            $out['aggregates'][] = $agg;
        }
        self::optionalText($def, 'filter', $out, $errors);
        // An empty list means the same as leaving it out.
        if (isset($def['group_by']) && $def['group_by'] !== []) {
            $out['group_by'] = self::columnList($def['group_by'], 'group_by', $errors);
        }
        self::optionalText($def, 'unit', $out, $errors);

        return $out;
    }

    private static function query(array $def, array &$errors): array
    {
        $out = ['question' => self::text($def, 'question', true, $errors), 'table' => self::ident($def, 'table', $errors)];
        if (isset($def['fields']) && $def['fields'] !== []) {
            $out['fields'] = self::columnList($def['fields'], 'fields', $errors);
        }
        foreach (['filter', 'order', 'related'] as $k) {
            self::optionalText($def, $k, $out, $errors);
        }
        if (isset($def['limit'])) {
            $limit = filter_var($def['limit'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
            if ($limit === false) {
                $errors[] = 'limit must be 1..1000';
            } else {
                $out['limit'] = $limit;
            }
        }

        return $out;
    }

    private static function note(array $def, array &$errors): array
    {
        $out = ['text' => self::text($def, 'text', true, $errors)];
        $severity = strtolower(trim((string) self::scalarText($def['severity'] ?? 'warning', 'severity', $errors)));
        if (!in_array($severity, self::SEVERITIES, true)) {
            $errors[] = 'severity must be one of ' . implode(', ', self::SEVERITIES);
            $severity = 'warning';
        }
        $out['severity'] = $severity;
        if (isset($def['applies_to'])) {
            if (!is_array($def['applies_to'])) {
                $errors[] = 'applies_to must be a list of {table, field?}';
            } else {
                $targets = [];
                foreach (array_values($def['applies_to']) as $i => $t) {
                    if (!is_array($t) || !self::isName($t['table'] ?? null)) {
                        $errors[] = "applies_to[$i] needs a table";
                        continue;
                    }
                    $clean = ['table' => $t['table']];
                    if (isset($t['field'])) {
                        if (self::isName($t['field']) && $t['field'] !== '*') {
                            $clean['field'] = $t['field'];
                        } else {
                            $errors[] = "applies_to[$i].field must be a column name";
                        }
                    }
                    $targets[] = $clean;
                }
                if ($targets !== []) {
                    $out['applies_to'] = $targets;
                }
            }
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private static function params(mixed $params, ?string $filter, array &$errors): array
    {
        if (!is_array($params)) {
            $errors[] = 'params must be a list';
            return [];
        }
        $out = [];
        foreach ($params as $i => $p) {
            if (!is_array($p)) {
                $errors[] = "params[$i] must be {name, type, description?}";
                continue;
            }
            $name = (string) self::scalarText($p['name'] ?? '', "params[$i].name", $errors);
            $type = (string) self::scalarText($p['type'] ?? 'string', "params[$i].type", $errors);
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
                $errors[] = "params[$i].name is not a valid name";
                continue;
            }
            if (in_array(strtolower($name), self::RESERVED_PARAMS, true)) {
                $errors[] = "params[$i].name '$name' is reserved (limit and offset are the query tool's paging arguments)";
                continue;
            }
            if (!in_array($type, self::PARAM_TYPES, true)) {
                $errors[] = "params[$i].type must be one of " . implode(', ', self::PARAM_TYPES);
            }
            if (!($p['required'] ?? true)) {
                $errors[] = "params[$i] ($name) cannot be optional: every param must be supplied, so leave `required` out or set it to true";
            }
            $param = ['name' => $name, 'type' => $type, 'required' => true];
            if (!empty($p['description'])) {
                $desc = self::scalarText($p['description'], "params[$i].description", $errors);
                if ($desc !== null) {
                    $param['description'] = $desc;
                }
            }
            $out[] = $param;
        }
        $declared = array_column($out, 'name');
        $used = self::placeholders($filter);
        foreach (array_diff($used, $declared) as $missing) {
            $errors[] = "filter uses {{$missing}} but no param declares it";
        }
        foreach (array_diff($declared, $used) as $unused) {
            $errors[] = "param $unused is declared but the filter never uses {{$unused}}";
        }

        return $out;
    }

    /**
     * A list of non-empty trimmed strings, or [] when absent.
     *
     * @return string[]
     */
    private static function strings(mixed $value, string $key, array &$errors): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value)) {
            $errors[] = "$key must be a list of strings";
            return [];
        }

        $out = [];
        foreach (array_values($value) as $i => $item) {
            $text = self::scalarText($item, "{$key}[$i]", $errors);
            if ($text !== null && trim($text) !== '') {
                $out[] = trim($text);
            }
        }

        return $out;
    }

    /** @return string[] column names, each checked to be text */
    private static function columnList(mixed $value, string $key, array &$errors): array
    {
        if (!is_array($value)) {
            $errors[] = "$key must be a list of columns";
            return [];
        }
        $out = [];
        foreach (array_values($value) as $i => $item) {
            $text = self::scalarText($item, "{$key}[$i]", $errors);
            if ($text === null) {
                continue;
            }
            if (!self::isName($text)) {
                $errors[] = "{$key}[$i] must be a column name";
                continue;
            }
            $out[] = $text;
        }

        return $out;
    }

    /**
     * A value that must be text: strings pass, numbers become their text, and
     * anything else (list, object, boolean) is an error rather than a cast
     * that would yield "Array" or a PHP warning.
     */
    private static function scalarText(mixed $value, string $key, array &$errors): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if ($value === null) {
            return '';
        }
        $errors[] = "$key must be text";

        return null;
    }

    private static function text(array $def, string $key, bool $required, array &$errors): string
    {
        $raw = self::scalarText($def[$key] ?? '', $key, $errors);
        if ($raw === null) {
            return '';
        }
        $v = trim($raw);
        if ($required && $v === '') {
            $errors[] = "$key is required";
        }

        return $v;
    }

    /** A usable table or column name: text that is not blank and has no control characters. */
    private static function isName(mixed $name): bool
    {
        return is_string($name) && trim($name) !== '' && !preg_match('/[\x00-\x1F\x7F]/', $name);
    }

    private static function ident(array $def, string $key, array &$errors): string
    {
        $v = is_string($def[$key] ?? null) ? $def[$key] : '';
        if (!self::isName($v)) {
            $errors[] = "$key must be a table name";
        }

        return $v;
    }

    private static function optionalText(array $def, string $key, array &$out, array &$errors): void
    {
        if (!isset($def[$key])) {
            return;
        }
        $v = self::scalarText($def[$key], $key, $errors);
        if ($v !== null && trim($v) !== '') {
            $out[$key] = trim($v);
        }
    }
}
