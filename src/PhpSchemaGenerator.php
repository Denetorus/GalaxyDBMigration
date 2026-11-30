<?php
declare(strict_types=1);

namespace Galaxy\DBMigration;

final class PhpSchemaGenerator
{

    public static function generate(string $config): string
    {

        $types = [
            'integer' => 'INTEGER', 'string' => 'STRING', 'binary' => 'BINARY', 'json' => 'JSON',
            'boolean' => 'BOOLEAN', 'localDateTime' => 'DATETIME', 'instant' => 'DATETIME',
        ];
        $lines = ['<?php', 'declare(strict_types=1);', '', 'use Galaxy\DB\ColumnSchema;', 'use Galaxy\DB\DataType;',
            'use Galaxy\DB\TableSchema;', '', 'return ['];
        foreach (SchemaPlanner::parseSchemaDefinition($config) as $name => $table) {

            $lines[] = '    new TableSchema(' . var_export($name, true) . ', [';
            foreach ($table['columns'] as $column => $options) {
                $type = $options['type'];
                $lines[] = '        new ColumnSchema(' . var_export($column, true) . ', DataType::' . $types[$type] . ',';
                $lines[] = '            nullable: ' . var_export($options['nullable'] ?? false, true)
                . ', generated: ' . var_export(isset($options['generated']), true)
                . ', hasDefault: ' . var_export(isset($options['default']), true) . '),';
            }
            $keys = implode(
                ', ',
                array_map(
                    static fn (string $key): string => var_export(
                        $key,
                        true
                    ),
                    $table[
                        'primaryKey'
                    ] ?? []
                )
            );
            if (($table['uniqueKeys'] ?? []) === []) {
                $lines[] = "    ], [$keys], schema: 'public'),";
            } else {

                $lines[] = "    ], [$keys], uniqueKeys: [";
                foreach ($table['uniqueKeys'] as $key => $columns) {
                    $members = implode(', ', array_map(static fn (string $name): string => var_export($name, true), $columns));
                    $lines[] = '        new \Galaxy\DB\UniqueKey([' . $members . '], ' . var_export($key, true) . '),';
                }
                $lines[] = "    ], schema: 'public'),";

            }

        }
        return implode("\n", [...$lines, '];', '']);

    }

}
