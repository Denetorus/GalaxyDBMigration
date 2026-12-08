<?php
declare(strict_types=1);

use Galaxy\DBMigration\GMigrator;
use Galaxy\DBMigration\GDBMigratorInterface;
use Galaxy\DBMigration\MigrationFiles;
use Galaxy\DBMigration\PhpSchemaGenerator;
use Galaxy\DBMigration\SchemaPlanner;
use Galaxy\DBMigration\Tests\Fixtures\MemoryMigrator;

if (isset($argv[1])) {

    $loader = require $argv[1];
    foreach ([GMigrator::class, SchemaPlanner::class] as $class) {
        $file = str_replace('\\', '/', (new ReflectionClass($class))->getFileName());
        if (!str_contains($file, '/vendor/denetorus/galaxy-db-migration/src/')) {
            throw new RuntimeException('Installed mode requires Composer consumer classes, no source overrides.');
        }
    }

} else {

    spl_autoload_register(static function (string $class): void {
            $prefix = 'Galaxy\\DBMigration\\';
            if (str_starts_with($class, $prefix)) {
                require dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            }
        });

}
require __DIR__ . '/Fixtures/MemoryMigrator.php';

$checks = 0;
$verify = static function (bool $value) use (&$checks): void {
    if (!$value) {
        throw new RuntimeException('Common check failed: ' . ($checks + 1));
    }
    $checks++;
};
$reject = static function (Closure $run) use ($verify): void {

    try {
        $run();
    } catch (InvalidArgumentException | RuntimeException | JsonException) {
        $verify(true);
        return;
    }
    throw new LogicException('Expected a rejected invalid contract.');

};
$json = static fn (array $value): string => json_encode($value, JSON_THROW_ON_ERROR);
$schema = static fn (array $table): string => $json(['tables' => ['records' => $table]]);
$base = ['columns' => ['id' => ['type' => 'integer', 'bits' => 32],
        'value' => ['type' => 'string', 'nullable' => true]], 'primaryKey' => ['id']];
$empty = '{"tables":{}}';
$initial = $schema($base);
$membership = $base + ['checks' => [
    'value_ck' => ['column' => 'value', 'operator' => 'in', 'value' => ["O'Reilly", 'queued']],
    'id_ck' => ['column' => 'id', 'operator' => 'in', 'value' => [-2147483648, 1]],
]];
$parsed = SchemaPlanner::parseSchemaDefinition($schema($membership))['records']['checks'];
$verify($parsed === $membership['checks']);
$verify(SchemaPlanner::buildSchemaDiffOperations($initial, $schema($membership))[0]['kind'] === 'addCheck');
foreach ([null, [], 'queued', ['active' => 'queued'], (object) ['queued'], [null], [true], [1], [1.5], [['queued']]]
    as $invalid) {
    $bad = $membership;
    $bad['checks']['value_ck']['value'] = $invalid;
    $reject(fn () => SchemaPlanner::parseSchemaDefinition($schema($bad)));
}
$bad = $membership;
$bad['checks']['id_ck']['value'] = [2147483648];
$reject(fn () => SchemaPlanner::parseSchemaDefinition($schema($bad)));
$bad = $membership;
$bad['columns']['value'] = ['type' => 'json'];
$reject(fn () => SchemaPlanner::parseSchemaDefinition($schema($bad)));
$bad = $membership;
$bad['checks']['value_ck']['value'] = ["bad\0value"];
$reject(fn () => SchemaPlanner::parseSchemaDefinition($schema($bad)));
$singleton = $membership;
$singleton['checks']['value_ck']['value'] = ['only'];
$verify(SchemaPlanner::parseSchemaDefinition($schema($singleton))['records']['checks']['value_ck']['value'] === ['only']);
$template = ['templates' => ['fixture' => $membership], 'tables' => ['records' => ['template' => 'fixture']]];
$verify(SchemaPlanner::parseSchemaDefinition($json($template))['records']['checks'] === $parsed);
$template['templates']['fixture']['checks']['value_ck']['value'] = (object) ['queued'];
$reject(fn () => SchemaPlanner::parseSchemaDefinition($json($template)));
$verify(SchemaPlanner::parseSchemaDefinition($empty) === []);
$operations = SchemaPlanner::buildSchemaDiffOperations(null, $initial);
$verify(array_column($operations, 'kind') === ['createTable'] && !array_key_exists('sql', $operations[0]));
$verify(SchemaPlanner::buildSchemaDiffOperations($initial, $initial) === []);
foreach ([['type' => 'integer', 'bits' => 16], ['type' => 'integer', 'bits' => 64], ['type' => 'string', 'length' => 20],
        ['type' => 'binary'], ['type' => 'json'], ['type' => 'boolean'], ['type' => 'localDateTime'], ['type' => 'instant'],
        ['type' => 'serial'], ['type' => 'text'], ['type' => 'varchar50'], ['type' => 'bytea'],
        ['type' => 'timestamp'], ['type' => 'timestamptz', 'default' => 'now']] as $column) {

    $table = ['columns' => ['sample' => $column]];
    $parsed = SchemaPlanner::parseSchemaDefinition($schema($table));
    $verify(isset($parsed['records']['columns']['sample']['type']));
    $code = PhpSchemaGenerator::generate($schema($table));
    if (function_exists('token_get_all')) {
        token_get_all($code, TOKEN_PARSE);
    } else {

        // Linux php -n may disable shared tokenizer; syntax checking still needs no extensions.
        $file = tempnam(sys_get_temp_dir(), 'galaxy-migration-render-');
        file_put_contents($file, $code);
        $pipes = [];
        $process = proc_open([PHP_BINARY, '-n', '-l', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start generated PHP syntax check.');
        }
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('Generated PHP syntax check failed.');
        }

    }
    $verify(str_contains($code, 'new ColumnSchema(') && str_contains($code, 'new TableSchema('));

}
foreach (['not-json', '{}', '{"tables":null}', '{"tables":{},"unknown":1}'] as $bad) {
    $reject(fn () => SchemaPlanner::parseSchemaDefinition($bad));
}
foreach ([['type' => 'unknown'], ['type' => 'integer', 'bits' => 8], ['type' => 'string', 'length' => 0],
        ['type' => 'string', 'bits' => 32], ['type' => 'integer', 'generated' => 'sequence', 'nullable' => true],
        ['type' => 'integer', 'bits' => 16, 'default' => 32768], ['type' => 'boolean', 'default' => 'false'],
        ['type' => 'string', 'length' => 1, 'default' => 'long'], ['type' => 'json', 'default' => []],
        ['type' => 'integer', 'unexpected' => true]] as $bad) {
    $reject(fn () => SchemaPlanner::parseSchemaDefinition($schema(['columns' => ['sample' => $bad]])));
}
$reject(fn () => SchemaPlanner::parseSchemaDefinition($json(['tables' => ['bad;DROP' => $base]])));
$reject(fn () => SchemaPlanner::buildSchemaDiffOperations($initial, $empty));
$template = ['templates' => ['parent' => ['columns' => ['id' => ['type' => 'integer']]],
        'child' => ['template' => 'parent', 'columns' => ['value' => ['type' => 'string']]]],
    'tables' => ['records' => ['template' => 'child', 'indexes' => ['{table}_value_idx' => ['value']]]]];
$parsed = SchemaPlanner::parseSchemaDefinition($json($template));
$verify(isset($parsed['records']['columns']['id'], $parsed['records']['indexes']['records_value_idx']));
$verify(SchemaPlanner::buildSchemaDiffOperations($json($template), $json(['tables' => $parsed])) === []);
$bad = $template;
$bad['templates']['parent']['template'] = 'child';
$reject(fn () => SchemaPlanner::parseSchemaDefinition($json($bad)));
$bad = $template;
$bad['tables']['records']['template'] = 'missing';
$reject(fn () => SchemaPlanner::parseSchemaDefinition($json($bad)));
$bad = $template;
$bad['tables']['records']['columns']['id'] = ['type' => 'integer'];
$reject(fn () => SchemaPlanner::parseSchemaDefinition($json($bad)));

$cases = [];
$target = $base;
$target['columns']['extra'] = ['type' => 'integer', 'nullable' => true];
$cases[] = [
    $target,
    [
        [
            'kind' => 'addColumn',
            'table' => 'records',
            'column' => 'extra',
            'definition' => $target[
                'columns'
            ][
                'extra'
            ]
        ]
    ]
];
$target = $base;
$target['columns']['renamed'] = $target['columns']['value'];
unset($target['columns']['value']);
$cases[] = [$target, [['kind' => 'renameColumn', 'table' => 'records', 'from' => 'value', 'to' => 'renamed']]];
$target = $base;
$target['columns']['value']['default'] = 'hello';
$cases[] = [$target, [['kind' => 'setDefault', 'table' => 'records', 'column' => 'value', 'value' => 'hello']]];
$target = $base;
$target['columns']['value']['nullable'] = false;
$cases[] = [
    $target,
    [
        [
            'kind' => 'backfillColumn',
            'table' => 'records',
            'column' => 'value',
            'value' => 'x',
            'where' => 'isNull'
        ],
        ['kind' => 'setNotNull', 'table' => 'records', 'column' => 'value']
    ]
];
$target = $base;
$target['columns']['value']['length'] = 50;
$cases[] = [$target, [['kind' => 'alterColumnLength', 'table' => 'records', 'column' => 'value', 'to' => 50]]];
$target = $base;
$target['columns']['id']['bits'] = 64;
$cases[] = [$target, [['kind' => 'alterColumnType', 'table' => 'records', 'column' => 'id',
            'to' => ['type' => 'integer', 'bits' => 64], 'conversion' => 'widenInteger']]];
$target = $base;
$target['columns']['value'] = ['type' => 'integer', 'nullable' => true];
$cases[] = [$target, [['kind' => 'alterColumnType', 'table' => 'records', 'column' => 'value',
            'to' => ['type' => 'integer', 'bits' => 32], 'conversion' => 'decimalStringToInteger']]];
$target = $base;
unset($target['columns']['value']);
$cases[] = [$target, [['kind' => 'dropColumn', 'table' => 'records', 'column' => 'value']]];
foreach ($cases as [$target, $ops]) {
    $result = SchemaPlanner::buildMigrationOperations($initial, $schema($target), $json(['operations' => $ops]));
    $verify(count($result) === count($ops));
    $verify(!str_contains($json($result), 'ALTER TABLE') && !isset($result['sql']));
}
foreach (['indexes' => ['value_idx' => ['value']], 'uniqueKeys' => ['value_uq' => ['value']],
        'checks' => ['value_ck' => ['column' => 'value', 'operator' => 'isNotNull']]] as $group => $definition) {

    $target = $base + [$group => $definition];
    $kind = ['indexes' => 'createIndex', 'uniqueKeys' => 'addUniqueKey', 'checks' => 'addCheck'][$group];
    $name = array_key_first($definition);
    $verify(count(SchemaPlanner::buildMigrationOperations($initial, $schema($target), $json(['operations' => [
                            ['kind' => $kind, 'table' => 'records', 'name' => $name],
                        ]]))) === 1);
    $drop = ['indexes' => 'dropIndex', 'uniqueKeys' => 'dropUniqueKey', 'checks' => 'dropCheck'][$group];
    $verify(count(SchemaPlanner::buildMigrationOperations($schema($target), $initial, $json(['operations' => [
                            ['kind' => $drop, 'table' => 'records', 'name' => $name],
                        ]]))) === 1);
    $renamed = $target;
    $renamed[$group] = ['renamed' => current($definition)];
    $verify(
        count(
            SchemaPlanner::buildMigrationOperations(
                $schema($target),
                $schema($renamed),
                $json(
                    [
                        'operations' => [
                            [
                                'kind' => $group === 'indexes' ? 'renameIndex' : 'renameConstraint',
                                'table' => 'records',
                                'from' => $name,
                                'to' => 'renamed'
                            ],
                        ]
                    ]
                )
            )
        ) === 1
    );

}
$verify(
    count(
        SchemaPlanner::buildMigrationOperations(
            $initial,
            $json(
                [
                    'tables' => [
                        'renamed' => $base
                    ]
                ]
            ),
            $json(
                [
                    'operations' => [
                        ['kind' => 'renameTable', 'from' => 'records', 'to' => 'renamed'],
                    ]
                ]
            )
        )
    ) === 1
);
$verify(count(SchemaPlanner::buildMigrationOperations($initial, $empty, $json(['operations' => [
                        ['kind' => 'dropTable', 'table' => 'records'],
                    ]]))) === 1);
foreach ([[], [['kind' => 'arbitrarySql', 'sql' => 'DROP SCHEMA public CASCADE']],
        [['kind' => 'dropColumn', 'table' => 'records', 'column' => 'id']],
        [['kind' => 'setDefault', 'table' => 'records', 'column' => 'value', 'value' => null]],
        [['kind' => 'dropTable', 'table' => 'records', 'unknown' => true]]] as $ops) {
    $reject(fn () => SchemaPlanner::buildMigrationOperations($initial, $empty, $json(['operations' => $ops])));
}
$copyBase = $base;
$copyBase['columns']['target'] = ['type' => 'integer', 'nullable' => true];
$copyTarget = $copyBase;
unset($copyTarget['columns']['value']);
$pair = ['table' => 'records', 'from' => 'value', 'to' => 'target', 'conversion' => 'decimalStringToInteger'];
$copy = ['kind' => 'copyColumn', ...$pair, 'where' => 'targetIsNull'];
$verifyCopy = ['kind' => 'verifyColumnCopy', ...$pair];
$drop = ['kind' => 'dropColumn', 'table' => 'records', 'column' => 'value'];
$reject(
    fn () => SchemaPlanner::buildMigrationOperations(
        $schema(
            $copyBase
        ),
        $schema(
            $copyTarget
        ),
        $json(
            [
                'operations' => [
                    $copy,
                    $drop
                ]
            ]
        )
    )
);
$verify(
    count(
        SchemaPlanner::buildMigrationOperations(
            $schema(
                $copyBase
            ),
            $schema(
                $copyTarget
            ),
            $json(
                [
                    'operations' => [
                        $copy,
                        $verifyCopy,
                        $drop
                    ]
                ]
            )
        )
    ) === 3
);
$reject(
    fn () => SchemaPlanner::buildMigrationOperations(
        $schema(
            $copyBase
        ),
        $schema(
            $copyTarget
        ),
        $json(
            [
                'operations' => [
                    $copy,
                    $verifyCopy,
                    $copy,
                    $drop
                ]
            ]
        )
    )
);

$tables = ['parents' => ['columns' => ['id' => ['type' => 'integer']], 'primaryKey' => ['id']],
    'children' => ['columns' => ['id' => ['type' => 'integer'], 'parent_id' => ['type' => 'integer', 'nullable' => true]],
        'primaryKey' => ['id']]];
$related = $tables;
$related['children']['foreignKeys'] = ['parent_fk' => ['columns' => ['parent_id'],
        'references' => ['table' => 'parents', 'columns' => ['id']], 'onDelete' => 'setNull']];
$oldJson = $json(['tables' => $tables]);
$relatedJson = $json(['tables' => $related]);
$ops = SchemaPlanner::buildSchemaDiffOperations(null, $relatedJson);
$verify(array_column($ops, 'kind') === ['createTable', 'createTable', 'addForeignKey']);
$verify(count(SchemaPlanner::buildMigrationOperations($oldJson, $relatedJson, $json(['operations' => [
                        ['kind' => 'addForeignKey', 'table' => 'children', 'name' => 'parent_fk'],
                    ]]))) === 1);
$verify(count(SchemaPlanner::buildMigrationOperations($relatedJson, $oldJson, $json(['operations' => [
                        ['kind' => 'dropForeignKey', 'table' => 'children', 'name' => 'parent_fk'],
                    ]]))) === 1);
$bad = $related;
unset($bad['parents']);
$reject(fn () => SchemaPlanner::buildMigrationOperations($relatedJson, $json(['tables' => $bad]), $json(['operations' => [
                    ['kind' => 'dropTable', 'table' => 'parents'],
                ]])));
$bad = $related;
$bad['children']['columns']['parent_id']['nullable'] = false;
$reject(fn () => SchemaPlanner::parseSchemaDefinition($json(['tables' => $bad])));
$bad = $related;
$bad['children']['columns']['parent_id']['bits'] = 64;
$reject(fn () => SchemaPlanner::parseSchemaDefinition($json(['tables' => $bad])));
$before = $base;
$before['columns']['value']['default'] = 'x';
$verify(count(SchemaPlanner::buildMigrationOperations($schema($before), $initial, $json(['operations' => [
                        ['kind' => 'dropDefault', 'table' => 'records', 'column' => 'value'],
                    ]]))) === 1);
$before = $base;
$before['columns']['value']['nullable'] = false;
$verify(count(SchemaPlanner::buildMigrationOperations($schema($before), $initial, $json(['operations' => [
                        ['kind' => 'dropNotNull', 'table' => 'records', 'column' => 'value'],
                    ]]))) === 1);
$reject(fn () => SchemaPlanner::buildMigrationOperations($initial, $initial, $json(['operations' => [
                    ['kind' => 'dropNotNull', 'table' => 'records', 'column' => 'id'],
                ]])));

$directory = sys_get_temp_dir() . '/galaxy-migration-common-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
$queue = $directory . '/queue';
mkdir($queue, 0700);
$targetFile = $directory . '/target.json';
file_put_contents($targetFile, $initial);
$migrator = new MemoryMigrator($queue, $targetFile);
$verify($migrator instanceof GDBMigratorInterface);
$verify($migrator->getMigrationQueueStatus()['pending'] === []);
$verify($migrator->buildNextMigrationPlan()['sql'] === ['createTable']);
$verify(str_contains($migrator->generatePhpSchema(), 'DataType::INTEGER'));
$path = $migrator->createMigration('initial');
$verify(MigrationFiles::list($queue) === [$path]);
$verify(count($migrator->getMigrationQueueStatus()['pending']) === 1);
$verify(count($migrator->executeMigrations()) === 1);
$reject(fn () => $migrator->createMigration('no_change'));
$reject(fn () => (new MemoryMigrator())->getMigrationQueueStatus());
$reject(fn () => (new MemoryMigrator($queue))->generatePhpSchema());
foreach (['20260230T000000Z_bad.json', 'bad.json', '20260101T000000Z_../bad.json', '00000101T000000Z_bad.json'] as $bad) {
    $reject(fn () => MigrationFiles::parseTimestamp($bad));
}
$reject(fn () => MigrationFiles::create($queue, '../bad', '{}'));
$reject(fn () => MigrationFiles::list($directory . '/missing'));
$invalid = $directory . '/invalid';
mkdir($invalid, 0700);
file_put_contents($invalid . '/20260101T000000Z_first.json', '{}');
file_put_contents($invalid . '/20260101T000000Z_second.json', '{}');
$reject(fn () => MigrationFiles::list($invalid));
$reject(fn () => (new MemoryMigrator($invalid))->getMigrationQueueStatus());
$verify(!class_exists('Galaxy\\DB\\TableSchema', false) && !class_exists('App\\GApp', false));
echo 'PASS common standalone: ', $checks, ' checks, no database/dependencies; fixtures retained at ', $directory, PHP_EOL;
