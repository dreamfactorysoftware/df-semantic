<?php

namespace DreamFactory\Core\Semantic\Resources;

use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Enums\ServiceTypeGroups;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Exceptions\ServiceUnavailableException;
use DreamFactory\Core\Facades\ServiceManager;
use DreamFactory\Core\Models\Service;
use DreamFactory\Core\Resources\BaseRestResource;
use DreamFactory\Core\Semantic\Definition;
use DreamFactory\Core\Semantic\Drafter;
use DreamFactory\Core\Semantic\DryRun;
use DreamFactory\Core\Semantic\Enricher\SemanticModelEnricher;
use DreamFactory\Core\Semantic\EntryRequest;
use DreamFactory\Core\Semantic\InvalidDefinition;
use DreamFactory\Core\Semantic\Models\SemanticEntry;
use DreamFactory\Core\Semantic\NotCheckable;
use DreamFactory\Core\Semantic\RateLimitGuard;
use DreamFactory\Core\Semantic\SchemaCheck;
use DreamFactory\Core\Semantic\Seeder;
use DreamFactory\Core\Semantic\Visibility;
use DreamFactory\Core\Utility\Session;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Collection;

/**
 * /api/v2/system/semantic
 *
 *   GET    /[?all=1]                       services with catalog counts by kind and status; all=1 adds the databases without entries
 *   GET    /{service}[?kind=&status=]      entries of one database service
 *   GET    /{service}/{id}                 one entry
 *   GET    /{service}/_preview             the `semantics` block approved entries add to the data model
 *   GET    /{service}/_export              every entry as a portable document (kind, name, description, definition, status)
 *   POST   /{service}                      create entries (draft); {resource:[...]} or one object
 *   POST   /{service}/_import[?approve=1]  upsert entries from an export document, by kind + name
 *   POST   /{service}/_seed[?dry_run=1]    draft terms from table/column descriptions, labels and DB comments
 *   POST   /{service}/_draft                draft entries with an LLM: {ai_service, tables?, max_entries?, max_tokens?, model?, dry_run?, include_samples?}
 *   POST   /{service}/_request             the GET an entry stands for, built and not run: {id} or {kind, definition}, params?, limit?
 *   POST   /{service}/{id}/approve         validate against the live schema, then approve
 *   POST   /{service}/{id}/unapprove       back to draft
 *   POST   /{service}/_validate            re-check approved entries against the live schema; mark those that no longer match stale
 *   PATCH  /{service}/{id}                 update; a changed name, description or definition returns the entry to draft
 *   DELETE /{service}/{id}
 *
 * Entry: {kind: term|metric|query|note, name, description?, definition}. See Definition for shapes.
 *
 * Access: besides access to system/semantic, a caller that is not a sysadmin needs access to
 * the database service itself: reading its catalog (_request included) needs GET on its
 * _schema or _table/*; changing it needs PATCH on its _schema (catalog entries are schema
 * metadata, like the descriptions and labels a PATCH to _schema records). Such a caller sees,
 * counts and changes only entries whose tables its role can read (see Visibility), and
 * _request answers for any other table as if it did not exist. Names are unique per
 * service and kind, compared case-insensitively on every system database.
 */
class SemanticResource extends BaseRestResource
{
    /** Whether this request has already dropped the service's cached schema. */
    private bool $schemaRefreshed = false;

    protected function handleGET()
    {
        [$service, $id] = $this->path();
        if ($service === null) {
            return ['resource' => $this->overview(filter_var($this->request->getParameter('all', false), FILTER_VALIDATE_BOOLEAN))];
        }
        $svc = $this->dbService($service, Verbs::GET);
        if ($id === '_preview') {
            return $this->preview($svc);
        }
        if ($id === '_export') {
            return $this->export($svc);
        }
        if ($id === '_request') {
            return $this->entryRequest($svc); // a POST sent as X-HTTP-Method: GET, for a role that has only GET here
        }
        if ($id !== null) {
            return $this->entry($svc, $id)->toApi($svc->getName());
        }
        $q = SemanticEntry::where('service_id', $svc->getServiceId());
        foreach (['kind', 'status'] as $f) {
            if ($v = $this->request->getParameter($f)) {
                $q->where($f, $v);
            }
        }

        return ['resource' => $this->visible($svc, $q->orderBy('kind')->orderBy('name')->get())->map(fn ($e) => $e->toApi($svc->getName()))->all()];
    }

    protected function handlePOST()
    {
        [$service, $id, $action] = $this->path();
        if ($service === null) {
            throw new BadRequestException('POST to /system/semantic/{service}.');
        }
        if ($id === '_request') {
            return $this->entryRequest($this->dbService($service, Verbs::GET)); // changes nothing
        }
        $svc = $this->dbService($service, Verbs::POST);
        if ($id === '_validate') {
            return $this->validateApproved($svc);
        }
        if ($id === '_import') {
            return $this->import($svc);
        }
        if ($id === '_seed') {
            return $this->seed($svc);
        }
        if ($id === '_draft') {
            return $this->draft($svc);
        }
        if ($id !== null && in_array($action, ['approve', 'unapprove'], true)) {
            return $action === 'approve' ? $this->approve($svc, $this->entry($svc, $id)) : $this->unapprove($svc, $this->entry($svc, $id));
        }
        if ($id !== null) {
            throw new BadRequestException('Supported: POST {service}, {service}/_validate, {service}/_import, {service}/_seed, {service}/_draft, {service}/_request, {service}/{id}/approve|unapprove.');
        }

        // All or nothing: check every record first, then store them in one transaction.
        $checked = [];
        foreach ($this->records() as $i => $r) {
            $checked[$i] = $this->checked($svc, $r, $i);
        }
        $created = $this->exclusively($svc, function () use ($svc, $checked) {
            $created = [];
            foreach ($checked as $i => $c) {
                if ($this->existing($svc, $c['kind'], $c['name']) !== null) {
                    throw new BadRequestException("resource[$i]: a {$c['kind']} named '{$c['name']}' already exists for {$svc->getName()}.");
                }
                $created[] = $this->store($svc, ...$c)->toApi($svc->getName());
            }

            return $created;
        });

        return ['resource' => $created];
    }

    protected function handlePATCH()
    {
        [$service, $id] = $this->path();
        if ($service === null || $id === null) {
            throw new BadRequestException('PATCH /system/semantic/{service}/{id}.');
        }
        $svc = $this->dbService($service, Verbs::PATCH);
        $e = $this->entry($svc, $id);
        $r = $this->records()[0] ?? [];
        if (array_key_exists('definition', $r)) {
            $def = $this->normalized($e->kind, $r['definition']);
            $issues = $def !== $e->definition ? $this->problemsOnWrite($svc, $e->kind, $def) : [];
            if ($issues !== []) {
                throw new BadRequestException("Cannot save '{$e->name}': " . implode('; ', $issues));
            }
        }
        $this->exclusively($svc, function () use ($svc, $e, $r) {
            $this->applyChanges($svc, $e, $r);
            $e->last_modified_by_id = Session::getCurrentUserId();
            $this->save($e);
        });

        return $e->toApi($svc->getName());
    }

    protected function handleDELETE()
    {
        [$service, $id] = $this->path();
        if ($service === null || $id === null) {
            throw new BadRequestException('DELETE /system/semantic/{service}/{id}.');
        }
        $svc = $this->dbService($service, Verbs::DELETE);
        $this->entry($svc, $id)->delete();

        return ['id' => (int) $id];
    }

    protected function getApiDocPaths()
    {
        $name = camelize($this->getServiceName());
        $path = '/' . strtolower($this->name);
        $string = ['type' => 'string'];
        $object = ['type' => 'object'];
        $param = static fn (string $n, string $in, string $description, array $schema = ['type' => 'string']) => [
            'name' => $n, 'in' => $in, 'required' => $in === 'path', 'description' => $description, 'schema' => $schema,
        ];
        $flag = static fn (string $n, string $description) => $param($n, 'query', $description, ['type' => 'boolean', 'default' => false]);
        $body = static fn (array $schema) => ['required' => true, 'content' => ['application/json' => ['schema' => $schema]]];
        $op = static fn (string $id, string $summary, string $returns, ?array $schema = null, array $more = []) => $more + [
            'summary' => $summary,
            'description' => $summary,
            'operationId' => $id,
            'responses' => [
                '200' => ['description' => $returns, 'content' => ['application/json' => ['schema' => $schema ?? ['type' => 'object']]]],
                'default' => ['description' => 'Error', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
            ],
        ];

        $input = [
            'kind' => ['type' => 'string', 'enum' => Definition::KINDS],
            'name' => ['type' => 'string', 'maxLength' => 128, 'description' => 'Unique per service and kind, ignoring letter case.'],
            'description' => $string,
            'definition' => ['type' => 'object', 'description' => 'The shape depends on the kind. Tables, columns and relationships are named as the API names them.'],
        ];
        $entry = ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'service' => $string] + $input + [
            'status' => ['type' => 'string', 'enum' => SemanticEntry::STATUSES],
            'source' => ['type' => 'string', 'enum' => SemanticEntry::SOURCES],
            'stale_reason' => $string,
            'approved_date' => $string,
            'approved_by_id' => ['type' => 'integer'],
            'created_date' => $string,
            'last_modified_date' => $string,
        ]];
        $new = ['type' => 'object', 'required' => ['kind', 'name', 'definition'], 'properties' => $input];
        $list = static fn (array $item) => ['type' => 'object', 'properties' => ['resource' => ['type' => 'array', 'items' => $item]]];
        $document = ['type' => 'object', 'properties' => ['entries' => ['type' => 'array', 'items' => [
            'type' => 'object', 'properties' => $input + ['status' => ['type' => 'string', 'enum' => SemanticEntry::STATUSES]],
        ]]]];
        $service = $param('service', 'path', 'Name of a database service.');
        $id = $param('id', 'path', 'Id of the entry.', ['type' => 'integer']);

        return [
            $path => [
                'get' => $op("get{$name}SemanticCatalogs", 'List the services that have catalog entries, with counts by kind and status.', 'Counts per service', $list([
                    'type' => 'object', 'properties' => [
                        'service' => $string,
                        'label' => $string,
                        'type' => $string,
                        'counts' => ['type' => 'object', 'description' => 'Number of entries by kind, then by status. Empty for a database without entries.'],
                    ],
                ]), ['parameters' => [$flag('all', 'Also list every active database service without entries.')]]),
            ],
            "$path/{service}" => [
                'parameters' => [$service],
                'get' => $op("get{$name}SemanticEntries", 'List the catalog entries of a database service.', 'Entries', $list($entry), ['parameters' => [
                    $param('kind', 'query', 'Only entries of this kind.', ['type' => 'string', 'enum' => Definition::KINDS]),
                    $param('status', 'query', 'Only entries with this status.', ['type' => 'string', 'enum' => SemanticEntry::STATUSES]),
                ]]),
                'post' => $op("create{$name}SemanticEntries", 'Create draft entries: one object, or several under `resource` (all are created, or none).', 'Created entries', $list($entry), ['requestBody' => $body($list($new))]),
            ],
            "$path/{service}/_preview" => [
                'parameters' => [$service],
                'get' => $op("preview{$name}SemanticCatalog", 'Show the semantics block an agent with the caller\'s access receives.', 'The semantics block'),
            ],
            "$path/{service}/_export" => [
                'parameters' => [$service],
                'get' => $op("export{$name}SemanticCatalog", 'Export every entry as a portable document.', 'Export document', $document),
            ],
            "$path/{service}/_import" => [
                'parameters' => [$service],
                'post' => $op("import{$name}SemanticCatalog", 'Create or update entries from an export document, by kind and name.', 'Import report', null, [
                    'parameters' => [$flag('approve', 'Also approve the entries the document marks approved, when they pass the checks.')],
                    'requestBody' => $body($document),
                ]),
            ],
            "$path/{service}/_seed" => [
                'parameters' => [$service],
                'post' => $op("seed{$name}SemanticCatalog", 'Draft terms from the descriptions, labels and comments recorded for tables and columns.', 'Seed report', null, [
                    'parameters' => [$flag('dry_run', 'List the candidates without creating them.')],
                ]),
            ],
            "$path/{service}/_draft" => [
                'parameters' => [$service],
                'post' => $op("draft{$name}SemanticCatalog", 'Draft entries with an AI Connection service.', 'Draft report', null, ['requestBody' => $body([
                    'type' => 'object', 'required' => ['ai_service'], 'properties' => [
                        'ai_service' => $string,
                        'tables' => ['type' => 'array', 'items' => $string],
                        'max_entries' => ['type' => 'integer', 'default' => Drafter::DEFAULT_MAX_ENTRIES],
                        'max_tokens' => ['type' => 'integer', 'description' => 'Completion limit, at most 16000. By default 100 per entry asked for, and at least 4000.'],
                        'model' => $string,
                        'dry_run' => ['type' => 'boolean', 'default' => false],
                        'include_samples' => ['type' => 'boolean', 'default' => false, 'description' => 'Also send sample rows and enumerated values to the provider.'],
                    ],
                ])]),
            ],
            "$path/{service}/_validate" => [
                'parameters' => [$service],
                'post' => $op("validate{$name}SemanticCatalog", 'Check every approved entry against the live schema and mark those that no longer match stale.', 'What was checked, what became stale, and what the caller\'s role could not check'),
            ],
            "$path/{service}/_request" => [
                'parameters' => [$service],
                'post' => $op("request{$name}SemanticEntry", 'Build the GET request a metric, query or term stands for, filled with param values. It is returned, not run: send it yourself.', 'The request', [
                    'type' => 'object', 'properties' => [
                        'method' => ['type' => 'string', 'enum' => [Verbs::GET]],
                        'path' => ['type' => 'string', 'description' => 'URL-encoded, relative to /api/v2.'],
                        'query' => ['type' => 'object', 'description' => 'Query parameters, not URL-encoded.'],
                        'columns' => ['type' => 'array', 'description' => 'Metrics only: what each result column is, in order.', 'items' => [
                            'type' => 'object', 'properties' => [
                                'key' => ['type' => 'string', 'description' => 'What the column is called in each result row. Compare it ignoring letter case: some databases fold it.'],
                                'label' => $string,
                                'aggregate' => ['type' => 'boolean'],
                            ],
                        ]],
                    ],
                ], ['requestBody' => $body([
                    'type' => 'object', 'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'A stored entry, in any status. Or send `kind` and `definition`.'],
                        'kind' => $input['kind'],
                        'definition' => $input['definition'],
                        'params' => ['type' => 'object', 'description' => 'A value for every param of the definition, by name.'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => EntryRequest::MAX_LIMIT, 'default' => EntryRequest::DEFAULT_LIMIT],
                    ],
                ])]),
            ],
            "$path/{service}/{id}" => [
                'parameters' => [$service, $id],
                'get' => $op("get{$name}SemanticEntry", 'Retrieve one entry.', 'Entry', $entry),
                'patch' => $op("update{$name}SemanticEntry", 'Change the name, description or definition of an entry, which returns it to draft.', 'Entry', $entry, [
                    'requestBody' => $body(['type' => 'object', 'properties' => array_diff_key($input, ['kind' => true])]),
                ]),
                'delete' => $op("delete{$name}SemanticEntry", 'Delete an entry.', 'Id of the deleted entry', ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]),
            ],
            "$path/{service}/{id}/approve" => [
                'parameters' => [$service, $id],
                'post' => $op("approve{$name}SemanticEntry", 'Check an entry against the live schema, then approve it.', 'Entry', $entry),
            ],
            "$path/{service}/{id}/unapprove" => [
                'parameters' => [$service, $id],
                'post' => $op("unapprove{$name}SemanticEntry", 'Return an entry to draft.', 'Entry', $entry),
            ],
        ];
    }

    /** Events carry the documented path, e.g. system.semantic.{service}._validate.post, as the event list offers them. */
    protected function getEventName()
    {
        [$service, $action, $sub] = $this->path();
        $name = parent::getEventName();
        if ($service === null) {
            return $name;
        }
        $name .= '.{service}';
        if ($action === null) {
            return $name;
        }
        $name .= '.' . (ctype_digit($action) ? '{id}' : $action);

        return $sub === null ? $name : $name . '.' . $sub;
    }

    // ------------------------------------------------------------------

    /** @return array{0: ?string, 1: ?string, 2: ?string} service, id-or-action, sub-action */
    private function path(): array
    {
        $parts = array_values(array_filter($this->resourceArray ?? [], static fn ($p) => $p !== '' && $p !== null));

        return [$parts[0] ?? null, $parts[1] ?? null, $parts[2] ?? null];
    }

    private function dbService(string $name, string $verb): object
    {
        try {
            $svc = ServiceManager::getService($name);
        } catch (\Throwable $e) {
            throw new NotFoundException("Service '$name' not found.");
        }
        if (!method_exists($svc, 'getTableSchema')) {
            throw new BadRequestException("Service '$name' is not a database service; the semantic catalog describes database services.");
        }
        $this->authorize($svc->getName(), $verb);

        return $svc;
    }

    /**
     * Access to system/semantic is not access to every service's catalog. A
     * non-sysadmin reads a service's catalog only with GET on its _schema or
     * _table/* (the catalog lists entries on every table), and changes it only
     * with PATCH on its _schema, the permission DreamFactory checks before it
     * records table and field descriptions and labels.
     */
    private function authorize(string $service, string $verb): void
    {
        if (!$this->mayAccess($service, $verb)) {
            throw new ForbiddenException($verb === Verbs::GET
                ? "Reading the semantic catalog of '$service' needs GET access to its _schema or _table/* in this role."
                : "Changing the semantic catalog of '$service' needs PATCH access to its _schema in this role.");
        }
    }

    private function mayAccess(string $service, string $verb): bool
    {
        if (Session::isSysAdmin()) {
            return true;
        }
        $requestor = $this->request ? $this->request->getRequestorType() : ServiceRequestorTypes::API;
        if ($verb === Verbs::GET) {
            return Session::checkServicePermission(Verbs::GET, $service, '_schema', $requestor, false)
                || Session::checkServicePermission(Verbs::GET, $service, '_table/*', $requestor, false);
        }

        return (bool) Session::checkServicePermission(Verbs::PATCH, $service, '_schema', $requestor, false);
    }

    /** What of a service's catalog the caller may see. Without $svc nothing is read from the service. */
    private function visibility(string $service, ?object $svc = null): Visibility
    {
        $requestor = $this->request ? $this->request->getRequestorType() : ServiceRequestorTypes::API;
        $mayGet = static fn (string $component) => (bool) Session::checkServicePermission(Verbs::GET, $service, $component, $requestor, false);

        return new Visibility(
            Session::isSysAdmin() || Visibility::coversEveryTable($service, $mayGet, (array) Session::get('role.services')),
            $mayGet,
            $svc === null ? null : SchemaCheck::relations($svc)
        );
    }

    /**
     * The entries among $entries the caller may see.
     *
     * @param Collection<int, SemanticEntry> $entries
     * @return Collection<int, SemanticEntry>
     */
    private function visible(object $svc, Collection $entries): Collection
    {
        $visibility = $this->visibility($svc->getName(), $svc);

        return $entries->filter(static fn (SemanticEntry $e) => $visibility->seesEntry((string) $e->kind, $e->definition ?? []))->values();
    }

    /** One entry. One the caller may not see answers like one that is not there. */
    private function entry(object $svc, string $id): SemanticEntry
    {
        $e = ctype_digit($id) ? SemanticEntry::where('service_id', $svc->getServiceId())->find((int) $id) : null;
        if (!$e || !$this->visibility($svc->getName(), $svc)->seesEntry((string) $e->kind, $e->definition ?? [])) {
            throw new NotFoundException("No semantic entry $id for service {$svc->getName()}.");
        }

        return $e;
    }

    /** @return array<int, array<string, mixed>> */
    private function records(): array
    {
        $payload = $this->request->getPayloadData() ?? [];
        $records = isset($payload['resource']) && is_array($payload['resource']) ? $payload['resource'] : [$payload];

        return array_values(array_filter($records, 'is_array'));
    }

    /**
     * A record to create, validated: the arguments of store().
     *
     * @return array{kind: string, name: string, description: ?string, def: array<string, mixed>, source: string}
     */
    private function checked(object $svc, array $r, int $i): array
    {
        $kind = is_string($r['kind'] ?? null) ? $r['kind'] : '';
        $name = $this->name($r['name'] ?? '', "resource[$i]");
        $description = $this->description($r['description'] ?? null, "resource[$i]");
        $def = $this->normalized($kind, $r['definition'] ?? null, "resource[$i]");
        try {
            $issues = $this->problemsOnWrite($svc, $kind, $def);
        } catch (NotCheckable $ex) {
            throw new NotCheckable("resource[$i] ($name): " . $ex->getMessage());
        }
        if ($issues !== []) {
            throw new BadRequestException("resource[$i] ($name): " . implode('; ', $issues));
        }

        return [
            'kind' => $kind,
            'name' => $name,
            'description' => $description,
            'def' => $def,
            'source' => is_string($r['source'] ?? null) ? $r['source'] : 'manual',
        ];
    }

    /**
     * Run $fn in a transaction that holds the service's row, so two requests
     * cannot both find a name free and then store it in different letter case
     * (the unique index tells case apart on PostgreSQL and SQLite). The lock is
     * a write that changes nothing: SQLite has no row locks, and there a
     * transaction that starts with a read cannot wait for another writer.
     */
    private function exclusively(object $svc, callable $fn): mixed
    {
        $db = SemanticEntry::query()->getConnection();

        return $db->transaction(function () use ($db, $svc, $fn) {
            $db->table('service')->where('id', $svc->getServiceId())->update(['is_active' => $db->raw('is_active')]);

            return $fn();
        });
    }

    /**
     * The entry of this kind whose name matches case-insensitively. Done in PHP
     * so the rule is the same on every system database (MySQL collations ignore
     * case, PostgreSQL and SQLite do not).
     */
    private function existing(object $svc, string $kind, string $name, ?int $exceptId = null): ?SemanticEntry
    {
        $folded = mb_strtolower($name);
        foreach (SemanticEntry::where('service_id', $svc->getServiceId())->where('kind', $kind)->get() as $e) {
            if ($e->id !== $exceptId && mb_strtolower((string) $e->name) === $folded) {
                return $e;
            }
        }

        return null;
    }

    /** Save, turning a database refusal (a duplicate that raced past the check, a value too long) into a 400. */
    private function save(SemanticEntry $e): void
    {
        try {
            $e->save();
        } catch (\Illuminate\Database\QueryException $ex) {
            throw new BadRequestException("Could not save '{$e->name}': the database refused it" . (self::isDuplicate($ex) ? ' (an entry with this kind and name already exists).' : '.'));
        }
    }

    private static function isDuplicate(\Throwable $ex): bool
    {
        $code = (string) ($ex->errorInfo[0] ?? $ex->getCode());

        return $code === '23000' || $code === '23505' || str_contains(strtolower($ex->getMessage()), 'unique');
    }

    private function store(object $svc, string $kind, string $name, ?string $description, array $def, string $source): SemanticEntry
    {
        $user = Session::getCurrentUserId();
        $e = new SemanticEntry([
            'service_id' => $svc->getServiceId(),
            'kind' => $kind,
            'name' => $name,
            'description' => $description,
            'definition' => $def,
            'status' => 'draft',
            'source' => in_array($source, SemanticEntry::SOURCES, true) ? $source : 'manual',
            'created_by_id' => $user,
            'last_modified_by_id' => $user,
        ]);
        $this->save($e);

        return $e;
    }

    /**
     * Apply name/description/definition changes from a record. Any actual
     * change to one of them returns the entry to draft: agents read the name
     * and description as well as the definition, so an admin approves the text
     * they will see. Renaming onto another entry's name (any case) is a 400.
     *
     * @return bool whether anything changed
     */
    private function applyChanges(object $svc, SemanticEntry $e, array $r): bool
    {
        $changed = false;
        if (array_key_exists('description', $r)) {
            $description = $this->description($r['description']);
            if ($description !== $e->description) {
                $e->description = $description;
                $changed = true;
            }
        }
        if (isset($r['name'])) {
            $name = $this->name($r['name']);
            if ($name !== $e->name) {
                if ($this->existing($svc, (string) $e->kind, $name, (int) $e->id) !== null) {
                    throw new BadRequestException("a {$e->kind} named '$name' already exists for {$svc->getName()}.");
                }
                $e->name = $name;
                $changed = true;
            }
        }
        if (array_key_exists('definition', $r)) {
            $def = $this->normalized($e->kind, $r['definition']);
            if ($def !== $e->definition) {
                $e->definition = $def;
                $changed = true;
            }
        }
        if ($changed && $e->status !== 'draft') {
            $e->status = 'draft';
            $e->stale_reason = null;
            $e->approved_date = null;
            $e->approved_by_id = null;
        }

        return $changed;
    }

    private function approve(object $svc, SemanticEntry $e): array
    {
        $this->refreshSchema($svc);
        $issues = self::problems($svc, $e->kind, $e->definition ?? [], SchemaCheck::forService($svc));
        if ($issues !== []) {
            throw new BadRequestException("Cannot approve '{$e->name}': " . implode('; ', $issues));
        }
        $this->markApproved($e);

        return $e->toApi($svc->getName());
    }

    private function markApproved(SemanticEntry $e): void
    {
        $e->status = 'approved';
        $e->description = Drafter::withoutConfidence($e->description); // a remark for the reviewer, not for agents
        $e->stale_reason = null;
        $e->approved_date = now();
        $e->approved_by_id = Session::getCurrentUserId();
        $e->last_modified_by_id = Session::getCurrentUserId();
        $this->save($e);
    }

    private function unapprove(object $svc, SemanticEntry $e): array
    {
        $e->status = 'draft';
        $e->stale_reason = null;
        $e->approved_date = null;
        $e->approved_by_id = null;
        $e->last_modified_by_id = Session::getCurrentUserId();
        $e->save();

        return $e->toApi($svc->getName());
    }

    /**
     * Re-check every approved entry against the live schema and mark the ones that
     * no longer match stale. Nothing is marked until every entry has been tried and
     * the database still answers, so an outage changes no status. Entries the
     * caller's role cannot try out are listed under `unchecked` and left alone; those
     * it may not see are left alone and not mentioned.
     *
     * @return array<string, mixed>
     */
    private function validateApproved(object $svc): array
    {
        $this->refreshSchema($svc);
        $columnsOf = SchemaCheck::forService($svc);
        $report = ['checked' => 0, 'stale' => [], 'unchecked' => []];
        $stale = [];
        foreach ($this->visible($svc, SemanticEntry::where('service_id', $svc->getServiceId())->where('status', 'approved')->get()) as $e) {
            try {
                $issues = self::problems($svc, $e->kind, $e->definition ?? [], $columnsOf);
            } catch (NotCheckable $ex) {
                $report['unchecked'][] = ['id' => $e->id, 'kind' => $e->kind, 'name' => $e->name, 'reason' => $ex->getMessage()];
                continue;
            }
            $report['checked']++;
            if ($issues !== []) {
                $stale[] = [$e, implode('; ', $issues)];
            }
        }
        if ($stale !== []) {
            $this->liveTableNames($svc);
        }
        foreach ($stale as [$e, $reason]) {
            $e->status = 'stale';
            $e->stale_reason = $reason;
            $e->save();
            $report['stale'][] = ['id' => $e->id, 'kind' => $e->kind, 'name' => $e->name, 'reason' => $reason];
        }

        return $report;
    }

    /** Read the table list from the database itself: a 503 when it cannot be reached. */
    private function liveTableNames(object $svc): void
    {
        try {
            $svc->getTableNames(null, true);
        } catch (\Throwable $e) {
            throw new ServiceUnavailableException("The schema of '{$svc->getName()}' could not be read, so nothing was changed: " . $e->getMessage());
        }
    }

    /**
     * DreamFactory caches a service's schema until it is changed through the API.
     * Drop what is cached (once per request, and only when the database answers),
     * so every table read after this, the dry run's included, is the live one.
     */
    private function refreshSchema(object $svc): void
    {
        if ($this->schemaRefreshed) {
            return;
        }
        $this->liveTableNames($svc);
        $svc->flush();
        $this->schemaRefreshed = true;
    }

    /**
     * problems() for an entry being written.
     *
     * @return string[]
     */
    private function problemsOnWrite(object $svc, string $kind, array $def): array
    {
        return $this->onFreshSchema($svc, static fn () => self::problems($svc, $kind, $def, SchemaCheck::forService($svc)));
    }

    /**
     * The problems $check finds. The cached schema is enough unless it finds any:
     * the table or column may have been added since it was cached.
     *
     * @return string[]
     */
    private function onFreshSchema(object $svc, callable $check): array
    {
        $issues = $check();
        if ($issues !== [] && !$this->schemaRefreshed) {
            $this->refreshSchema($svc);
            $issues = $check();
        }

        return $issues;
    }

    /**
     * What an entry gets wrong about the schema, without running it. A table the
     * caller cannot read is a table that does not exist, and so is a way to it.
     *
     * @return string[]
     */
    private function schemaProblems(object $svc, string $kind, array $def): array
    {
        $visibility = $this->visibility($svc->getName(), $svc);
        $issues = SchemaCheck::issues(Definition::references($kind, $def), $visibility->columnsOf(SchemaCheck::forService($svc)));

        return $issues !== [] ? $issues
            : DryRun::schemaIssues($svc, $kind, $def, static fn (string $name) => $visibility->seesRelationship($def['table'], $name));
    }

    /**
     * Everything that stops an entry from working: tables and columns it names
     * that are gone, then (only if those exist) what the service rejects when the
     * entry actually runs.
     *
     * @return string[]
     */
    private static function problems(object $svc, string $kind, array $def, callable $columnsOf): array
    {
        try {
            $def = Definition::normalize($kind, $def); // rules may be stricter than when it was stored
        } catch (InvalidDefinition $e) {
            return [$e->getMessage()];
        }
        $issues = SchemaCheck::issues(Definition::references($kind, $def), $columnsOf);

        return $issues !== [] ? $issues : DryRun::issues($svc->getName(), $kind, $def);
    }

    /**
     * The `semantics` block exactly as an agent with the caller's access
     * receives it: df-core's ?model=semantics path (every enricher, in
     * priority order, over the tables this session can read, by API name).
     *
     * @return array<string, mixed>
     */
    private function preview(object $svc): array
    {
        if (method_exists($svc, 'getDataModelSemantics')) {
            return ['semantics' => $svc->getDataModelSemantics()['semantics'] ?? null];
        }
        // Older df-core: same scoping by hand (readable tables, API column names), this enricher only.
        $tables = [];
        foreach ($svc->getTableNames() as $t) {
            $name = is_object($t) ? (string) $t->getName(true) : (string) $t;
            if (!(\DreamFactory\Core\Enums\VerbsMask::GET_MASK & (int) $svc->getPermissions('_table/' . $name))) {
                continue;
            }
            $schema = SchemaCheck::tableSchema($svc, $name);
            if ($schema) {
                $tables[$name] = ['columns' => array_map(static fn ($c) => ['name' => (string) $c->getName(true)], array_values($schema->getColumns(true)))];
            }
        }
        $model = (new SemanticModelEnricher())->enrich(['service' => $svc->getName(), 'tables' => $tables], $svc);

        return ['semantics' => $model['semantics'] ?? null];
    }

    /**
     * The request an entry stands for (see EntryRequest), for the caller to send as
     * itself. It reads the schema, never the tables.
     *
     * @return array<string, mixed>
     */
    private function entryRequest(object $svc): array
    {
        $payload = $this->request->getPayloadData() ?? [];
        if (isset($payload['id']) === isset($payload['definition'])) {
            throw new BadRequestException('Send the id of an entry, or a kind and a definition.');
        }
        $kind = $payload['kind'] ?? '';
        $def = $payload['definition'] ?? null;
        if (isset($payload['id'])) {
            $e = $this->entry($svc, is_string($payload['id']) ? $payload['id'] : (string) json_encode($payload['id']));
            [$kind, $def] = [(string) $e->kind, $e->definition];
        }
        $def = $this->normalized(is_string($kind) ? $kind : '', $def);
        $values = $payload['params'] ?? [];
        if (!is_array($values)) {
            throw new BadRequestException('params must be an object of names and values.');
        }
        $limit = filter_var($payload['limit'] ?? EntryRequest::DEFAULT_LIMIT, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => EntryRequest::MAX_LIMIT]]);
        if ($limit === false) {
            throw new BadRequestException('limit must be 1..' . EntryRequest::MAX_LIMIT . '.');
        }
        try {
            $request = EntryRequest::build($svc->getName(), $kind, $def, $values, $limit, DryRun::computesAggregates($svc), DryRun::lowersAggregateKeys($svc));
        } catch (InvalidDefinition $e) {
            throw new BadRequestException($e->getMessage());
        }
        $issues = $this->onFreshSchema($svc, fn () => $this->schemaProblems($svc, $kind, $def));
        if ($issues !== []) {
            throw new BadRequestException(implode('; ', $issues));
        }

        return $request;
    }

    /**
     * A portable copy of the catalog: no ids, dates or users, so it can be
     * committed to git or imported into another environment.
     *
     * @return array<string, mixed>
     */
    private function export(object $svc): array
    {
        $entries = $this->visible($svc, SemanticEntry::where('service_id', $svc->getServiceId())->orderBy('kind')->orderBy('name')->get())
            ->map(static fn (SemanticEntry $e) => array_filter([
                'kind' => $e->kind,
                'name' => $e->name,
                'description' => $e->description,
                'definition' => $e->definition ?? [],
                'status' => $e->status,
            ], static fn ($v) => $v !== null))->all();

        return [
            'service' => $svc->getName(),
            'exported_at' => now()->toIso8601String(),
            'entries' => $entries,
        ];
    }

    /**
     * Upsert entries from an export document (or {entries:[...]}) by kind + name.
     * New entries are created as draft with source `imported`; existing ones get
     * the document's description and definition (a changed definition returns
     * to draft). With ?approve=true, entries the document marks approved are
     * validated against the live schema and approved; the ones that fail stay
     * draft and are listed. An existing entry the caller may not see is not
     * changed but listed under `failed`. One bad entry never fails the batch: each entry is
     * written in its own savepoint, and a database error is reported under
     * `failed` for that entry instead of failing the request. Approval follows
     * once everything is stored.
     *
     * @return array<string, mixed>
     */
    private function import(object $svc): array
    {
        $payload = $this->request->getPayloadData() ?? [];
        $entries = $payload['entries'] ?? ($payload['resource'] ?? null);
        if (!is_array($entries)) {
            throw new BadRequestException('Import body must be an export document ({entries:[...]}).');
        }
        $approve = filter_var($this->request->getParameter('approve', false), FILTER_VALIDATE_BOOLEAN);
        if ($approve) {
            $this->refreshSchema($svc);
        }
        $report = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'approved' => 0, 'failed' => []];
        $fail = static function (int $i, string $kind, string $name, string $reason) use (&$report): void {
            $report['failed'][] = ['index' => $i, 'kind' => $kind, 'name' => $name, 'reason' => $reason];
        };
        $toApprove = [];
        $this->exclusively($svc, function () use ($svc, $entries, $fail, &$report, &$toApprove) {
            $stored = $hidden = [];
            $visibility = $this->visibility($svc->getName(), $svc);
            foreach (SemanticEntry::where('service_id', $svc->getServiceId())->get() as $e) {
                $key = self::key((string) $e->kind, (string) $e->name);
                $stored[$key] = $e;
                $hidden[$key] = !$visibility->seesEntry((string) $e->kind, $e->definition ?? []);
            }
            foreach (array_values($entries) as $i => $r) {
                $r = is_array($r) ? $r : [];
                $kind = is_string($r['kind'] ?? null) ? $r['kind'] : '';
                $name = is_string($r['name'] ?? null) ? trim($r['name']) : '';
                try {
                    if ($name === '' || mb_strlen($name) > 128) {
                        throw new BadRequestException('name is required (max 128 characters)');
                    }
                    $description = $this->description($r['description'] ?? null);
                    $def = Definition::normalize($kind, $r['definition'] ?? null);
                    $key = self::key($kind, $name);
                    $e = $stored[$key] ?? null;
                    if ($hidden[$key] ?? false) {
                        throw new BadRequestException('an entry with this kind and name already exists');
                    }
                    if ($e === null) {
                        $e = $this->storeAlone($svc, $kind, $name, $description, $def, 'imported');
                        $report['created']++;
                    } elseif ($this->applyChanges($svc, $e, ['description' => $description, 'definition' => $def])) {
                        $e->last_modified_by_id = Session::getCurrentUserId();
                        $e->getConnection()->transaction(fn () => $this->save($e));
                        $report['updated']++;
                    } else {
                        $report['unchanged']++;
                    }
                    $stored[$key] = $e;
                    if (($r['status'] ?? 'draft') === 'approved') {
                        $toApprove[$i] = $e;
                    }
                } catch (\Throwable $ex) {
                    $fail($i, $kind, $name, self::storeFailure($ex));
                }
            }
        });
        $columnsOf = SchemaCheck::forService($svc);
        $outage = null;
        foreach ($approve ? $toApprove : [] as $i => $e) {
            if ($e->status === 'approved') {
                continue;
            }
            try {
                if ($outage !== null) {
                    throw $outage; // the entries are stored; do not wait for the database once per entry
                }
                $issues = self::problems($svc, (string) $e->kind, $e->definition ?? [], $columnsOf);
                if ($issues !== []) {
                    throw new BadRequestException(implode('; ', $issues));
                }
                $this->markApproved($e);
                $report['approved']++;
            } catch (\Throwable $ex) {
                $outage = $ex instanceof ServiceUnavailableException ? $ex : null;
                $fail($i, (string) $e->kind, (string) $e->name, 'not approved: ' . $ex->getMessage());
            }
        }
        usort($report['failed'], static fn ($a, $b) => $a['index'] <=> $b['index']);

        return $report;
    }

    /** Identity of an entry within its service; see existing(). */
    private static function key(string $kind, string $name): string
    {
        return $kind . "\0" . mb_strtolower($name);
    }

    /** store() in a savepoint of its own, so a refused entry does not undo or block the ones around it. */
    private function storeAlone(object $svc, string $kind, string $name, ?string $description, array $def, string $source): SemanticEntry
    {
        return SemanticEntry::query()->getConnection()->transaction(fn () => $this->store($svc, $kind, $name, $description, $def, $source));
    }

    /** Why one entry of a batch failed, for the batch's report. */
    private static function storeFailure(\Throwable $ex): string
    {
        return $ex instanceof InvalidDefinition || $ex instanceof BadRequestException
            ? $ex->getMessage()
            : 'could not be stored: ' . ($ex instanceof \Illuminate\Database\QueryException ? 'the database refused it' : $ex->getMessage());
    }

    /**
     * Draft terms from what the database already records about itself (see
     * Seeder). Tables and columns a term already describes are skipped, so the
     * call is safe to repeat. A candidate that cannot be stored is listed under
     * `failed` and does not stop the others. ?dry_run=true lists the candidates
     * without creating anything.
     *
     * @return array<string, mixed>
     */
    private function seed(object $svc): array
    {
        $dryRun = filter_var($this->request->getParameter('dry_run', false), FILTER_VALIDATE_BOOLEAN);
        $this->refreshSchema($svc); // comments and columns added since the schema was cached
        $tables = Seeder::collect($svc);

        return $this->exclusively($svc, function () use ($svc, $dryRun, $tables) {
            $terms = SemanticEntry::where('service_id', $svc->getServiceId())->where('kind', 'term')->get(['name', 'definition'])
                ->map(static fn ($e) => ['name' => $e->name, 'definition' => $e->definition])->all();
            $candidates = Seeder::candidates($tables, $terms, $skipped);
            $report = ['candidates' => count($candidates) + $skipped, 'created' => 0, 'skipped' => $skipped, 'failed' => [], 'entries' => []];
            foreach ($candidates as $c) {
                try {
                    $name = $this->name($c['name']);
                    $def = Definition::normalize($c['kind'], $c['definition']);
                    if ($dryRun) {
                        $report['entries'][] = ['definition' => $def] + $c;
                        continue;
                    }
                    $report['entries'][] = $this->storeAlone($svc, $c['kind'], $name, $c['description'], $def, Seeder::SOURCE)->toApi($svc->getName());
                    $report['created']++;
                } catch (\Throwable $ex) {
                    $report['failed'][] = ['kind' => $c['kind'], 'name' => $c['name'], 'reason' => self::storeFailure($ex)]
                        + $c['definition']['maps_to'];
                }
            }
            if ($dryRun) {
                $report['dry_run'] = true;
            }

            return $report;
        });
    }

    /**
     * Draft entries with an LLM through a df-ai AI Connection service (see
     * Drafter). The condensed data model of the service (what MCP
     * get_data_model serves: tables, columns, counts, samples, enumerations)
     * is the only input; the reply is screened against the live schema and
     * everything accepted is stored as a draft with source `drafted`.
     *
     * @return array<string, mixed>
     */
    private function draft(object $svc): array
    {
        $payload = $this->request->getPayloadData() ?? [];
        $param = fn (string $k, mixed $default = null) => array_key_exists($k, $payload) ? $payload[$k] : $this->request->getParameter($k, $default);
        foreach (['ai_service', 'model'] as $k) {
            if (!is_string($param($k) ?? '')) {
                throw new BadRequestException("$k must be text.");
            }
        }
        $aiName = trim((string) $param('ai_service', ''));
        if ($aiName === '') {
            throw new BadRequestException('ai_service is required: the name of an AI Connection service to draft with.');
        }
        try {
            $ai = ServiceManager::getService($aiName);
        } catch (\Throwable $e) {
            throw new NotFoundException("AI service '$aiName' not found.");
        }
        if (!method_exists($ai, 'getProvider')) {
            throw new BadRequestException("Service '$aiName' is not an AI Connection.");
        }
        $focus = $param('tables', []);
        if (is_string($focus)) {
            $focus = array_values(array_filter(array_map('trim', explode(',', $focus)), 'strlen'));
        }
        $focus ??= [];
        if (!is_array($focus) || array_filter($focus, static fn ($t) => !is_string($t)) !== []) {
            throw new BadRequestException('tables must be a list of table names.');
        }
        $focus = array_values(array_unique($focus));
        $maxEntries = max(1, min(200, (int) $param('max_entries', Drafter::DEFAULT_MAX_ENTRIES)));
        $dryRun = filter_var($param('dry_run', false), FILTER_VALIDATE_BOOLEAN);
        // Row values (sample rows, enumerations) leave for the LLM only on request.
        $includeSamples = filter_var($param('include_samples', false), FILTER_VALIDATE_BOOLEAN);
        // df-masking masks API responses; this model is built in-process, so its rows would not be masked.
        $masking = 'DreamFactory\\Core\\Masking\\Support\\Settings';
        if ($includeSamples && class_exists($masking) && $masking::mode() === 'on') {
            throw new BadRequestException('include_samples is not available while Data Masking is on. Draft without sample rows.');
        }
        // The provider is called directly (not through POST {ai}/chat), so check the
        // access that endpoint would need.
        if (!Session::isSysAdmin()) {
            Session::checkServicePermission(Verbs::POST, $aiName, 'chat', $this->request ? $this->request->getRequestorType() : ServiceRequestorTypes::API);
        }

        // The model must be known up front: a connection with no default model
        // would reach the provider with an empty name and fail obscurely.
        $model = trim((string) ($param('model') ?? ''));
        if ($model === '') {
            $model = trim((string) ($ai->getConfig('default_model') ?? ''));
        }
        if ($model === '') {
            throw new BadRequestException("AI service '$aiName' has no default model. Set one on the connection, or pass `model`.");
        }

        // Building the model scans every table (counts, samples, enumerations),
        // so a large catalog must be narrowed to the tables worth describing.
        $tableCount = $this->tableCount($svc);
        if ($focus === [] && $tableCount > self::DRAFT_MAX_TABLES) {
            throw new BadRequestException("Service '{$svc->getName()}' exposes $tableCount tables. Pick the tables to draft from (`tables`), at most " . self::DRAFT_MAX_TABLES . ' at a time.');
        }
        if (count($focus) > self::DRAFT_MAX_TABLES) {
            throw new BadRequestException('Pick at most ' . self::DRAFT_MAX_TABLES . ' tables per draft.');
        }
        // Scanning plus a long completion can outlast PHP-FPM's default limit.
        @set_time_limit(170);

        $existing = SemanticEntry::where('service_id', $svc->getServiceId())->get(['kind', 'name'])
            ->map(static fn ($e) => ['kind' => $e->kind, 'name' => $e->name])->all();
        $dataModel = $this->dataModel($svc, $focus ?: null);
        $unknown = array_values(array_diff($focus, array_map('strval', array_keys($dataModel['tables']))));
        if ($unknown !== []) {
            $columnsOf = SchemaCheck::forService($svc);
            throw new BadRequestException(implode('; ', array_map(static function (string $t) use ($columnsOf) {
                $found = $columnsOf($t);

                return is_array($found) ? "table $t cannot be read" : SchemaCheck::missing("table $t", $found);
            }, $unknown)));
        }
        try {
            $messages = Drafter::prompt($dataModel, $existing, $focus, $maxEntries, $includeSamples);
        } catch (InvalidDefinition $e) {
            throw new BadRequestException('Could not prepare the draft: ' . $e->getMessage());
        }
        // No temperature: several current models reject the parameter, and the
        // provider already leaves it out where it knows that; the default is fine.
        $maxTokens = max(256, min(self::DRAFT_MAX_TOKENS, (int) ($param('max_tokens') ?? max(4000, 100 * $maxEntries))));
        $options = ['max_tokens' => $maxTokens, 'model' => $model];
        $timeoutAdvice = Drafter::timeoutAdvice(count($focus) ?: $tableCount, $maxEntries);
        $reply = $this->complete($ai, $aiName, $messages, $options, $timeoutAdvice);
        // OpenAI-style providers report `length`, Anthropic `max_tokens`; some always say `stop`.
        $cutOff = in_array(strtolower((string) ($reply['finish_reason'] ?? '')), ['length', 'max_tokens'], true);
        $advice = "Raise max_tokens (now $maxTokens, at most " . self::DRAFT_MAX_TOKENS . '), lower max_entries or pick fewer tables.';
        try {
            $entries = Drafter::parse((string) ($reply['content'] ?? ''), $partial);
        } catch (InvalidDefinition $e) {
            throw new BadRequestException('Could not read the model reply: ' . $e->getMessage()
                . ($cutOff ? ". The model stopped at its token limit. $advice"
                    : ($partial ? ". It may have been cut off. $advice" : '')));
        }
        $screened = Drafter::screen($entries, SchemaCheck::forService($svc), $existing);
        foreach (array_splice($screened['accepted'], $maxEntries) as $c) {
            $screened['rejected'][] = ['index' => $c['index'], 'kind' => $c['kind'], 'name' => $c['name'], 'reason' => "over max_entries ($maxEntries)"];
        }
        $report = [
            'ai_service' => $aiName,
            'model' => $reply['model'] ?? null,
            'input_tokens' => $reply['input_tokens'] ?? null,
            'output_tokens' => $reply['output_tokens'] ?? null,
            'proposed' => count($entries),
            'created' => 0,
            'rejected' => $screened['rejected'],
            'failed' => [],
            'entries' => [],
        ];
        if ($partial) {
            $report['truncated'] = true;
            $report['note'] = 'The reply ' . ($cutOff ? 'reached its token limit and was cut off' : 'was cut off or could not be read in full')
                . "; only its complete entries were used. $advice";
        }
        if (!$dryRun) {
            $this->withinTime("The draft took too long, so nothing was stored. $timeoutAdvice", self::RESPONSE_SECONDS);
        }
        $store = function () use ($svc, $screened, $dryRun, &$report): void {
            foreach ($screened['accepted'] as $c) {
                $description = Drafter::withConfidence($c['description'], $c['confidence']);
                if ($dryRun) {
                    $report['entries'][] = ['kind' => $c['kind'], 'name' => $c['name'], 'description' => $description, 'definition' => $c['definition']];
                    continue;
                }
                try {
                    if ($this->existing($svc, $c['kind'], $c['name']) !== null) {
                        throw new BadRequestException('an entry with this kind and name already exists');
                    }
                    $report['entries'][] = $this->storeAlone($svc, $c['kind'], $c['name'], $description, $c['definition'], Drafter::SOURCE)->toApi($svc->getName());
                    $report['created']++;
                } catch (\Throwable $ex) {
                    $report['failed'][] = ['index' => $c['index'], 'kind' => $c['kind'], 'name' => $c['name'], 'reason' => self::storeFailure($ex)];
                }
            }
        };
        $dryRun ? $store() : $this->exclusively($svc, $store);
        if ($dryRun) {
            $report['dry_run'] = true;
        }

        return $report;
    }

    private const DRAFT_MAX_TABLES = 60;

    /** Seconds after the start of a request by which the model must have answered. */
    private const MODEL_SECONDS = 160;

    /** Seconds after which the web server (180 s in the stock nginx site) is about to give up on a request. */
    private const RESPONSE_SECONDS = 172;

    /** Least time worth giving a model; with less left it is not called. */
    private const MODEL_MIN_SECONDS = 30;

    /** Upper bound on the completion a draft may ask for. */
    private const DRAFT_MAX_TOKENS = 16000;

    /** Resource name drafting calls are logged under in df-ai's usage log. */
    private const USAGE_RESOURCE = 'semantic_draft';

    /**
     * One drafting completion through df-ai's own guards, as POST {ai}/chat
     * applies them: the connection's rate limit and hard-stop budgets first
     * (both refuse with HTTP 429; see RateLimitGuard), then the call, logged to the
     * usage log (cost, tokens, latency) and the opt-in prompt log, with audit
     * and budget alerts afterwards. Each guard is skipped only when df-ai does
     * not ship it.
     *
     * @return array<string, mixed>
     */
    private function complete(object $ai, string $aiName, array $messages, array $options, string $timeoutAdvice): array
    {
        $provider = $this->provider($ai, $timeoutAdvice);
        $sid = (int) $ai->getServiceId();
        $providerName = method_exists($provider, 'getProviderName') ? (string) $provider->getProviderName() : '';
        $ns = 'DreamFactory\\Core\\AI\\';
        RateLimitGuard::apply($ns . 'Services\\RateLimiter', $sid, $providerName);
        if (class_exists($ns . 'Services\\BudgetEnforcer')) {
            ($ns . 'Services\\BudgetEnforcer')::enforce($sid);
        }
        $usage = class_exists($ns . 'Utility\\UsageLogger') ? $ns . 'Utility\\UsageLogger' : null;
        $start = hrtime(true);
        try {
            $reply = $provider->chat($messages, $options);
        } catch (\Throwable $e) {
            $ms = (int) ((hrtime(true) - $start) / 1_000_000);
            if ($usage) {
                self::quietly(fn () => $usage::logError($sid, self::USAGE_RESOURCE, $providerName, (string) ($options['model'] ?? ''), $ms, $e->getMessage()));
            }
            if (str_contains($e->getMessage(), 'cURL error 28')) {
                throw new BadRequestException(($ai->getLabel() ?: $aiName) . ' did not answer in ' . max(1, (int) round($ms / 1000)) . " seconds, so nothing was drafted. $timeoutAdvice");
            }
            throw new BadRequestException("AI service '$aiName' failed: " . $e->getMessage());
        }
        $ms = (int) ((hrtime(true) - $start) / 1_000_000);
        $reply['latency_ms'] = $ms;
        if ($usage) {
            self::quietly(fn () => $usage::logSuccess($sid, self::USAGE_RESOURCE, $reply, $ms));
        }
        if (class_exists($ns . 'Utility\\PromptLogger') && $usage) {
            self::quietly(fn () => ($ns . 'Utility\\PromptLogger')::record(
                $sid, self::USAGE_RESOURCE, (string) ($reply['provider'] ?? $providerName), (string) ($reply['model'] ?? ''),
                (string) json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (string) ($reply['content'] ?? ''),
                $usage::requestId(), 'success'
            ));
        }
        if (class_exists($ns . 'Utility\\AuditDispatcher') && $usage) {
            self::quietly(fn () => ($ns . 'Utility\\AuditDispatcher')::dispatch($sid, $usage::requestId()));
        }
        if (class_exists($ns . 'Services\\BudgetAlerter')) {
            self::quietly(fn () => ($ns . 'Services\\BudgetAlerter')::afterRequest($sid));
        }

        return $reply;
    }

    /** Bookkeeping after a completion must not lose the completion. */
    private static function quietly(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            \Log::warning('semantic draft: AI bookkeeping failed', ['error' => $e->getMessage()]);
        }
    }

    /** Seconds left until $seconds after the start of this request; a 400 with $message when none are. */
    private function withinTime(string $message, int $seconds): int
    {
        $left = $seconds - (int) ceil(microtime(true) - (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)));
        if ($left <= 0) {
            throw new BadRequestException($message);
        }

        return $left;
    }

    /**
     * The AI connection's provider for one drafting completion: a single attempt
     * (repeating a slow completion bills it again) that may take what is left of
     * the time the web server gives this request. The connection's own timeout
     * is tuned for chat turns.
     */
    private function provider(object $ai, string $timeoutAdvice): object
    {
        $left = self::MODEL_MIN_SECONDS + $this->withinTime('Reading the tables took too long, so nothing was drafted.' . (str_contains($timeoutAdvice, 'tables') ? ' Try fewer tables.' : ''), self::MODEL_SECONDS - self::MODEL_MIN_SECONDS);
        $config = is_array($ai->getConfig()) ? $ai->getConfig() : [];
        $factory = 'DreamFactory\\Core\\AI\\Providers\\AiProviderFactory';
        $provider = $config !== [] && class_exists($factory) ? $factory::make(['timeout' => $left] + $config) : $ai->getProvider();
        if (property_exists($provider, 'maxRetries')) {
            (new \ReflectionProperty($provider, 'maxRetries'))->setValue($provider, 1);
        }

        return $provider;
    }

    private function tableCount(object $svc): int
    {
        try {
            $names = $svc->getTableNames();

            return is_countable($names) ? count($names) : count(iterator_to_array($names));
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * The service's condensed data model, as MCP get_data_model receives it,
     * limited to $tables when given.
     *
     * @param string[]|null $tables
     * @return array<string, mixed>
     */
    private function dataModel(object $svc, ?array $tables = null): array
    {
        if (!method_exists($svc, 'getDataModel')) {
            throw new BadRequestException("Service '{$svc->getName()}' cannot provide a data model (df-core with BaseRestService::getDataModel is required).");
        }
        try {
            $model = $svc->getDataModel(false, false, $tables);
        } catch (\Throwable $e) {
            throw new BadRequestException("Could not build the data model of {$svc->getName()}: " . $e->getMessage());
        }
        if (!is_array($model) || !isset($model['tables'])) {
            throw new BadRequestException("Could not build the data model of {$svc->getName()}.");
        }

        return $model;
    }

    /**
     * Services whose catalog the caller may read: those with entries and, with $all,
     * every active database. Reads the service list, never a service's database: for a role that
     * cannot read every table, queries with `related` are left out of the counts, because only
     * the database knows which tables they reach.
     *
     * @return array<int, array<string, mixed>>
     */
    private function overview(bool $all): array
    {
        $counts = [];
        foreach (SemanticEntry::selectRaw('service_id, kind, status, COUNT(*) as n')->groupBy('service_id', 'kind', 'status')->get() as $r) {
            $counts[$r->service_id][$r->kind][$r->status] = (int) $r->n;
        }
        $services = Service::orderBy('name');
        if (!$all) {
            $services->whereIn('id', array_keys($counts));
        }
        $services = $services->get(['id', 'name', 'label', 'type', 'is_active'])->filter(fn ($s) => $this->mayAccess($s->name, Verbs::GET));
        // Where the caller does not read every table, count entry by entry: one query for all such services.
        $partly = $services->filter(static fn ($s) => isset($counts[$s->id]))->mapWithKeys(fn ($s) => [$s->id => $this->visibility($s->name)])
            ->reject(static fn (Visibility $v) => $v->seesEverything());
        if ($partly->isNotEmpty()) {
            $counts = array_diff_key($counts, $partly->all());
            foreach (SemanticEntry::whereIn('service_id', $partly->keys()->all())->get(['service_id', 'kind', 'status', 'definition']) as $e) {
                if ($partly[$e->service_id]->seesEntry((string) $e->kind, $e->definition ?? [])) {
                    $counts[$e->service_id][$e->kind][$e->status] = ($counts[$e->service_id][$e->kind][$e->status] ?? 0) + 1;
                }
            }
        }
        $out = [];
        foreach ($services as $s) {
            $has = $counts[$s->id] ?? [];
            if ($has === [] && !($all && $s->is_active && self::isDatabase((string) $s->type))) {
                continue;
            }
            $out[] = ['service' => $s->name, 'label' => $s->label, 'type' => $s->type, 'counts' => $has ?: self::emptyObject()];
        }

        return $out;
    }

    /** {} in JSON where an empty array gives []; unlike \stdClass, DreamFactory can also write it as XML. */
    private static function emptyObject(): Arrayable
    {
        return new class implements Arrayable {
            public function toArray(): array
            {
                return [];
            }
        };
    }

    /**
     * Whether services of a type have tables to describe, judged from the type alone,
     * so listing services builds none. Every type of the Database group does; of the
     * others only the SQL ones (Hive, under Big Data), known by their configuration.
     * A type that cannot be judged, such as one whose package is gone, has none.
     */
    private static function isDatabase(string $type): bool
    {
        try {
            $info = ServiceManager::getServiceType($type);

            return $info !== null && ($info->getGroup() === ServiceTypeGroups::DATABASE
                || is_a((string) $info->getConfigHandler(), 'DreamFactory\\Core\\SqlDb\\Models\\BaseSqlDbConfig', true));
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function normalized(string $kind, mixed $def, string $where = 'definition'): array
    {
        try {
            return Definition::normalize($kind, $def);
        } catch (InvalidDefinition $e) {
            throw new BadRequestException("$where: " . $e->getMessage());
        }
    }

    private function name(mixed $name, string $where = 'name'): string
    {
        if (!is_string($name) && !is_int($name)) {
            throw new BadRequestException("$where: name is required (max 128 characters).");
        }
        $name = trim((string) $name);
        if ($name === '' || mb_strlen($name) > 128) {
            throw new BadRequestException("$where: name is required (max 128 characters).");
        }

        return $name;
    }

    /** A description is text or null; anything else is a 400, never cast. */
    private function description(mixed $description, string $where = 'description'): ?string
    {
        if ($description === null || is_string($description)) {
            return $description;
        }
        if (is_int($description) || is_float($description)) {
            return (string) $description;
        }
        throw new BadRequestException("$where: description must be text.");
    }
}
