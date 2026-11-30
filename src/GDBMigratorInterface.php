<?php
declare(strict_types=1);

namespace Galaxy\DBMigration;

interface GDBMigratorInterface
{

    /** @return array{version: int|string, config: string, sha256: string}|null Last applied schema snapshot. */
    public function readStoredSchema(): ?array;

    /** @param list<string>|null $scope Tables to inspect. Returns the physical schema as JSON. */
    public function readDatabaseSchema(?array $scope = null): string;

    public function registerDatabaseSchema(string $config, string $expectedHash): bool;

    public function getMigrationQueueStatus(): array;

    public function buildNextMigrationPlan(?string $migration = null): array;

    public function createMigration(
        string $slug,
        ?string $migration = null,
        ?string $confirmation = null,
    ): string;

    public function generatePhpSchema(): string;

    public function executeMigrations(): array;

}
