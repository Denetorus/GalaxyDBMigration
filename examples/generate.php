<?php
declare(strict_types=1);

use Galaxy\DBMigration\PhpSchemaGenerator;

require $argv[1] ?? dirname(__DIR__) . '/vendor/autoload.php';
$schema = '{"tables":{"records":{"columns":{"id":{"type":"integer"}},"primaryKey":["id"]}}}';
$php = PhpSchemaGenerator::generate($schema);
if (function_exists('token_get_all')) {
    token_get_all($php, TOKEN_PARSE);
}
echo $php;
