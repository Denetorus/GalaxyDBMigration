<?php
declare(strict_types=1);

namespace Galaxy\DBMigration;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

final class MigrationFiles
{

    /** @return list<string> */
    public static function list(string $directory): array
    {

        if (!is_dir($directory)) {
            throw new InvalidArgumentException('Migration directory does not exist.');
        }
        $entries = scandir($directory);
        if ($entries === false) {
            throw new RuntimeException('Cannot read migration directory.');
        }
        $paths = [];
        foreach ($entries as $name) {

            if (!str_ends_with(strtolower($name), '.json')) {
                continue;
            }
            $time = self::parseTimestamp($name);
            if (isset($paths[$time])) {
                throw new InvalidArgumentException('Duplicate UTC migration timestamp: ' . $time);
            }
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            if (is_link($path) || !is_file($path)) {
                throw new InvalidArgumentException('Expected a regular migration file: ' . $name);
            }
            $paths[$time] = $path;

        }
        ksort($paths, SORT_STRING);
        return array_values($paths);

    }

    public static function parseTimestamp(string $name): string
    {

        if (!preg_match('/\A([0-9]{8}T[0-9]{6}Z)_([^\/]+)\.json\z/D', $name, $parts)) {
            throw new InvalidArgumentException('Invalid migration name: ' . $name);
        }
        self::validateSlug($parts[2]);
        $time = DateTimeImmutable::createFromFormat('!Ymd\THis\Z', $parts[1], new DateTimeZone('UTC'));
        if ($time === false || $time->format('Ymd\THis\Z') !== $parts[1] || str_starts_with($parts[1], '0000')) {
            throw new InvalidArgumentException('Invalid UTC migration timestamp: ' . $name);
        }
        return $parts[1];

    }

    private static function validateSlug(string $slug): void
    {
        if (!preg_match('/\A[a-z0-9][a-z0-9_]{0,79}\z/D', $slug)) {
            throw new InvalidArgumentException('Invalid migration slug: ' . $slug);
        }
    }

    public static function create(string $directory, string $slug, string|Closure $content): string
    {

        self::validateSlug($slug);
        if (!is_dir($directory)) {
            throw new InvalidArgumentException('Migration directory does not exist.');
        }
        $lock = fopen($directory . DIRECTORY_SEPARATOR . '.migration.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open migration directory lock.');
        }
        try {

            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot lock migration directory.');
            }
            $content = $content instanceof Closure ? $content() : $content;
            $paths = self::list($directory);
            $latest = $paths === [] ? '' : self::parseTimestamp(basename($paths[array_key_last($paths)]));
            $now = gmdate('Ymd\THis\Z');
            if ($latest > $now) {
                throw new RuntimeException('Migration timestamp is ahead of the UTC clock.');
            }
            while ($now === $latest) {
                usleep(50_000);
                $now = gmdate('Ymd\THis\Z');
            }
            if ($now < $latest) {
                throw new RuntimeException('The UTC clock moved backwards.');
            }
            $path = $directory . DIRECTORY_SEPARATOR . $now . '_' . $slug . '.json';

            $temporary = tempnam($directory, '.migration-');
            if ($temporary === false) {
                throw new RuntimeException('Cannot create temporary migration file.');
            }
            try {
                if (file_put_contents($temporary, $content) !== strlen($content) || file_exists($path)
                    || !rename($temporary, $path)) {
                    throw new RuntimeException('Cannot write migration file.');
                }
            } finally {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }

        } finally {
            fclose($lock);
        }
        return $path;

    }

}
