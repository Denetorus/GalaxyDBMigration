<?php
declare(strict_types=1);

namespace Galaxy\DBMigration;

use InvalidArgumentException;

final class SchemaPlanner
{

    private const TYPE_FIELDS = ['type' => true, 'bits' => true, 'length' => true];
    private const TYPES = ['integer', 'string', 'binary', 'json', 'boolean', 'localDateTime', 'instant'];

    private const NAMED_OPERATIONS = [
        'dropIndex' => 'indexes', 'createIndex' => 'indexes',
        'dropUniqueKey' => 'uniqueKeys', 'addUniqueKey' => 'uniqueKeys',
        'dropForeignKey' => 'foreignKeys', 'addForeignKey' => 'foreignKeys',
        'dropCheck' => 'checks', 'addCheck' => 'checks',
    ];

    public static function parseSchemaDefinition(string $config): array
    {

        $schema = json_decode($config, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array(
                $schema
            )
            || array_diff(
                array_keys(
                    $schema
                ),
                [
                    'tables',
                    'templates'
                ]
            )
            || !is_array(
                $schema[
                    'tables'
                ] ?? null
            )) {
            throw new InvalidArgumentException('Expected a tables map.');
        }
        self::validateCheckListShapes($config);
        $schema['tables'] = self::buildTableDefinitionsFromTemplates($schema);
        foreach ($schema['tables'] as $name => $table) {

            self::validateSchemaIdentifier($name);
            if (!is_array(
                    $table
                )
                || array_diff(
                    array_keys(
                        $table
                    ),
                    [
                        'columns',
                        'primaryKey',
                        'indexes',
                        'uniqueKeys',
                        'foreignKeys',
                        'checks'
                    ]
                )
                || empty($table['columns']) || !is_array($table['columns'])) {
                throw new InvalidArgumentException('Invalid table definition.');
            }
            foreach ($table['columns'] as $column => $options) {
                self::validateSchemaIdentifier($column);
                $schema['tables'][$name]['columns'][$column] = self::parseColumnDefinition($options);
            }

            self::validateColumnList($table['primaryKey'] ?? [], $table['columns'], true);
            foreach ($table['primaryKey'] ?? [] as $key) {
                if (($table['columns'][$key]['nullable'] ?? false) === true) {
                    throw new InvalidArgumentException('Primary key cannot be nullable.');
                }
            }
            if (!is_array($table['indexes'] ?? [])) {
                throw new InvalidArgumentException('Invalid indexes.');
            }
            foreach (['indexes', 'uniqueKeys', 'foreignKeys', 'checks'] as $group) {

                if (!isset($table[$group])) {
                    continue;
                }
                $expanded = [];
                foreach ($table[$group] as $pattern => $definition) {

                    $key = str_replace('{table}', $name, (string) $pattern);
                    self::validateSchemaIdentifier($key);
                    if (array_key_exists($key, $expanded)) {
                        throw new InvalidArgumentException('Duplicate expanded name in ' . $name . '.' . $group . ': ' . $key);
                    }
                    $expanded[$key] = $definition;

                }
                $table[$group] = $expanded;
                $schema['tables'][$name][$group] = $expanded;

            }

            foreach ($table['indexes'] ?? [] as $index => $columns) {
                self::validateSchemaIdentifier($index);
                self::validateColumnList($columns, $table['columns']);
            }

        }
        return self::validateTableConstraints($schema['tables']);

    }

    private static function validateCheckListShapes(string $config): void
    {

        // Associative decoding treats {"0":"x"} and ["x"] alike.
        $schema = json_decode($config, false, 64, JSON_THROW_ON_ERROR);
        foreach ([$schema->tables ?? [], $schema->templates ?? []] as $definitions) {

            foreach ((array) $definitions as $table) {
                foreach ((array) ($table->checks ?? []) as $check) {
                    if (($check->operator ?? null) === 'in' && !is_array($check->value ?? null)) {
                        throw new InvalidArgumentException('CHECK IN requires a nonempty list of typed literals.');
                    }
                }
            }

        }

    }


    private static function buildTableDefinitionsFromTemplates(array $schema): array
    {

        $templates = array_key_exists('templates', $schema) ? $schema['templates'] : [];
        if (!is_array($templates)) {
            throw new InvalidArgumentException('Expected a templates map.');
        }
        $resolved = [];
        $active = [];
        $resolve = static function (string $name) use ($templates, &$resolved, &$active, &$resolve): array {

            if (isset($resolved[$name])) {
                return $resolved[$name];
            }
            $chain = implode(' -> ', [...array_keys($active), $name]);
            if (!array_key_exists($name, $templates)) {
                throw new InvalidArgumentException('Unknown template: ' . $chain);
            }
            if (isset($active[$name])) {
                throw new InvalidArgumentException('Template cycle: ' . $chain);
            }
            $active[$name] = true;
            $fragment = self::validateSchemaFragment($templates[$name]);
            $parent = self::removeParentTemplateReference($fragment);
            $resolved[$name] = self::buildExtendedSchemaFragment($parent === null ? [] : $resolve($parent), $fragment, $name);
            unset($active[$name]);
            return $resolved[$name];

        };

        foreach (array_keys($templates) as $name) {
            if (!is_string($name) || !preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/D', $name)) {
                throw new InvalidArgumentException('Invalid template name.');
            }
            $resolve($name);
        }
        $tables = [];
        foreach ($schema['tables'] as $name => $table) {

            $fragment = self::validateSchemaFragment($table);
            $parent = self::removeParentTemplateReference($fragment);
            $tables[
                $name
            ] = self::buildExtendedSchemaFragment(
                $parent === null ? [] : $resolve(
                    $parent
                ),
                $fragment,
                (string) $name
            );

        }
        return $tables;

    }

    private static function validateSchemaFragment(mixed $fragment): array
    {
        if (!is_array($fragment) || array_diff(array_keys($fragment),
                ['template', 'columns', 'primaryKey', 'indexes', 'uniqueKeys', 'foreignKeys', 'checks'])) {
            throw new InvalidArgumentException('Invalid table or template definition.');
        }
        return $fragment;
    }

    private static function removeParentTemplateReference(array &$fragment): ?string
    {

        if (!array_key_exists('template', $fragment)) {
            return null;
        }
        $name = $fragment['template'];
        unset($fragment['template']);
        if (!is_string($name) || $name === '') {
            throw new InvalidArgumentException('Expected exactly one template name.');
        }
        return $name;

    }

    private static function buildExtendedSchemaFragment(array $base, array $fragment, string $name): array
    {

        foreach ($fragment as $group => $value) {

            if (!is_array($value)) {
                throw new InvalidArgumentException('Expected an array for ' . $name . '.' . $group);
            }
            if ($group === 'primaryKey') {
                if (array_key_exists($group, $base)) {
                    throw new InvalidArgumentException('Inherited primary key cannot be redefined in ' . $name);
                }
                $base[$group] = $value;
                continue;
            }
            $inherited = $base[$group] ?? [];
            $duplicates = array_intersect_key($inherited, $value);
            if ($duplicates !== []) {
                throw new InvalidArgumentException('Inherited member cannot be redefined: '
                    . $name . '.' . $group . '.' . array_key_first($duplicates));
            }
            $base[$group] = $inherited + $value;

        }
        return $base;

    }


    public static function buildSchemaDiffOperations(?string $previous, string $next): array
    {

        $old = $previous === null ? [] : self::parseSchemaDefinition($previous);
        $new = self::parseSchemaDefinition($next);
        $operations = [];
        if (array_diff_key($old, $new)) {
            throw new InvalidArgumentException('Table removal requires an explicit migration.');
        }

        foreach ($new as $name => $table) {

            $before = $old[$name] ?? null;
            $keys = $table['primaryKey'] ?? [];
            $indexes = $table['indexes'] ?? [];
            if ($before === null) {
                $operations[] = ['kind' => 'createTable', 'table' => $name,
                    'columns' => $table['columns'], 'primaryKey' => $keys];
            } else {

                if (($before['primaryKey'] ?? []) !== $keys) {
                    throw new InvalidArgumentException(
                        'Primary key composition of an existing table cannot be changed: ' . $name
                    );
                }
                if (array_diff_key($before['columns'], $table['columns'])) {
                    throw new InvalidArgumentException('Column removal requires an explicit migration.');
                }
                foreach ($table['columns'] as $column => $options) {

                    if (isset($before['columns'][$column])) {
                        if ($before['columns'][$column] !== $options) {
                            throw new InvalidArgumentException('Column change requires an explicit migration.');
                        }
                        continue;
                    }
                    $operations[] = ['kind' => 'addColumn', 'table' => $name, 'name' => $column, 'options' => $options];

                }

            }

            foreach ($before['indexes'] ?? [] as $index => $columns) {
                if (($indexes[$index] ?? null) !== $columns) {
                    throw new InvalidArgumentException('Index removal or change requires an explicit migration.');
                }
            }
            foreach (array_diff_key($indexes, $before['indexes'] ?? []) as $index => $columns) {
                $operations[] = ['kind' => 'createIndex', 'table' => $name, 'name' => $index, 'columns' => $columns];
            }

        }

        foreach ($new as $name => $table) {

            foreach ([
                    'uniqueKeys' => 'addUniqueKey',
                    'foreignKeys' => 'addForeignKey',
                    'checks' => 'addCheck'
                ] as $field => $kind) {

                $before = $old[$name][$field] ?? [];
                $after = $table[$field] ?? [];
                foreach ($before as $key => $definition) {
                    if (($after[$key] ?? null) !== $definition) {
                        throw new InvalidArgumentException('Constraint removal or change requires an explicit migration.');
                    }
                }
                foreach (array_diff_key($after, $before) as $key => $definition) {
                    $constraints[$field][] = ['kind' => $kind, 'table' => $name, 'name' => $key, 'key' => $definition];
                }

            }

        }
        return [
            ...$operations,
            ...($constraints[
                    'uniqueKeys'
                ] ?? []),
            ...($constraints[
                    'foreignKeys'
                ] ?? []),
            ...($constraints[
                    'checks'
                ] ?? [])
        ];

    }


    public static function buildMigrationOperations(string $previous, string $next, string $migration): array
    {

        $tables = self::parseSchemaDefinition($previous);
        $desired = self::parseSchemaDefinition($next);
        $spec = json_decode($migration, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($spec) || array_keys($spec) !== ['operations'] || !is_array($spec['operations'])
            || !array_is_list($spec['operations']) || $spec['operations'] === []) {
            throw new InvalidArgumentException('Expected a nonempty operations list.');
        }
        $result = [];
        foreach ($spec['operations'] as $operation) {

            $kind = is_array($operation) ? ($operation['kind'] ?? null) : null;
            $fields = match ($kind) {

                'renameTable' => ['from', 'to'],
                'copyColumn' => ['table', 'from', 'to', 'conversion', 'where'],
                'verifyColumnCopy' => ['table', 'from', 'to', 'conversion'],
                'renameColumn', 'renameIndex', 'renameConstraint' => ['table', 'from', 'to'],
                'addColumn' => ['table', 'column', 'definition'],
                'backfillColumn' => ['table', 'column', 'value', 'where'],
                'setNotNull', 'dropNotNull', 'dropDefault' => ['table', 'column'],
                'setDefault' => ['table', 'column', 'value'],
                'alterColumnLength' => ['table', 'column', 'to'],
                'alterColumnType' => ['table', 'column', 'to', 'conversion'],
                'dropColumn' => ['table', 'column'],
                'dropTable' => ['table'],
                'dropIndex', 'createIndex', 'dropUniqueKey', 'addUniqueKey',
                'dropForeignKey', 'addForeignKey', 'dropCheck', 'addCheck' => [
                    'table',
                    'name'
                ],
                default => throw new InvalidArgumentException('Unsupported migration operation.'),

            };
            if (count($operation) !== count($fields) + 1 || array_diff($fields, array_keys($operation))) {
                throw new InvalidArgumentException('Unexpected migration operation fields.');
            }
            $name = self::validateSchemaIdentifier($operation['table'] ?? $operation['from']);
            if (!isset($tables[$name])) {
                throw new InvalidArgumentException('Unknown migration table: ' . $name);
            }
            $table = &$tables[$name];
            if ($kind === 'renameTable') {

                $to = self::validateSchemaIdentifier($operation['to']);
                if (isset($tables[$to])) {
                    throw new InvalidArgumentException('Table name already exists.');
                }
                $result[] = ['kind' => $kind, 'from' => $name, 'to' => $to,
                    'primaryKey' => ($table['primaryKey'] ?? []) !== []];
                $tables[$to] = $table;
                unset($table, $tables[$name]);
                self::updateForeignKeyReferences($tables, $name, $to);
                continue;

            }
            if ($kind === 'renameIndex' || $kind === 'renameConstraint') {

                $from = self::validateSchemaIdentifier($operation['from']);
                $to = self::validateSchemaIdentifier($operation['to']);
                $groups = $kind === 'renameIndex' ? ['indexes'] : ['uniqueKeys', 'foreignKeys', 'checks'];
                $group = null;
                foreach ($groups as $candidate) {
                    if (isset($table[$candidate][$from])) {
                        $group = $candidate;
                        break;
                    }
                }
                if ($group === null) {
                    throw new InvalidArgumentException('Unknown renameable object: ' . $name . '.' . $from);
                }
                if (isset($table[$group][$to])) {
                    throw new InvalidArgumentException('Rename target already exists: ' . $name . '.' . $to);
                }
                $table[$group][$to] = $table[$group][$from];
                unset($table[$group][$from]);
                self::validateTableConstraints($tables);
                $result[] = ['kind' => $kind, 'table' => $name, 'from' => $from, 'to' => $to];
                unset($table);
                continue;

            }


            if (isset(self::NAMED_OPERATIONS[$kind])) {

                $group = self::NAMED_OPERATIONS[$kind];
                $key = self::validateSchemaIdentifier($operation['name']);
                if (str_starts_with($kind, 'drop')) {

                    if (!isset($table[$group][$key])) {
                        throw new InvalidArgumentException('Unknown index or constraint: ' . $name . '.' . $key);
                    }
                    if ($kind === 'dropUniqueKey') {
                        self::validateUniqueKeyRemoval($tables, $name, $table[$group][$key]);
                    }
                    unset($table[$group][$key]);
                    $result[] = ['kind' => $kind, 'table' => $name, 'name' => $key];

                } else {

                    $definition = $desired[$name][$group][$key] ?? null;
                    if ($definition === null || isset($table[$group][$key])) {
                        throw new InvalidArgumentException('Expected a new index or constraint from the target schema.');
                    }
                    $table[$group][$key] = $definition;
                    if ($kind === 'createIndex' || $kind === 'addUniqueKey') {
                        self::validateColumnList($definition, $table['columns']);
                    }
                    self::validateTableConstraints($tables);
                    $result[] = ['kind' => $kind, 'table' => $name, 'name' => $key,
                        ($kind === 'createIndex' ? 'columns' : 'key') => $definition];

                }
                unset($table);
                continue;

            }


            if ($kind === 'dropTable') {

                foreach ($tables as $other => $definition) {
                    foreach ($definition['foreignKeys'] ?? [] as $key => $foreign) {
                        if ($other !== $name && $foreign['references']['table'] === $name) {
                            throw new InvalidArgumentException('Table is referenced by ' . $other . '.' . $key);
                        }
                    }
                }
                unset($table, $tables[$name]);
                $result[] = ['kind' => $kind, 'table' => $name];
                continue;

            }

            if ($kind === 'copyColumn' || $kind === 'verifyColumnCopy') {

                $from = self::validateSchemaIdentifier($operation['from']);
                $to = self::validateSchemaIdentifier($operation['to']);
                $source = $table['columns'][$from] ?? [];
                $target = $table['columns'][$to] ?? [];
                if (($source['type'] ?? null) !== 'string' || ($target['type'] ?? null) !== 'integer'
                    || $operation['conversion'] !== 'decimalStringToInteger'
                    || ($kind === 'copyColumn' && (($operation['where'] ?? null) !== 'targetIsNull'
                            || !$target['nullable'] || isset($target['generated'])))) {
                    throw new InvalidArgumentException('Invalid column copy or conversion.');
                }
                $result[] = ['kind' => $kind, 'table' => $name, 'column' => $from,
                    'to' => $to, 'bits' => $target['bits']];
                unset($table);
                continue;

            }


            $column = self::validateSchemaIdentifier($operation['column'] ?? $operation['from']);
            if ($kind === 'addColumn') {

                if (isset($table['columns'][$column])) {
                    throw new InvalidArgumentException('Column already exists.');
                }
                $definition = self::parseColumnDefinition($operation['definition']);
                if (!$definition['nullable'] || isset($definition['default'])) {
                    throw new InvalidArgumentException('Explicit addColumn requires a nullable column without a default.');
                }
                $table['columns'][$column] = $definition;
                $result[] = ['kind' => $kind, 'table' => $name, 'column' => $column, 'definition' => $definition];
                unset($table);
                continue;

            }

            if (!isset($table['columns'][$column])) {
                throw new InvalidArgumentException('Unknown migration column: ' . $column);
            }
            if ($kind === 'backfillColumn') {

                $definition = $table['columns'][$column];
                $value = $operation['value'];
                if (!$definition['nullable'] || $operation['where'] !== 'isNull'
                    || !in_array($definition['type'], ['integer', 'string', 'boolean'], true)
                    || $value === null) {
                    throw new InvalidArgumentException('Backfill requires a typed literal and a nullable column with isNull.');
                }
                self::parseColumnDefinition(array_replace($definition, ['default' => $value]));
                $result[] = ['kind' => $kind, 'table' => $name, 'column' => $column,
                    'value' => $value, 'where' => 'isNull'];

            } elseif ($kind === 'setDefault' || $kind === 'dropDefault') {

                $definition = $table['columns'][$column];
                if (isset($definition['generated'])) {
                    throw new InvalidArgumentException('A generated column cannot change its default.');
                }
                if ($kind === 'setDefault') {
                    if ($operation['value'] === null) {
                        throw new InvalidArgumentException('Use dropDefault to remove a default.');
                    }
                    $definition = self::parseColumnDefinition(array_replace($definition, ['default' => $operation['value']]));
                    $result[] = ['kind' => $kind, 'table' => $name, 'column' => $column, 'value' => $definition['default']];
                } else {
                    if (!isset($definition['default'])) {
                        throw new InvalidArgumentException('Column has no explicit default.');
                    }
                    unset($definition['default']);
                    $result[] = ['kind' => $kind, 'table' => $name, 'column' => $column];
                }
                $table['columns'][$column] = $definition;

            } elseif ($kind === 'dropNotNull') {

                $definition = $table['columns'][$column];
                if ($definition['nullable'] || isset($definition['generated'])
                    || in_array($column, $table['primaryKey'] ?? [], true)) {
                    throw new InvalidArgumentException('Expected a required column outside the primary key and sequence.');
                }
                $table['columns'][$column]['nullable'] = true;
                $result[] = ['kind' => $kind, 'table' => $name, 'column' => $column];

            } elseif ($kind === 'setNotNull') {
                if (!$table['columns'][$column]['nullable']) {
                    throw new InvalidArgumentException('Column is already NOT NULL.');
                }
                $table['columns'][$column]['nullable'] = false;
                $result[] = ['kind' => $kind, 'table' => $name, 'column' => $column];
            } elseif ($kind === 'renameColumn') {

                $to = self::validateSchemaIdentifier($operation['to']);
                if (isset($table['columns'][$to])) {
                    throw new InvalidArgumentException('Column name already exists.');
                }
                $table['columns'][$to] = $table['columns'][$column];
                unset($table['columns'][$column]);
                self::renameLocalColumnReferences($table, $column, $to);
                self::updateForeignKeyReferences($tables, $name, $name, $column, $to);
                $result[] = ['kind' => $kind, 'table' => $name, 'from' => $column, 'to' => $to];

            } elseif ($kind === 'alterColumnLength') {

                $before = $table['columns'][$column];
                $length = $operation['to'];
                if ($before['type'] !== 'string' || !is_int($length) || $length < 1
                    || ($before['length'] ?? null) === $length) {
                    throw new InvalidArgumentException('Expected a different positive string length.');
                }
                $table['columns'][$column] = self::parseColumnDefinition(array_replace($before, ['length' => $length]));
                $result[] = ['kind' => $kind, 'table' => $name, 'column' => $column, 'length' => $length,
                    'checkLength' => !isset($before['length']) || $before['length'] > $length];

            } elseif ($kind === 'alterColumnType' && $operation['conversion'] === 'decimalStringToInteger') {

                if (in_array($column, $table['primaryKey'] ?? [], true)) {
                    throw new InvalidArgumentException('Primary key values cannot be converted from strings.');
                }
                $before = $table['columns'][$column];
                $to = $operation['to'];
                if ($before['type'] !== 'string' || isset($before['default']) || !is_array($to) || count($to) !== 2
                    || ($to['type'] ?? null) !== 'integer' || !in_array($to['bits'] ?? null, [16, 32, 64], true)) {
                    throw new InvalidArgumentException('Expected a string without a default and an integer target.');
                }
                $table['columns'][$column] = self::parseColumnDefinition([...$to, 'nullable' => $before['nullable']]);
                $result[] = ['kind' => 'convertDecimalString', 'table' => $name, 'column' => $column, 'bits' => $to['bits']];

            } elseif ($kind === 'alterColumnType') {

                $to = $operation['to'];
                $before = $table['columns'][$column];
                if ($operation['conversion'] !== 'widenInteger' || !is_array($to) || count($to) !== 2
                    || ($to['type'] ?? null) !== 'integer' || !in_array($to['bits'] ?? null, [32, 64], true)
                    || $before['type'] !== 'integer' || $before['bits'] >= $to['bits']) {
                    throw new InvalidArgumentException('Only widening an integer is supported.');
                }
                $table['columns'][$column]['bits'] = $to['bits'];
                $result[] = ['kind' => $kind, 'table' => $name, 'column' => $column, 'bits' => $to['bits'],
                    'generated' => isset($before['generated'])];

            } else {
                self::validateColumnRemoval($tables, $name, $column);
                unset($table['columns'][$column]);
                $result[] = ['kind' => $kind, 'table' => $name, 'column' => $column];
            }
            unset($table);

        }
        self::validateCopyVerificationSteps($result);
        $simulated = json_encode(['tables' => $tables], JSON_THROW_ON_ERROR);
        if (self::buildSchemaDiffOperations(
                $simulated,
                $next
            ) !== []
            || self::buildSchemaDiffOperations(
                $next,
                $simulated
            ) !== []) {
            throw new InvalidArgumentException('Explicit operations do not produce the requested schema.');
        }
        return $result;

    }

    private static function validateCopyVerificationSteps(array $operations): void
    {

        $copies = [];
        foreach ($operations as $step) {

            $kind = $step['kind'];
            foreach ($copies as &$copy) {

                if ($kind === 'renameTable' && $copy['table'] === $step['from']) {
                    $copy['table'] = $step['to'];
                    continue;
                }
                if (($step['table'] ?? null) !== $copy['table']) {
                    continue;
                }
                if ($kind === 'renameColumn') {
                    foreach (['column', 'to'] as $field) {
                        if ($copy[$field] === $step['from']) {
                            $copy[$field] = $step['to'];
                        }
                    }
                } elseif ($kind === 'verifyColumnCopy' && $copy['column'] === $step['column']
                    && $copy['to'] === $step['to'] && $copy['bits'] === $step['bits']) {
                    $copy['verified'] = true;
                } elseif ($kind === 'dropTable' || ($kind === 'dropColumn' && $copy['column'] === $step['column'])) {
                    if (!$copy['verified']) {
                        throw new InvalidArgumentException('Copy must be verified before removing '
                            . $copy['table'] . '.' . $copy['column'] . ' (target: ' . $copy['to'] . ').');
                    }
                    $copy['removed'] = true;
                } else {

                    $written = match ($kind) {
                        'copyColumn' => $step['to'],
                        'backfillColumn', 'convertDecimalString', 'alterColumnType', 'alterColumnLength', 'dropColumn'
                        => $step['column'],
                        default => null,
                    };
                    if ($written === $copy['column'] || $written === $copy['to']) {
                        $copy['verified'] = false;
                    }

                }

            }
            unset($copy);
            if ($kind === 'dropColumn' || $kind === 'dropTable') {
                $copies = array_values(array_filter($copies, static fn (array $copy): bool => !isset($copy['removed'])));
            }
            if ($kind === 'copyColumn') {
                $copies[] = $step + ['verified' => false];
            }

        }

    }


    private static function renameLocalColumnReferences(array &$table, string $from, string $to): void
    {

        foreach ($table['checks'] ?? [] as $key => $check) {
            if ($check['column'] === $from) {
                $table['checks'][$key]['column'] = $to;
            }
        }
        $rename = static fn (array $columns): array => self::renameColumnInList($columns, $from, $to);
        if (isset($table['primaryKey'])) {
            $table['primaryKey'] = $rename($table['primaryKey']);
        }
        foreach (['indexes', 'uniqueKeys'] as $group) {
            foreach ($table[$group] ?? [] as $key => $columns) {
                $table[$group][$key] = $rename($columns);
            }
        }
        foreach ($table['foreignKeys'] ?? [] as $key => $foreign) {
            $table['foreignKeys'][$key]['columns'] = $rename($foreign['columns']);
        }

    }

    private static function updateForeignKeyReferences(
        array &$tables,
        string $from,
        string $to,
        ?string $column = null,
        ?string $newColumn = null,
    ): void {

        foreach ($tables as &$table) {

            foreach ($table['foreignKeys'] ?? [] as $key => $foreign) {

                if ($foreign['references']['table'] !== $from) {
                    continue;
                }
                $table['foreignKeys'][$key]['references']['table'] = $to;
                if ($column !== null) {
                    $table['foreignKeys'][$key]['references']['columns'] = self::renameColumnInList(
                        $foreign['references']['columns'], $column, $newColumn,
                    );
                }

            }

        }

    }

    private static function renameColumnInList(array $columns, string $from, string $to): array
    {
        return array_map(static fn (string $name): string => $name === $from ? $to : $name, $columns);
    }

    private static function validateUniqueKeyRemoval(array $tables, string $table, array $columns): void
    {

        foreach ($tables as $name => $definition) {
            foreach ($definition['foreignKeys'] ?? [] as $key => $foreign) {
                if ($foreign['references']['table'] === $table && $foreign['references']['columns'] === $columns) {
                    throw new InvalidArgumentException('Unique key is referenced by ' . $name . '.' . $key);
                }
            }
        }

    }


    private static function validateColumnRemoval(array $tables, string $name, string $column): void
    {

        $table = $tables[$name];
        $dependencies = ['primaryKey' => $table['primaryKey'] ?? [], ...($table['indexes'] ?? []),
            ...($table['uniqueKeys'] ?? [])];
        foreach ($table['foreignKeys'] ?? [] as $key => $foreign) {
            $dependencies[$key] = $foreign['columns'];
        }
        foreach ($table['checks'] ?? [] as $key => $check) {
            $dependencies[$key] = [$check['column']];
        }
        foreach ($dependencies as $key => $columns) {
            if (in_array($column, $columns, true)) {
                throw new InvalidArgumentException('Column belongs to ' . $name . '.' . $key);
            }
        }
        foreach ($tables as $other => $definition) {

            foreach ($definition['foreignKeys'] ?? [] as $key => $foreign) {
                if ($foreign['references']['table'] === $name
                    && in_array($column, $foreign['references']['columns'], true)) {
                    throw new InvalidArgumentException('Column is referenced by ' . $other . '.' . $key);
                }
            }

        }

    }


    private static function validateTableConstraints(array $tables): array
    {

        foreach ($tables as $name => &$table) {

            foreach (['uniqueKeys', 'foreignKeys', 'checks'] as $field) {
                if (!is_array($table[$field] ?? [])) {
                    throw new InvalidArgumentException('Expected a constraint map.');
                }
            }
            $names = array_keys($table['indexes'] ?? []);
            if (($table['primaryKey'] ?? []) !== []) {
                $names[] = $name . '_pkey';
            }
            foreach ($table['uniqueKeys'] ?? [] as $key => $columns) {
                self::validateSchemaIdentifier($key);
                self::validateColumnList($columns, $table['columns']);
                $names[] = $key;
            }
            foreach ($table['foreignKeys'] ?? [] as $key => $foreign) {

                self::validateSchemaIdentifier($key);
                $names[] = $key;
                if (!is_array($foreign) || array_diff(array_keys($foreign), ['columns', 'references', 'onDelete'])
                    || !is_array($reference = $foreign['references'] ?? null)
                    || array_diff(array_keys($reference), ['table', 'columns'])
                    || !is_string($reference['table'] ?? null) || !isset($tables[$reference['table']])) {
                    throw new InvalidArgumentException('Invalid foreign key reference.');
                }
                $target = $tables[$reference['table']];
                $local = $foreign['columns'] ?? null;
                $remote = $reference['columns'] ?? null;
                self::validateColumnList($local, $table['columns']);
                self::validateColumnList($remote, $target['columns']);
                $action = $foreign['onDelete'] ?? 'restrict';
                if (count($local) !== count($remote) || !in_array($action, ['restrict', 'setNull'], true)
                    || ($remote !== ($target['primaryKey'] ?? [])
                        && !in_array($remote, $target['uniqueKeys'] ?? [], true))) {
                    throw new InvalidArgumentException('Foreign key must match a primary or unique key.');
                }
                foreach ($local as $position => $column) {

                    $left = $table['columns'][$column];
                    $right = $target['columns'][$remote[$position]];
                    if ($left['type'] === 'json' || array_intersect_key($left, self::TYPE_FIELDS)
                        !== array_intersect_key($right, self::TYPE_FIELDS)
                        || ($action === 'setNull' && !$left['nullable'])) {
                        throw new InvalidArgumentException('Incompatible foreign key columns or nullability.');
                    }

                }
                $table['foreignKeys'][$key] = ['columns' => $local,
                    'references' => ['table' => $reference['table'], 'columns' => $remote], 'onDelete' => $action];

            }
            foreach ($table['checks'] ?? [] as $key => $check) {

                $names[] = $key;
                if (!is_array($check) || array_diff(array_keys($check), ['column', 'operator', 'value'])
                    || !is_string($check['column'] ?? null) || !isset($table['columns'][$check['column']])) {
                    throw new InvalidArgumentException('Invalid CHECK column or definition.');
                }
                $operator = $check['operator'] ?? null;
                $normalized = ['column' => $check['column'], 'operator' => $operator];
                if (in_array($operator, ['isNull', 'isNotNull'], true)) {
                    if (array_key_exists('value', $check)) {
                        throw new InvalidArgumentException('A NULL predicate takes no value.');
                    }
                } else {

                    $column = $table['columns'][$check['column']];
                    $value = $check['value'] ?? null;
                    if (!in_array($operator, ['=', '!=', '<', '<=', '>', '>=', 'in'], true) || $value === null
                        || !in_array($column['type'], ['integer', 'boolean', 'string'], true)) {
                        throw new InvalidArgumentException('CHECK requires a supported comparison with a typed literal.');
                    }
                    if ($operator === 'in' && (!is_array($value) || !array_is_list($value) || $value === [])) {
                        throw new InvalidArgumentException('CHECK IN requires a nonempty list of typed literals.');
                    }
                    unset($column['generated'], $column['length']);
                    foreach ($operator === 'in' ? $value : [$value] as $literal) {
                        if ($literal === null) {
                            throw new InvalidArgumentException('CHECK comparison literals cannot be null.');
                        }
                        self::parseColumnDefinition(array_replace($column, ['default' => $literal]));
                    }
                    $normalized['value'] = $value;

                }
                $table['checks'][$key] = $normalized;

            }


            if (count($names) !== count(array_unique($names))) {
                throw new InvalidArgumentException('Duplicate index or constraint name on ' . $name);
            }

        }
        return $tables;

    }


    private static function parseColumnDefinition(mixed $options): array
    {

        if (!is_array($options) || !is_string($options['type'] ?? null)
            || array_diff(array_keys($options), ['type', 'nullable', 'default', 'bits', 'length', 'generated'])
            || !is_bool($options['nullable'] ?? false)) {
            throw new InvalidArgumentException('Invalid column definition.');
        }
        $aliases = [
            'serial' => ['type' => 'integer', 'bits' => 32, 'generated' => 'sequence'],
            'text' => ['type' => 'string'],
            'varchar50' => ['type' => 'string', 'length' => 50],
            'bytea' => ['type' => 'binary'],
            'timestamp' => ['type' => 'localDateTime'],
            'timestamptz' => ['type' => 'instant'],
        ];
        $alias = $aliases[$options['type']] ?? null;
        if ($alias !== null) {

            if (array_intersect(array_keys($options), ['bits', 'length', 'generated'])) {
                throw new InvalidArgumentException('Legacy types cannot carry type parameters.');
            }
            if ($options['type'] === 'timestamptz' && ($options['default'] ?? null) === 'now') {
                $options['default'] = ['expression' => 'now'];
            }
            $options = array_replace($options, $alias);

        }

        $type = $options['type'];
        $nullable = $options['nullable'] ?? false;
        $out = ['type' => $type, 'nullable' => $nullable];
        if (!in_array($type, self::TYPES, true)
            || ($type !== 'integer' && (array_key_exists('bits', $options) || array_key_exists('generated', $options)))
            || ($type !== 'string' && array_key_exists('length', $options))) {
            throw new InvalidArgumentException('Unsupported type or type parameters.');
        }
        if ($type === 'integer') {

            $bits = array_key_exists('bits', $options) ? $options['bits'] : 32;
            if (!in_array($bits, [16, 32, 64], true)) {
                throw new InvalidArgumentException('Integer bits must be 16, 32 or 64.');
            }
            $out['bits'] = $bits;
            if (array_key_exists('generated', $options)) {
                if ($options['generated'] !== 'sequence' || $nullable || isset($options['default'])) {
                    throw new InvalidArgumentException('A sequence requires a non-null integer without a default.');
                }
                $out['generated'] = 'sequence';
            }

        }
        if (array_key_exists('length', $options)) {
            if (!is_int($options['length']) || $options['length'] <= 0) {
                throw new InvalidArgumentException('String length must be a positive integer.');
            }
            $out['length'] = $options['length'];
        }

        $default = $options['default'] ?? null;
        if ($default !== null) {

            $valid = match ($type) {

                'boolean' => is_bool($default),
                'integer' => is_int($default) && match ($out['bits']) {
                    16 => $default >= -32768 && $default <= 32767,
                    32 => $default >= -2147483648 && $default <= 2147483647,
                    64 => true,
                },
                'string' => is_string($default) && !str_contains($default, "\0")
                && (!isset($out['length']) || preg_match_all('/./us', $default) <= $out['length']),
                'instant' => $default === ['expression' => 'now'],
                default => false,

            };
            if (!$valid) {
                throw new InvalidArgumentException('Unsupported column default.');
            }
            $out['default'] = $default;

        }
        return $out;

    }


    private static function validateColumnList(mixed $list, array $columns, bool $allowEmpty = false): void
    {

        if (!is_array($list) || !array_is_list($list) || (!$allowEmpty && $list === [])) {
            throw new InvalidArgumentException('Expected a list of columns.');
        }
        $seen = [];
        foreach ($list as $name) {
            if (!is_string($name) || !isset($columns[$name]) || isset($seen[$name])) {
                throw new InvalidArgumentException('Unknown or duplicate column.');
            }
            $seen[$name] = true;
        }

    }

    private static function validateSchemaIdentifier(mixed $name): string
    {
        if (!is_string($name) || !preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/D', $name)) {
            throw new InvalidArgumentException('Invalid schema identifier.');
        }
        return $name;
    }

}
