# DreamFactory Semantic Catalog (df-semantic)

Business meaning for DreamFactory database APIs, served to AI agents.

The package keeps, per database service, a catalog of:

- **terms**: glossary entries ("active customer", "status 3 means cancelled") mapped to tables, fields or values
- **metrics**: named measures ("monthly revenue") defined as DreamFactory request specs, not SQL
- **queries**: verified questions with a parameterized DreamFactory request spec

Entries move through `draft` -> `approved`, and to `stale` when the schema no longer matches.
Approved entries are added to the condensed data model (`GET {service}/_spec?model=true`, which
MCP `get_data_model` serves) through df-core's `DataModelEnricherInterface`, scoped to the
tables the caller can read. Because metrics and queries are request specs, running one goes
through the normal DreamFactory pipeline: role filters, access checks and audit apply, on
every connector.

Admin API: `/api/v2/system/semantic/...` (see `src/Resources/SemanticResource.php`).
