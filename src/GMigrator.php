<?php
declare(strict_types=1);

namespace Galaxy\DBMigration;

use InvalidArgumentException;
use RuntimeException;

abstract class GMigrator implements GDBMigratorInterface
{

    public function __construct(
        private readonly ?string $migrationsDirectory = null,
        private readonly ?string $targetSchemaFile = null,
        private readonly ?string $baseSchemaFile = null,
    ) {
    }

    abstract public static function buildSchemaDiffSql(?string $previous, string $next): array;

    abstract public static function buildMigrationPlan(string $previous, string $next, string $migration): array;

    abstract protected function validateMigrationQueue(array $queue, ?string &$projectedSchema = null): array;

    abstract protected function executeMigration(array $file): array;

    final public function generatePhpSchema(): string
    {
        if ($this->targetSchemaFile === null) {
            throw new InvalidArgumentException('A target schema file is required to generate PHP metadata.');
        }
        return PhpSchemaGenerator::generate(self::readSchemaFile($this->targetSchemaFile));
    }

    final public function getMigrationQueueStatus(): array
    {
        return $this->getMigrationQueueStatusForDirectory($this->getMigrationDirectory());
    }

    final public function executeMigrations(): array
    {

        $queue = $this->readMigrationQueue($this->getMigrationDirectory());
        $this->validateMigrationQueue($queue);
        $results = [];
        foreach ($queue as $file) {
            $results[] = $this->executeMigration($file);
        }
        return $results;

    }

    final public function buildNextMigrationPlan(?string $migration = null): array
    {

        [$base, $target] = $this->resolveMigrationSchemas();
        if ($migration !== null) {
            if ($base === null) {
                throw new InvalidArgumentException('Explicit operations require a base schema.');
            }
            return static::buildMigrationPlan($base, $target, self::formatMigrationOperationsJson($migration));
        }
        return ['base' => $base === null ? null : hash('sha256', $base), 'sha256' => hash('sha256', $target),
            'sql' => static::buildSchemaDiffSql($base, $target), 'confirmation' => null];

    }

    final public function createMigration(string $slug, ?string $migration = null, ?string $confirmation = null): string
    {

        return MigrationFiles::create(
            $this->getMigrationDirectory(),
            $slug,
            function () use ($migration, $confirmation): string {

                [$base, $target] = $this->resolveMigrationSchemas();
                $file = ['base' => $base === null ? null : hash('sha256', $base), 'schema' => $target];
                if ($migration !== null) {

                    if ($base === null) {
                        throw new InvalidArgumentException('Explicit operations require a base schema.');
                    }
                    $canonical = self::formatMigrationOperationsJson($migration);
                    $plan = static::buildMigrationPlan($base, $target, $canonical);
                    if ($plan['confirmation'] !== null && !hash_equals($plan['confirmation'], $confirmation ?? '')) {
                        throw new InvalidArgumentException(
                            'Deletion requires the confirmation SHA-256 from the reviewed plan.'
                        );
                    }
                    $file['operations'] = json_decode($canonical, true, 64, JSON_THROW_ON_ERROR)['operations'];
                    if ($plan['confirmation'] !== null) {
                        $file['confirmation'] = $confirmation;
                    }

                } elseif (static::buildSchemaDiffSql($base, $target) === []) {
                    throw new InvalidArgumentException('No schema changes to generate.');
                }
                return json_encode($file, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";

            }
        );

    }

    private static function formatMigrationOperationsJson(string $migration): string
    {
        $decoded = json_decode($migration, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || array_keys($decoded) !== ['operations'] || !is_array($decoded['operations'])) {
            throw new InvalidArgumentException('Expected an operations file.');
        }
        return json_encode($decoded, JSON_THROW_ON_ERROR);
    }

    private function resolveMigrationSchemas(): array
    {

        $status = $this->validateMigrationQueue($this->readMigrationQueue($this->getMigrationDirectory()), $projected);
        if ($this->baseSchemaFile !== null) {
            $provided = self::readSchemaFile($this->baseSchemaFile);
            if ($status['pending'] !== [] && $provided !== $projected) {
                throw new InvalidArgumentException('Base schema file differs from the end of the pending queue.');
            }
            $projected = $provided;
        }
        if ($this->targetSchemaFile === null) {
            throw new InvalidArgumentException('A target schema file is required to generate migrations.');
        }
        return [$projected, self::readSchemaFile($this->targetSchemaFile)];

    }

    private static function readSchemaFile(string $path): string
    {
        if (!is_file($path) || ($content = file_get_contents($path)) === false) {
            throw new RuntimeException('Cannot read schema file: ' . $path);
        }
        SchemaPlanner::parseSchemaDefinition($content);
        return $content;
    }

    private function getMigrationDirectory(): string
    {
        if ($this->migrationsDirectory === null) {
            throw new InvalidArgumentException('A migrations directory is required.');
        }
        return $this->migrationsDirectory;
    }


    final public function getMigrationQueueStatusForDirectory(string $directory): array
    {
        return $this->validateMigrationQueue($this->readMigrationQueue($directory));
    }

    private function readMigrationQueue(string $directory): array
    {

        $queue = [];
        foreach (MigrationFiles::list($directory) as $path) {
            $content = file_get_contents($path);
            if ($content === false) {
                throw new RuntimeException('Cannot read migration file: ' . basename($path));
            }
            $queue[] = self::parseMigrationFile(basename($path), $content);
        }
        return $queue;

    }

    private static function parseMigrationFile(string $filename, string $content): array
    {

        $time = MigrationFiles::parseTimestamp($filename);
        $file = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($file) || array_diff(array_keys($file), ['base', 'schema', 'operations', 'confirmation'])
            || !array_key_exists('base', $file)
            || ($file['base'] !== null && (!is_string($file['base']) || !preg_match('/\A[a-f0-9]{64}\z/D', $file['base'])))
            || !array_key_exists('schema', $file) || ($file['schema'] !== null && !is_string($file['schema']))
            || (array_key_exists('operations', $file) && !is_array($file['operations']))
            || (array_key_exists('confirmation', $file) && !is_string($file['confirmation']))) {
            throw new InvalidArgumentException('Invalid migration file: ' . $filename);
        }
        $operations = isset($file['operations'])
        ? json_encode(['operations' => $file['operations']], JSON_THROW_ON_ERROR)
        : null;
        if ($file['schema'] === null) {

            if ($operations === null || $file['operations'] === []) {
                throw new InvalidArgumentException('Data files require operations.');
            }
            foreach ($file['operations'] as $operation) {
                if (!is_array($operation)
                    || !in_array($operation['kind'] ?? null, ['backfillColumn', 'copyColumn', 'verifyColumnCopy'], true)) {
                    throw new InvalidArgumentException('Unsupported data-only operation.');
                }
            }

        }
        return [
            'schema' => $file['schema'], 'base' => $file['base'], 'operations' => $operations,
            'confirmation' => $file['confirmation'] ?? null,
            'identity' => ['id' => substr($filename, 0, -5), 'time' => $time, 'sha256' => hash('sha256', $content)],
        ];

    }

}
