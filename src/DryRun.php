<?php

namespace DreamFactory\Core\Semantic;

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Facades\ServiceManager;

/**
 * Proves an entry's free-text parts (filter, order, related) against the
 * service itself: column names inside them are not parsed by Definition, so
 * the service is asked to run the request with limit 1 and whatever it rejects
 * becomes an issue. {param} placeholders are filled with harmless samples of
 * their declared type first.
 */
final class DryRun
{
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
     * The read requests that exercise an entry's free-text parts.
     *
     * @return array<int, array{table: string, query: array<string, mixed>}>
     */
    public static function requests(string $kind, array $def): array
    {
        $params = $def['params'] ?? [];
        switch ($kind) {
            case 'query':
                $q = array_filter([
                    'filter' => self::fill($def['filter'] ?? null, $params),
                    'order' => $def['order'] ?? null,
                    'related' => $def['related'] ?? null,
                ], static fn ($v) => $v !== null && $v !== '');
                return $q === [] ? [] : [['table' => $def['table'], 'query' => $q + ['limit' => 1]]];
            case 'metric':
                return empty($def['filter']) ? [] : [['table' => $def['table'], 'query' => ['filter' => self::fill($def['filter'], $params), 'limit' => 1]]];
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

    /** @return string[] what the service rejected, empty when every request ran */
    public static function issues(string $service, string $kind, array $def): array
    {
        $issues = [];
        if ($kind === 'query' && !empty($def['related'])) {
            try {
                $schema = ServiceManager::getService($service)->getTableSchema($def['table']);
                $known = $schema ? array_map(static fn ($r) => (string) $r->name, array_values($schema->getRelations(true))) : [];
            } catch (\Throwable $e) {
                $known = [];
            }
            foreach (self::unknownRelated($def['related'], $known) as $name) {
                $issues[] = "related $name is not a relationship of {$def['table']}" . ($known ? ' (known: ' . implode(', ', $known) . ')' : '');
            }
            if ($issues !== []) {
                return $issues;
            }
        }
        foreach (self::requests($kind, $def) as $r) {
            try {
                // An inner request with no content of its own reads the OUTER HTTP request body,
                // so during a batch create ({resource:[...]}) this read became "retrieve these
                // records". An empty resource list is content that unwraps to no records.
                $response = ServiceManager::handleRequest($service, Verbs::GET, '_table/' . $r['table'], $r['query'], [], ['resource' => []], null, false);
                $status = method_exists($response, 'getStatusCode') ? (int) $response->getStatusCode() : 200;
                if ($status >= 400) {
                    $content = method_exists($response, 'getContent') ? $response->getContent() : null;
                    $message = is_array($content) ? ($content['error']['message'] ?? json_encode($content)) : (string) $content;
                    $issues[] = "$service rejected " . self::describe($r['query']) . ": " . ($message !== '' ? $message : "HTTP $status");
                }
            } catch (\Throwable $e) {
                $issues[] = "$service rejected " . self::describe($r['query']) . ': ' . $e->getMessage();
            }
        }

        return $issues;
    }

    private static function describe(array $query): string
    {
        unset($query['limit']);

        return implode(', ', array_map(static fn ($k, $v) => "$k \"$v\"", array_keys($query), $query));
    }
}
