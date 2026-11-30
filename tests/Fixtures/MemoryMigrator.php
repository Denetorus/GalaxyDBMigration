<?php
declare(strict_types=1);

namespace Galaxy\DBMigration\Tests\Fixtures;

use Galaxy\DBMigration\GMigrator;
use Galaxy\DBMigration\SchemaPlanner;
use LogicException;
use RuntimeException;

/** Test-only adapter: symbolic statements, no SQL engine and no application dependencies. */
final class MemoryMigrator extends GMigrator
{

    public function readStoredSchema(): ?array
    {
        return null;
    }

    public function readDatabaseSchema(?array $scope = null): string
    {
        return '{"tables":{}}';
    }

    public function registerDatabaseSchema(string $config, string $expectedHash): bool
    {
        throw new LogicException('This test adapter has no database.');
    }

    public static function buildSchemaDiffSql(?string $previous, string $next): array
    {
        return array_column(SchemaPlanner::buildSchemaDiffOperations($previous, $next), 'kind');
    }

    public static function buildMigrationPlan(string $previous, string $next, string $migration): array
    {
        $operations = SchemaPlanner::buildMigrationOperations($previous, $next, $migration);
        $destructive = array_filter($operations, static fn (array $op): bool => str_starts_with($op['kind'], 'drop'));
        return ['operations' => $operations, 'sql' => [],
            'confirmation' => $destructive === [] ? null : hash('sha256', $previous . $next . $migration)];
    }

    protected function validateMigrationQueue(array $queue, ?string &$projectedSchema = null): array
    {

        $projectedSchema = null;
        foreach ($queue as $file) {

            $hash = $projectedSchema === null ? null : hash('sha256', $projectedSchema);
            if ($file['base'] !== $hash) {
                throw new RuntimeException('Unexpected base hash in test queue.');
            }
            if ($file['schema'] !== null) {
                SchemaPlanner::parseSchemaDefinition($file['schema']);
                $projectedSchema = $file['schema'];
            }

        }
        return ['applied' => [], 'pending' => array_column($queue, 'identity')];

    }

    protected function executeMigration(array $file): array
    {
        return ['id' => $file['identity']['id'], 'skipped' => false];
    }

}
