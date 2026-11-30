<?php
declare(strict_types=1);

use Galaxy\DBMigration\SchemaPlanner;

require $argv[1] ?? dirname(__DIR__) . '/vendor/autoload.php';
$schema = json_encode(['tables' => ['records' => ['columns' => [
                    'id' => ['type' => 'integer', 'bits' => 64],
                    'name' => ['type' => 'string', 'length' => 80, 'nullable' => true],
                ], 'primaryKey' => ['id']]]], JSON_THROW_ON_ERROR);
$operations = SchemaPlanner::buildSchemaDiffOperations(null, $schema);
echo json_encode($operations, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
