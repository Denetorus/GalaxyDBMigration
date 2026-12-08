# ADR-002. Shared CHECK IN contract

[Русская версия](ADR-002-CHECK-IN.ru.md)

Status — accepted.
Date — 2026-12-08.

## Context and contract

GalaxyFW migrators use the shared format `{"column":"status","operator":"in","value":["queued","running"]}`. `SchemaPlanner` validates a nonempty JSON array of string, integer, or boolean literals that match the column type and integer width. The order of values is preserved. The planner rejects `null`, mixed types, and objects with numeric keys. Nullable columns retain standard SQL CHECK semantics. Existing comparisons and NULL predicates retain their contract.

- SQLite includes CHECK IN when creating a table and rejects CHECK changes on existing tables. Schema export returns the stored managed schema after validating the catalog against the recorded fingerprint.
- PostgreSQL builds SQL and preflight checks in the internal `PostgresMigrationSql` class. Public methods, transactions, and the migration journal remain in `GMigratorPostgres`. The generator emits IN for lists with multiple elements and ANY with ARRAY for a single element so that PostgreSQL preserves membership when the catalog is read. Supported `pg_get_constraintdef` forms include ANY with ARRAY and an OR chain of equality comparisons on the same column. The reader rejects other expressions.

## Verification

Checks on SQLite and PostgreSQL covered accepted values and rejection of values outside the list, including quoted strings, integers, and a single-element boolean list. NULL behavior was verified for a nullable column. A second run skipped the applied migration. The exported and original schemas produced no differences in either comparison direction.
