# ADR-001 — Database-independent migration planning and file queue

- Status: Accepted
- Date: 2026-11-30.
- Target release: 0.1.0, MIT, Copyright (c) 2026 Mylnikov Denis.
- [Russian version](ADR-001-GalaxyDBMigration.ru.md).

## Context

Schema validation, migration-file management and planning must work without a database connection. SQL generation, physical inspection and execution
belong to a database-specific implementation. This is a new unpublished API; previous method
names and compatibility aliases are not release requirements.

## Decision

Publish `denetorus/galaxy-db-migration`, namespace `Galaxy\DBMigration`, for PHP 8.4+.
The package contains `SchemaPlanner`, `MigrationFiles`, `PhpSchemaGenerator`,
`GDBMigratorInterface` and abstract `GMigrator`. It has no mandatory package dependency.

`SchemaPlanner::parseSchemaDefinition()` validates and normalizes JSON. The canonical types
are integer (16/32/64 bits, optional sequence), string (optional length), binary, boolean,
localDateTime, instant and json. Supported defaults are typed scalar literals and the defined
`now` expression for instant. The parser's explicit normalization spellings are accepted input,
not a promise to preserve previous unpublished APIs or arbitrary database type names.

Templates have one parent, expand before comparison and only add definitions. Cycles,
overrides and invalid references are rejected. `{table}` is expanded in supported index and
constraint names. Primary/unique/foreign keys and supported single-column CHECK conditions
are validated together with columns. This format is not a complete database dump.

`buildSchemaDiffOperations()` prepares safe additive changes. `buildMigrationOperations()`
validates explicit operations against both schemas, including dependency order and the
requirement to verify a copied column before dropping its source. Destructive operations
need the confirmation value returned by the adapter's reviewed plan. Arbitrary SQL is not
part of the migration-file format.

`MigrationFiles::list()` reads a queue ordered by unique `YYYYMMDDTHHMMSSZ_slug.json`
timestamps. `create()` serializes cooperating generators with a directory lock, validates
names and writes a temporary file before renaming it. The caller supplies a trusted,
existing, writable directory; hostile filesystem changes are outside this contract.

Each migration file carries the expected base SHA-256, the exact target-schema JSON text
(or null for an allowed data-only migration), optional structured operations and destructive
confirmation. The journal identity also hashes the actual file bytes. Applied files must not
be edited, removed or inserted earlier in the applied queue.

## Rationale

- Keeping PDO and SQL out of the common package permits independent consumers and unit tests.
- Structured operations make validation and destructive approval inspectable; accepting arbitrary
  SQL would bypass the planner's dependency and copy-verification guarantees.
- Resolving the end of the pending queue gives the next file the correct base instead of treating
  the current database snapshot as the base of every future migration.
- Exact file hashes detect changed applied input; semantic schema normalization separately allows
  equivalent template descriptions to compare equal without rewriting the recorded original text.

## Public composition and ownership

`GDBMigratorInterface` exposes `readStoredSchema()`, `readDatabaseSchema()`,
`registerDatabaseSchema()`, `getMigrationQueueStatus()`, `buildNextMigrationPlan()`,
`createMigration()`, `generatePhpSchema()` and `executeMigrations()`.
The common base owns configured paths, queue reading, projected-schema resolution and
orchestration. It also exposes directory-specific status and adapter-supplied static plan
builders. Protected adapter hooks validate the queue and execute one migration.

`executeMigrations()` is the public application entry for execution; there is no separate
public single-file apply API. The adapter defines transactions and storage. The interface
does not imply that a whole queue is atomic.

`PhpSchemaGenerator::generate()` returns PHP source for schema metadata. Schema validation, planning
and generation operate independently. Consumers that execute the generated source supply compatible
schema metadata classes in their own runtime.

## Consequences and release gates

Invalid schema/operation input is rejected before execution. Trust in migration files,
filesystem permissions, deployment backups and release authorization remain the host's
responsibility; hashes are integrity checks, not signatures or author authentication.

Standalone tests must cover schema normalization, templates, operation ordering, destructive
guards, file queues and code generation without a database. Installed-consumer tests must
load the installed package rather than override its namespace with source files.
`GalaxyDBMigrationPostgres` is an example of a database-specific implementation.

Publish the common 0.1.0 package before releasing an adapter that requires `^0.1.0`.
Preparation does not create a tag, publish a package, update applications or authorize
database changes. Final architectural acceptance and the release procedure are separate.
