<?php

namespace DreamFactory\Core\Semantic\Resources;

use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Facades\ServiceManager;
use DreamFactory\Core\Models\Service;
use DreamFactory\Core\Resources\BaseRestResource;
use DreamFactory\Core\Semantic\Definition;
use DreamFactory\Core\Semantic\Drafter;
use DreamFactory\Core\Semantic\DryRun;
use DreamFactory\Core\Semantic\Enricher\SemanticModelEnricher;
use DreamFactory\Core\Semantic\InvalidDefinition;
use DreamFactory\Core\Semantic\Models\SemanticEntry;
use DreamFactory\Core\Semantic\SchemaCheck;
use DreamFactory\Core\Semantic\Seeder;
use DreamFactory\Core\Utility\Session;

/**
 * /api/v2/system/semantic
 *
 *   GET    /                               services with catalog counts by kind and status
 *   GET    /{service}[?kind=&status=]      entries of one database service
 *   GET    /{service}/{id}                 one entry
 *   GET    /{service}/_preview             the `semantics` block approved entries add to the data model
 *   GET    /{service}/_export              every entry as a portable document (kind, name, description, definition, status)
 *   POST   /{service}                      create entries (draft); {resource:[...]} or one object
 *   POST   /{service}/_import[?approve=1]  upsert entries from an export document, by kind + name
 *   POST   /{service}/_seed[?dry_run=1]    draft terms from table/column descriptions, labels and DB comments
 *   POST   /{service}/_draft                draft entries with an LLM: {ai_service, tables?, max_entries?, max_tokens?, model?, dry_run?, include_samples?}
 *   POST   /{service}/{id}/approve         validate against the live schema, then approve
 *   POST   /{service}/{id}/unapprove       back to draft
 *   POST   /{service}/_validate            re-check approved entries; mark those that no longer match stale
 *   PATCH  /{service}/{id}                 update; a changed name, description or definition returns the entry to draft
 *   DELETE /{service}/{id}
 *
 * Entry: {kind: term|metric|query|note, name, description?, definition}. See Definition for shapes.
 *
 * Access: besides access to system/semantic, a caller that is not a sysadmin needs access to
 * the database service itself: reading its catalog needs GET on its _schema or _table/*;
 * changing it needs PATCH on its _schema (catalog entries are schema metadata, like the
 * descriptions and labels a PATCH to _schema records). Names are unique per service and kind,
 * compared case-insensitively on every system database.
 */
class SemanticResource extends BaseRestResource
{
    protected function handleGET()
    {
        [$service, $id] = $this->path();
        if ($service === null) {
            return ['resource' => $this->overview()];
        }
        $svc = $this->dbService($service, Verbs::GET);
        if ($id === '_preview') {
            return $this->preview($svc);
        }
        if ($id === '_export') {
            return $this->export($svc);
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

        return ['resource' => $q->orderBy('kind')->orderBy('name')->get()->map(fn ($e) => $e->toApi($svc->getName()))->all()];
    }

    protected function handlePOST()
    {
        [$service, $id, $action] = $this->path();
        if ($service === null) {
            throw new BadRequestException('POST to /system/semantic/{service}.');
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
            throw new BadRequestException('Supported: POST {service}, {service}/_validate, {service}/_import, {service}/_seed, {service}/_draft, {service}/{id}/approve|unapprove.');
        }

        $created = [];
        foreach ($this->records() as $i => $r) {
            $created[] = $this->create($svc, $r, $i)->toApi($svc->getName());
        }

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
        $this->applyChanges($svc, $e, $r);
        $e->last_modified_by_id = Session::getCurrentUserId();
        $this->save($e);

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

    private function entry(object $svc, string $id): SemanticEntry
    {
        $e = ctype_digit($id) ? SemanticEntry::where('service_id', $svc->getServiceId())->find((int) $id) : null;
        if (!$e) {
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

    private function create(object $svc, array $r, int $i): SemanticEntry
    {
        $kind = is_string($r['kind'] ?? null) ? $r['kind'] : '';
        $name = $this->name($r['name'] ?? '', "resource[$i]");
        $description = $this->description($r['description'] ?? null, "resource[$i]");
        $def = $this->normalized($kind, $r['definition'] ?? null, "resource[$i]");
        $issues = self::problems($svc, $kind, $def, SchemaCheck::forService($svc));
        if ($issues !== []) {
            throw new BadRequestException("resource[$i] ($name): " . implode('; ', $issues));
        }
        if ($this->existing($svc, $kind, $name) !== null) {
            throw new BadRequestException("resource[$i]: a $kind named '$name' already exists for {$svc->getName()}.");
        }

        return $this->store($svc, $kind, $name, $description, $def, is_string($r['source'] ?? null) ? $r['source'] : 'manual');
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
        $e->stale_reason = null;
        $e->approved_date = now();
        $e->approved_by_id = Session::getCurrentUserId();
        $e->last_modified_by_id = Session::getCurrentUserId();
        $this->save($e);
    }

    private function unapprove(object $svc, SemanticEntry $e): array
    {
        $e->status = 'draft';
        $e->approved_date = null;
        $e->approved_by_id = null;
        $e->last_modified_by_id = Session::getCurrentUserId();
        $e->save();

        return $e->toApi($svc->getName());
    }

    /** @return array<string, mixed> */
    private function validateApproved(object $svc): array
    {
        $columnsOf = SchemaCheck::forService($svc);
        $report = ['checked' => 0, 'stale' => []];
        foreach (SemanticEntry::where('service_id', $svc->getServiceId())->where('status', 'approved')->get() as $e) {
            $report['checked']++;
            $issues = self::problems($svc, $e->kind, $e->definition ?? [], $columnsOf);
            if ($issues !== []) {
                $e->status = 'stale';
                $e->stale_reason = implode('; ', $issues);
                $e->save();
                $report['stale'][] = ['id' => $e->id, 'kind' => $e->kind, 'name' => $e->name, 'reason' => $e->stale_reason];
            }
        }

        return $report;
    }

    /**
     * Everything that stops an entry from working: tables and columns it names
     * that are gone, then (only if those exist) what the service rejects when the
     * entry's filter, order or related actually run.
     *
     * @return string[]
     */
    private static function problems(object $svc, string $kind, array $def, callable $columnsOf): array
    {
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
            $name = is_object($t) ? $t->name : (string) $t;
            if (!(\DreamFactory\Core\Enums\VerbsMask::GET_MASK & (int) $svc->getPermissions('_table/' . $name))) {
                continue;
            }
            $schema = $svc->getTableSchema($name);
            if ($schema) {
                $tables[$name] = ['columns' => array_map(static fn ($c) => ['name' => (string) $c->getName(true)], array_values($schema->getColumns(true)))];
            }
        }
        $model = (new SemanticModelEnricher())->enrich(['service' => $svc->getName(), 'tables' => $tables], $svc);

        return ['semantics' => $model['semantics'] ?? null];
    }

    /**
     * A portable copy of the catalog: no ids, dates or users, so it can be
     * committed to git or imported into another environment.
     *
     * @return array<string, mixed>
     */
    private function export(object $svc): array
    {
        $entries = SemanticEntry::where('service_id', $svc->getServiceId())->orderBy('kind')->orderBy('name')->get()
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
     * draft and are listed. One bad entry never fails the batch: each entry is
     * written in its own transaction, and a database error is reported under
     * `failed` for that entry instead of failing the request.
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
        $columnsOf = SchemaCheck::forService($svc);
        $report = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'approved' => 0, 'failed' => []];
        $db = SemanticEntry::query()->getConnection();
        foreach (array_values($entries) as $i => $r) {
            $r = is_array($r) ? $r : [];
            $kind = is_string($r['kind'] ?? null) ? $r['kind'] : '';
            $name = is_string($r['name'] ?? null) ? trim($r['name']) : '';
            $counted = null;
            try {
                if ($name === '' || strlen($name) > 128) {
                    throw new BadRequestException('name is required (max 128 characters)');
                }
                $description = $this->description($r['description'] ?? null);
                $def = Definition::normalize($kind, $r['definition'] ?? null);
                $e = $db->transaction(function () use ($svc, $kind, $name, $description, $def, &$counted) {
                    $e = $this->existing($svc, $kind, $name);
                    if ($e) {
                        if ($this->applyChanges($svc, $e, ['description' => $description, 'definition' => $def])) {
                            $e->last_modified_by_id = Session::getCurrentUserId();
                            $this->save($e);
                            $counted = 'updated';
                        } else {
                            $counted = 'unchanged';
                        }

                        return $e;
                    }
                    $counted = 'created';

                    return $this->store($svc, $kind, $name, $description, $def, 'imported');
                });
                $report[$counted]++;
                $counted = null;
                if ($approve && ($r['status'] ?? 'draft') === 'approved' && $e->status !== 'approved') {
                    $issues = self::problems($svc, $kind, $def, $columnsOf);
                    if ($issues !== []) {
                        throw new BadRequestException('not approved: ' . implode('; ', $issues));
                    }
                    $this->markApproved($e);
                    $report['approved']++;
                }
            } catch (InvalidDefinition|BadRequestException $ex) {
                $report['failed'][] = ['index' => $i, 'kind' => $kind, 'name' => $name, 'reason' => $ex->getMessage()];
            } catch (\Throwable $ex) {
                $report['failed'][] = ['index' => $i, 'kind' => $kind, 'name' => $name, 'reason' => 'could not be stored: '
                    . ($ex instanceof \Illuminate\Database\QueryException ? 'the database refused it' : $ex->getMessage())];
            }
        }

        return $report;
    }

    /**
     * Draft terms from what the database already records about itself (see
     * Seeder). Candidates whose kind + name already exist are skipped, so the
     * call is safe to repeat. ?dry_run=true lists the candidates without
     * creating anything.
     *
     * @return array<string, mixed>
     */
    private function seed(object $svc): array
    {
        $dryRun = filter_var($this->request->getParameter('dry_run', false), FILTER_VALIDATE_BOOLEAN);
        $candidates = Seeder::candidates(Seeder::collect($svc));
        $existing = SemanticEntry::where('service_id', $svc->getServiceId())->get(['kind', 'name'])
            ->map(static fn ($e) => strtolower($e->kind . "\0" . $e->name))->flip()->all();
        $report = ['candidates' => count($candidates), 'created' => 0, 'skipped' => 0, 'entries' => []];
        foreach ($candidates as $c) {
            if (isset($existing[strtolower($c['kind'] . "\0" . $c['name'])])) {
                $report['skipped']++;
                continue;
            }
            if ($dryRun) {
                $report['entries'][] = $c;
                continue;
            }
            $def = $this->normalized($c['kind'], $c['definition']);
            $report['entries'][] = $this->store($svc, $c['kind'], $c['name'], $c['description'], $def, Seeder::SOURCE)->toApi($svc->getName());
            $report['created']++;
        }
        if ($dryRun) {
            $report['dry_run'] = true;
        }

        return $report;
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
        $focus = is_array($focus) ? array_values(array_map('strval', $focus)) : [];
        $maxEntries = max(1, min(200, (int) $param('max_entries', Drafter::DEFAULT_MAX_ENTRIES)));
        $dryRun = filter_var($param('dry_run', false), FILTER_VALIDATE_BOOLEAN);
        // Row values (sample rows, enumerations) leave for the LLM only on request.
        $includeSamples = filter_var($param('include_samples', false), FILTER_VALIDATE_BOOLEAN);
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
        $messages = Drafter::prompt($this->dataModel($svc, $focus ?: null), $existing, $focus, $maxEntries, $includeSamples);
        // No temperature: several current models reject the parameter, and the
        // provider already leaves it out where it knows that; the default is fine.
        $options = ['max_tokens' => max(256, min(self::DRAFT_MAX_TOKENS, (int) $param('max_tokens', 4000))), 'model' => $model];
        $reply = $this->complete($ai, $aiName, $messages, $options);
        try {
            $entries = Drafter::parse((string) ($reply['content'] ?? ''));
        } catch (InvalidDefinition $e) {
            throw new BadRequestException('Could not read the model reply: ' . $e->getMessage());
        }
        $screened = Drafter::screen($entries, SchemaCheck::forService($svc), $existing);
        $report = [
            'ai_service' => $aiName,
            'model' => $reply['model'] ?? null,
            'input_tokens' => $reply['input_tokens'] ?? null,
            'output_tokens' => $reply['output_tokens'] ?? null,
            'proposed' => count($entries),
            'created' => 0,
            'rejected' => $screened['rejected'],
            'entries' => [],
        ];
        foreach ($screened['accepted'] as $c) {
            $description = $c['description'];
            if ($c['confidence'] !== null) {
                $description = trim(($description ?? '') . ' (AI draft, confidence ' . round($c['confidence'], 2) . ')');
            }
            if ($dryRun) {
                $report['entries'][] = ['kind' => $c['kind'], 'name' => $c['name'], 'description' => $description, 'definition' => $c['definition']];
                continue;
            }
            $report['entries'][] = $this->store($svc, $c['kind'], $c['name'], $description, $c['definition'], Drafter::SOURCE)->toApi($svc->getName());
            $report['created']++;
        }
        if ($dryRun) {
            $report['dry_run'] = true;
        }

        return $report;
    }

    private const DRAFT_MAX_TABLES = 60;

    /** Upper bound on the completion a draft may ask for. */
    private const DRAFT_MAX_TOKENS = 16000;

    /** Resource name drafting calls are logged under in df-ai's usage log. */
    private const USAGE_RESOURCE = 'semantic_draft';

    /**
     * One drafting completion through df-ai's own guards, as POST {ai}/chat
     * applies them: the connection's rate limit and hard-stop budgets first
     * (their 429s reach the caller unchanged), then the call, logged to the
     * usage log (cost, tokens, latency) and the opt-in prompt log, with audit
     * and budget alerts afterwards. Each guard is skipped only when df-ai does
     * not ship it.
     *
     * @return array<string, mixed>
     */
    private function complete(object $ai, string $aiName, array $messages, array $options): array
    {
        $provider = $this->provider($ai);
        $sid = (int) $ai->getServiceId();
        $providerName = method_exists($provider, 'getProviderName') ? (string) $provider->getProviderName() : '';
        $ns = 'DreamFactory\\Core\\AI\\';
        if (class_exists($ns . 'Services\\RateLimiter')) {
            ($ns . 'Services\\RateLimiter')::check($sid, $providerName);
        }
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

    /**
     * The AI connection's provider with a request timeout long enough for a
     * drafting completion (the connection default is tuned for chat turns).
     */
    private function provider(object $ai): object
    {
        $config = is_array($ai->getConfig()) ? $ai->getConfig() : [];
        $factory = 'DreamFactory\\Core\\AI\\Providers\\AiProviderFactory';
        if ($config !== [] && class_exists($factory)) {
            $config['timeout'] = max(120, (int) ($config['timeout'] ?? 0));

            return $factory::make($config);
        }

        return $ai->getProvider();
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

    /** @return array<int, array<string, mixed>> services whose catalog the caller may read */
    private function overview(): array
    {
        $rows = SemanticEntry::selectRaw('service_id, kind, status, COUNT(*) as n')->groupBy('service_id', 'kind', 'status')->get();
        $names = Service::whereIn('id', $rows->pluck('service_id')->unique())->pluck('name', 'id');
        $out = [];
        foreach ($rows as $r) {
            $name = $names[$r->service_id] ?? (string) $r->service_id;
            if (!$this->mayAccess($name, Verbs::GET)) {
                continue;
            }
            $out[$name]['service'] = $name;
            $out[$name]['counts'][$r->kind][$r->status] = (int) $r->n;
        }

        return array_values($out);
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
        if ($name === '' || strlen($name) > 128) {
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
