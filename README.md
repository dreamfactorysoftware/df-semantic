# DreamFactory Semantic Catalog (df-semantic)

Business meaning for DreamFactory database APIs, served to AI agents.

The package keeps, per database service, a catalog of:

- **terms**: glossary entries ("active customer", "status 3 means cancelled") mapped to tables, fields or values
- **metrics**: named measures ("monthly revenue") defined as DreamFactory request specs, not SQL
- **queries**: verified questions with a parameterized DreamFactory request spec

Entries move through `draft` -> `approved`, and to `stale` when the schema no longer matches.
Any change to an approved entry's name, description or definition returns it to `draft`: agents
read all three, so an admin approves the text they will see. Names are unique per service and
kind, compared case-insensitively on every system database.
Approved entries are added to the condensed data model (`GET {service}/_spec?model=true&enrich=true`,
or only the block with `?model=semantics`; MCP `get_data_model` asks for them when the semantic
catalog is turned on) through df-core's `DataModelEnricherInterface`, scoped to the tables the
caller can read. A plain `?model=true` is the stock model, without the block. Because metrics and queries are request specs, running one goes
through the normal DreamFactory pipeline: role filters, access checks and audit apply, on
every connector.

Admin API: `/api/v2/system/semantic/...` (see `src/Resources/SemanticResource.php`).

### Access

Sysadmins manage every catalog. A role with access to `system/semantic` additionally needs access
to the database service itself: reading its catalog (`GET`, `_preview`, `_export`, the overview)
needs `GET` on the service's `_schema` or `_table/*`; changing it (create, edit, approve, import,
seed, draft, delete) needs `PATCH` on its `_schema`, the permission DreamFactory checks before it
records table and field descriptions and labels. `_draft` also needs `POST` on the AI Connection's
`chat`. `_preview` returns exactly the block an agent with the caller's access receives (df-core's
`?model=semantics` path: every enricher, in priority order).

### Scoping

An entry reaches a caller only when every table it references is in the caller's model and every
column it names is still there (columns a schema contract hides count as gone: the contract enricher
runs first). Tables a verified query reaches through `related` are references too. An entry with no
table reference at all (a note without `applies_to`, a term without `maps_to`) reaches only callers
that can read every table of the service, unless an admin sets `"service_wide": true` in its
definition, in which case anyone who can read the service's data model sees it.

### Parameters

Metric and query filters refer to params as `{name}`. Params named `limit` or `offset` are rejected
(they are the query tool's paging arguments). Values are filled by one rule, shared with the MCP
daemon: the filter is scanned for quote state; inside a quoted literal (`'{d}'`, `'%{q}%'`) the raw
value goes in, outside one strings and dates are single-quoted; numbers must be finite, dates
`YYYY-MM-DD[ HH:MM[:SS]]`, and strings may not contain `( ) ' " \` or control characters (nor a comma
inside `IN (...)`). The approval dry run fills them with samples by the same rule.

### Notes and examples

- **notes**: caveats the agent must know, rendered as plain sentences. `{text, severity?: info|warning, applies_to?: [{table, field?}]}`.
  Warnings are listed before the metrics; info notes trail the block. A note that names a table the caller
  cannot see is left out like any other entry. Use them for test rows, misleading view names and sentinel dates.
- **examples** on metrics and queries: question phrasings the entry answers, so an agent can match a user's question.

### What the agent receives

`semantics` is kept flat and small: `guidance`, `warnings[]`, `glossary[]` (one object per term with its mapping
inlined as `table`/`field`/`value`/`filter`), `metrics[]` and `verified_queries[]` (each with `run_with`:
`tool`, `service`, `arguments`), `notes[]`, `other_tables[]` (tables the catalog says nothing about, so the agent
looks them up instead of assuming the data is absent), and an `omitted` count. Null keys are dropped. The MCP daemon
rewrites `run_with` for the endpoint's tool style (prefixed or merged), so the block itself says nothing about tool names.

### Export and import

- `GET /api/v2/system/semantic/{service}/_export` returns `{service, exported_at, entries:[{kind, name, description, definition, status}]}`
  with no ids or dates, so a catalog can live in git or move between environments.
- `POST /api/v2/system/semantic/{service}/_import[?approve=true]` upserts by kind + name. New entries are created as draft with
  `source = imported`; existing ones take the document's description and definition (a changed definition returns to draft).
  With `approve=true`, entries the document marks `approved` are validated against the live schema and approved; the ones
  that fail stay draft and are reported under `failed`. One bad entry never fails the batch.

### Seeding

`POST /api/v2/system/semantic/{service}/_seed[?dry_run=true]` drafts glossary terms from what the database
already records about itself: table and column descriptions and labels from DreamFactory's schema extras, and
column comments the SQL driver reads from the database (MySQL, PostgreSQL). Nothing is invented. Column
descriptions beat comments; a column with only a label becomes a term that maps the human word to the stored
name. Candidates whose kind + name already exist are skipped, so the call is safe to repeat; `dry_run=true`
lists the candidates without creating anything. Seeded entries are drafts with `source = seeded`.

### AI drafting

`POST /api/v2/system/semantic/{service}/_draft` with `{"ai_service": "<AI Connection service>", "tables"?: [...],
"max_entries"?: 40, "max_tokens"?: 4000, "model"?: "...", "dry_run"?: false, "include_samples"?: false}` asks the
LLM behind a df-ai AI Connection for catalog entries (df-ai is a suggested dependency). The input is the service's
condensed data model (tables, columns, types, row counts, foreign keys, and the labels, descriptions and allowed
values an admin recorded), plus the names of existing entries so they are not repeated; `tables` narrows the
model to a few tables.

**Row values leave only on request.** By default no sample rows and no enumerated column values are sent to the
LLM: only schema, labels and descriptions. `"include_samples": true` adds them (better proposals for coded
values, at the cost of sending real data to the provider).

The call goes through the AI Connection's own guards, as `POST {ai}/chat` does: its rate limit and hard-stop
budgets are checked first (a refusal is the 429 df-ai returns), and the completion is written to df-ai's usage
log under resource `semantic_draft` (tokens, cost, latency), to the prompt log when the connection opts in, and
to the audit stream. `max_tokens` is capped at 16000. The prompt asks for terms, notes about traps
(test rows, sentinel dates, misleading names, history tables), metrics and queries, each with a confidence.
The reply is screened: every definition is normalised, its tables and columns are checked against the live
schema, and repeats are dropped; what fails is listed under `rejected` with the reason. Accepted entries are
stored as drafts with `source = drafted` and the confidence noted in the description. Nothing reaches an
agent until an admin approves it, and approval runs the usual schema check and dry run.
