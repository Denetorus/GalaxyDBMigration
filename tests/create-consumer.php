<?php
declare(strict_types=1);

$directory = $argv[1] ?? throw new InvalidArgumentException('New consumer directory required.');
$package = realpath($argv[2] ?? dirname(__DIR__));
if ($package === false || file_exists($directory)) {
    throw new InvalidArgumentException('Use a new fixture directory and an existing package.');
}
mkdir($directory, 0700, true);
$manifest = ['name' => 'galaxy-check/migration-consumer', 'type' => 'project', 'license' => 'MIT',
    'require' => ['php' => '>=8.4', 'denetorus/galaxy-db-migration' => '^0.1.0'],
    'repositories' => [['type' => 'path', 'url' => str_replace('\\', '/', $package),
            'options' => ['symlink' => false, 'versions' => ['denetorus/galaxy-db-migration' => '0.1.0']]]]];
file_put_contents($directory . '/composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
