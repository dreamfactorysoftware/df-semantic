# DreamFactory Semantic Catalog (df-semantic)

Business meaning for DreamFactory database APIs, served to AI agents.

It is available in every DreamFactory edition. Drafting entries with AI also needs df-ai.

The package keeps, per database service, a catalog of:

- **terms**: glossary entries ("active customer", "status 3 means cancelled") mapped to tables, fields or values
- **metrics**: named measures ("monthly revenue") defined as DreamFactory request specs, not SQL
- **queries**: verified questions with a parameterized DreamFactory request spec

Entries move through `draft` -> `approved`, and to `stale` when the schema no longer matches.
Any change to an approved entry's name, description or definition returns it to `draft`: agents
read all three, so an admin approves the text they will see. Names are unique per service and
kind, compared case-insensitively on every system database. Creating several entries in one request
creates all of them or none. Deleting a service deletes its entries.
Approved entries are added to the condensed data model (`GET {service}/_spec?model=true&enrich=true`,
or only the block with `?model=semantics`; MCP `get_data_model` asks for them when the semantic
catalog is turned on) through df-core's `DataModelEnricherInterface`, scoped to the tables the
caller can read. A plain `?model=true` is the stock model, without the block. Because metrics and queries are request specs, running one goes
through the normal DreamFactory pipeline: role filters, access checks and audit apply, on
every connector.

Admin UI: AI > Semantic Catalog.

Admin API: `/api/v2/system/semantic/...` (see `src/Resources/SemanticResource.php`). `GET /api/v2/system/semantic`
lists the services that have entries with their counts by kind and status; `?all=true` adds every other active
database the caller may read, with `counts` as `{}`.

### Names

Definitions name tables, columns and relationships as the REST API does: the alias when one is set,
else the database name, in exact letter case. Any name the service has can be used (spaces, hyphens,
leading digits and non-ASCII letters included). The database name of an aliased object is refused with
a message that gives the right one.

### Approval and validation

`POST {service}/{id}/approve` and `POST {service}/_validate` read the schema from the database, not from
DreamFactory's cache, so changes made outside DreamFactory are seen. Each entry's tables, columns and
relationships are looked up, then the service runs the request an agent would send with `limit 1`: a
query or term with its fields, filter, order and related, a metric with its aggregates and grouping.
What the service refuses cannot be approved, nor can SUM or AVG over a date, time or binary column.
(On services that do not compute aggregates themselves, the read behind the metric is tried instead.)
The request runs with the caller's own access: an entry on a table the caller cannot `GET` through
`_table` is reported as `not checked` and is not created or approved by that caller; a user who can read
the table (or a sysadmin) creates or approves it.

`_validate` returns `{checked, stale, unchecked}`. Entries that no longer match become `stale`. When the
database cannot be reached the call fails with HTTP 503 and no status changes. Entries the caller's role
cannot try out (a table or `related` table it cannot read, or a record filter that gets in the way) keep their status and are listed under
`unchecked`; run `_validate` as an administrator to check them.

### Access

Sysadmins manage every catalog. A role with access to `system/semantic` additionally needs access
to the database service itself: reading its catalog (`GET`, `_preview`, `_export`, `_request`, the overview)
needs `GET` on the service's `_schema` or `_table/*`; changing it (create, edit, approve, import,
seed, draft, delete) needs `PATCH` on its `_schema`, the permission DreamFactory checks before it
records table and field descriptions and labels. `_draft` also needs `POST` on the AI Connection's
`chat`.

Such a role works only with the entries on tables it can read: an entry can be listed, exported, counted and
changed only when the role has `GET` on the service's `_schema/{table}` or `_table/{table}` for
every table the entry refers to, those a query reaches through `related` included. Any other entry answers as
not found, `_request` says of a table the role cannot read that it does not exist, `_validate` skips the entry,
and `_import` lists it under `failed` instead of changing it. `_schema` alone therefore shows only entries that
name no table; those are visible to all who may read the catalog. `_schema/*` or `_table/*` shows everything. The
overview never contacts the databases, so for a role that cannot read every table its counts leave out queries
with `related`.

`_preview` returns exactly the block an agent with the caller's access receives (df-core's
`?model=semantics` path: every enricher, in priority order).

### Scoping

An entry reaches a caller only when every table it references is in the caller's model and every
column it names is still there (columns a schema contract hides count as gone: the contract enricher
runs first). Column names inside the free text of `filter`, `order` and `maps_to.filter` are not
checked here, nor are relationships a contract hides, so do not write names or values there that some
readers of the table should not see. Tables a verified query reaches through `related` are references too. An entry with no
table reference at all (a note without `applies_to`, a term without `maps_to`) reaches only callers
that can read every table of the service, unless an admin sets `"service_wide": true` in its
definition, in which case anyone who can read the service's data model sees it.

### Parameters

Metric and query filters refer to params as `{name}`. Params named `limit` or `offset` are rejected
(they are the query tool's paging arguments). Every param must be supplied when the entry runs;
`"required": false` is refused. Values are filled by one rule, shared with the MCP
daemon: the filter is scanned for quote state; inside a quoted literal (`'{d}'`, `'%{q}%'`) the raw
value goes in, outside one strings and dates are single-quoted; numbers must be finite, booleans
`true` or `false`, dates `YYYY-MM-DD[ HH:MM[:SS]]` and ones that exist, and strings may not contain `( ) ' " \` or control characters (nor a comma
inside `IN (...)`). The approval dry run fills them with samples by the same rule.

### Running an entry

`POST {service}/_request` with `{"id": 12}`, or with `{"kind": "...", "definition": {...}}` for an entry that is not
saved, returns the REST request the entry stands for. It reads no table data: send the request yourself, to
`/api/v2/` + `path`, so your roles, masking, limits and audit apply.

```json
{"method": "GET", "path": "claims/_table/Appeal%20Letters",
 "query": {"filter": "outcome = 'upheld'", "limit": 10, "include_count": true}}
```

`params` (`{"outcome": "upheld"}`) fills the filter by the rule above. `limit` is 1 to 100, 10 by default; a query with
a lower limit keeps its own. A grouped metric is ordered by its group columns (unless the name of one contains a
space, which `order` cannot hold). For a metric, `columns` (`[{key, label, aggregate}]`) names the result columns in
order; `key` is the column's key in each result row (`COUNT_ALL`, `SUM_paid_cents`; lower case from PostgreSQL). Compare
it ignoring letter case. A row without the key of an aggregate means it was not calculated, for example because Data
Masking took the column out.
A term runs when it is mapped to a value or a filter. Anything that cannot run is refused with HTTP 400 and the
reason: notes and other terms, missing or invalid params, names the schema does not have, and metrics on services
that do not compute aggregates themselves. `_request` changes nothing, so a role with only `GET` on `system/semantic`
can send it with the header `X-HTTP-Method: GET`.

### Notes and examples

- **notes**: caveats the agent must know, rendered as plain sentences. `{text, severity?: info|warning, applies_to?: [{table, field?}]}`.
  Warnings are listed before the metrics; info notes trail the block. A note that names a table the caller
  cannot see is left out like any other entry. The line reads `name (tables): text`; a name that only repeats how the
  text begins is left out, `tables: text`. Use them for test rows, misleading view names and sentinel dates.
- **examples** on metrics and queries: question phrasings the entry answers, so an agent can match a user's question.

### What the agent receives

`semantics` is kept flat and small: `guidance`, `warnings[]`, `glossary[]` (one object per term with its mapping
inlined as `table`/`field`/`value`/`filter`), `metrics[]` and `verified_queries[]` (each with `run_with`:
`tool`, `service`, `arguments`), `notes[]`, `other_tables[]` (tables the catalog says nothing about, so the agent
looks them up instead of assuming the data is absent), and an `omitted` count. Null keys are dropped, except a term's `value`: null there means the term explains a missing value. An
empty string cannot be mapped, because DreamFactory reads one in a request as null. In the enriched model each
mapped column also carries `value_meanings`, an object of stored value to term (a null value is keyed `"null"`), and a column that
a term explains as a whole carries `meaning`. The MCP daemon
rewrites `run_with` for the endpoint's tool style (prefixed or merged), so the block itself says nothing about tool names.

### Export and import

- `GET /api/v2/system/semantic/{service}/_export` returns `{service, exported_at, entries:[{kind, name, description, definition, status}]}`
  with no ids or dates, so a catalog can live in git or move between environments.
- `POST /api/v2/system/semantic/{service}/_import[?approve=true]` upserts by kind + name. New entries are created as draft with
  `source = imported`; existing ones take the document's description and definition (a changed definition returns to draft).
  With `approve=true`, entries the document marks `approved` are validated against the live schema and approved; the ones
  that fail stay draft and are reported under `failed`. One bad entry never fails the batch. Importing the same
  document again is cheap: entries that already match are counted as `unchanged`.
- System packages (`system/package`) do not include the catalog. Move it with `_export` and `_import` after the
  service exists in the target environment.

### Seeding

`POST /api/v2/system/semantic/{service}/_seed[?dry_run=true]` drafts glossary terms from what the database
already records about itself: table and column descriptions and labels from DreamFactory's schema extras, and
column comments the SQL driver reads from the database (MySQL, PostgreSQL). Nothing is invented. Column
descriptions beat comments; a column with only a label becomes a term that maps the human word to the stored
name. A table or column that a term already describes (mapped to it, with no value or filter, under any name) is
skipped, so the call is safe to repeat; a name another term uses gets the table appended. `dry_run=true` lists
the candidates without creating anything. A candidate that cannot become an entry is listed under `failed` with
the reason and the others go ahead. Seeded entries are drafts with `source = seeded`.

### AI drafting

`POST /api/v2/system/semantic/{service}/_draft` with `{"ai_service": "<AI Connection service>", "tables"?: [...],
"max_entries"?: 40, "max_tokens"?: 4000 (100 per entry above 40 entries), "model"?: "...", "dry_run"?: false, "include_samples"?: false}` asks the
LLM behind a df-ai AI Connection for catalog entries (df-ai is a suggested dependency). The input is the service's
condensed data model (tables, columns, types, row counts, foreign keys, and the labels, descriptions and allowed
values an admin recorded, and the table and column comments stored in the database), plus the names of existing entries so they are not repeated; `tables` narrows the
model to a few tables. A table the service does not have is refused before the LLM is called.

**Row values leave only on request.** By default no sample rows and no enumerated column values are sent to the
LLM: only schema, labels and descriptions. `"include_samples": true` adds them (better proposals for coded
values, at the cost of sending real data to the provider). Each value is cut to 100 characters and binary
data is replaced with `<binary>`.
`include_samples` is refused while Data Masking (df-masking) is on.

The call goes through the AI Connection's own guards, as `POST {ai}/chat` does: its rate limit and hard-stop
budgets are checked first (a refusal is the 429 df-ai returns), and the completion is written to df-ai's usage
log under resource `semantic_draft` (tokens, cost, latency), to the prompt log when the connection opts in, and
to the audit stream. `max_tokens` is capped at 16000. The prompt asks for terms, notes about traps
(test rows, sentinel dates, misleading names, history tables), metrics and queries, each with a confidence.
The reply is screened: every definition is normalised, its tables and columns are checked against the live
schema, and repeats are dropped; what fails is listed under `rejected` with the reason. Accepted entries are
stored as drafts with `source = drafted` and the confidence noted at the end of the description, for the
reviewer: approving the entry removes the note. Accepted entries beyond `max_entries` are listed under
`rejected`, and one the database refuses under `failed`; the others are stored. Nothing reaches an
agent until an admin approves it, and approval runs the usual schema check and dry run.

When the reply stops at its token limit, the complete entries in it are used and the report carries
`"truncated": true` with a `note`; with no complete entry the call fails and names the settings to change.

The LLM is called once, with no automatic retry, and has until 160 seconds after the start of the request to
answer (the stock nginx site allows 180). A slower model gives a JSON error that says what to try (fewer tables,
fewer drafts, a faster model), and nothing is stored. A proxy in front of DreamFactory needs a read timeout of
at least 180 seconds.
