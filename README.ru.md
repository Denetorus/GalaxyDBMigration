# GalaxyDBMigration — руководство пользователя

Общий компонент для PHP >= 8.4: проверка JSON-схемы, структурированные операции миграции,
очередь файлов и генерация PHP-метаданных. Проверка схемы и планирование выполняются без подключения к БД. MIT © 2026 Mylnikov Denis. Версия 0.1.0 доступна на [Packagist](https://packagist.org/packages/denetorus/galaxy-db-migration).
English: [README.md](README.md). Решения/причины: [ADR EN](docs/adr/ADR-001-GalaxyDBMigration.md),
[ADR RU](docs/adr/ADR-001-GalaxyDBMigration.ru.md). [ADR по CHECK IN](docs/adr/ADR-002-CHECK-IN.ru.md).

## Первый план без подключения к БД

Допустим, вы хотите завести таблицу `records` с идентификатором и необязательным именем. В проекте с установленным пакетом сохраните это описание в `schema.json` рядом с `vendor/`. Установка описана ниже.

```json
{
  "tables": {
    "records": {
      "columns": {
        "id": {"type": "integer", "bits": 32},
        "name": {"type": "string", "length": 80, "nullable": true}
      },
      "primaryKey": ["id"]
    }
  }
}
```

Сохраните следующий код в `plan.php` и запустите `php plan.php`.

```php
<?php

use Galaxy\DBMigration\SchemaPlanner;

require __DIR__ . '/vendor/autoload.php';

$target = file_get_contents(__DIR__ . '/schema.json');
$operations = SchemaPlanner::buildSchemaDiffOperations(null, $target);
foreach ($operations as $operation) {
    echo $operation['kind'], ' ', $operation['table'], PHP_EOL;
}
```

Результат — `createTable records`. Это операция в плане. Переданный `null` означает, что исходная схема пуста. Чтобы спланировать второе изменение, сохраните первую схему в `previous.json`, добавьте столбец `email` в `schema.json` и передайте содержимое `previous.json` вместо `null`. В результате появится `addColumn records`.

Для повторяющихся полей используйте шаблон таблицы. Например, вынесите `id` и первичный ключ в `templates.baseRecord`, укажите `"template": "baseRecord"` внутри `records` и оставьте в таблице только её собственный столбец `name`. План для пустой исходной схемы по-прежнему создаст таблицу с обоими столбцами.

## Установка и автономная проверка

После выпуска версии 0.2 установите её через `composer require denetorus/galaxy-db-migration:^0.2.0`.
Для проверки локальной копии используйте отдельный Composer-проект:

```text
php tests/create-consumer.php /absolute/new-common-consumer /absolute/GalaxyDBMigration
cd /absolute/new-common-consumer
composer install --no-dev --no-scripts --no-plugins
composer dump-autoload --optimize --strict-psr --no-scripts --no-plugins
composer check-platform-reqs
```

Генератор consumer создаёт внешний path repository symlink=false с fixture-version 0.2.0.
Это проверка локальных файлов, не установка из Packagist и не опубликованный tag. В самом пакете
нет version/repositories/fixture dependencies. Версия пакета определяется тегом выпуска.

## Пример 1: структурированный план без SQL и БД

Из корня компонента:

```text
php examples/plan.php /absolute/new-common-consumer/vendor/autoload.php
```

Автономный examples/plan.php содержит схему records: id — 64-битное целое, name — nullable-строка длиной 80,
загружает только consumer autoload и печатает createTable со столбцами/PK. Не читает конфигурацию
приложения и не открывает БД. Основной вызов:

```php
$operations = SchemaPlanner::buildSchemaDiffOperations(null, $schemaJson);
```

Для последующего перехода передайте исходный JSON первым аргументом. Автоматическая разница
разрешает добавление таблиц/столбцов/индексов/ограничений; удаление или изменение существующего
объекта требует явного плана. Порядок создаёт таблицы перед внешними ключами.

## Пример 2: генерация PHP-описания

```text
php examples/generate.php /absolute/new-common-consumer/vendor/autoload.php
```

Автономный examples/generate.php содержит собственную схему и печатает синтаксически проверенный PHP.
`PhpSchemaGenerator::generate($schemaJson):string` возвращает PHP-код с метаданными столбцов,
первичного и уникальных ключей. Для выполнения сгенерированного файла в окружении пользователя
требуются совместимые классы `Galaxy\DB\TableSchema`, `Galaxy\DB\ColumnSchema`, `Galaxy\DB\DataType`
и `Galaxy\DB\UniqueKey`. Генерация выполняется автономно.

## JSON-схема

Корень: tables map и optional templates map. Таблица: columns map, optional primaryKey list,
indexes map<name,list<column>>, uniqueKeys, foreignKeys, checks. Идентификаторы проверяются;
произвольные SQL-фрагменты не принимаются. Типы: integer bits 16/32/64 (optional generated:sequence),
string (optional positive length), binary,json,boolean,localDateTime,instant. nullable — bool,
по умолчанию false. Default literals поддержаны для integer/string/boolean; instant допускает
{"expression":"now"}. Nullable default:null не является самостоятельным SQL DEFAULT NULL.
Существующая JSON-нормализация serial/text/varchar50/bytea/timestamp/timestamptz сохраняется
как часть формата данных, без обещания старых классов/методов или API aliases.

Шаблон имеет optional template одного родителя; таблица тоже может выбрать template. Наследование
добавляет определения, не переопределяет их. Циклы, неизвестный родитель и overrides отвергаются.
{table} подставляется в имена indexes/uniqueKeys/foreignKeys/checks, затем проверяются collisions.
FK columns/references.table/references.columns должны соответствовать PK/unique target по типам/порядку.
onDelete:restrict или setNull (локальные столбцы nullable). CHECK — один column, typed comparison
=/!=/</<=/>/>= с value либо isNull/isNotNull без value.
Для проверки принадлежности используйте `"operator": "in", "value": ["queued", "running"]`.
Список должен быть непустым. Каждый элемент должен совпадать с типом столбца (integer, boolean или string).
Элементы null запрещены.

## Явные операции

`SchemaPlanner::buildMigrationOperations($baseJson,$targetJson,$operationsJson):array` принимает
{"operations":[...]}. Цель симулируется и проверяется целиком. Поддержаны renameTable,
renameColumn,addColumn,dropColumn,dropTable,createIndex/dropIndex/renameIndex,
addUniqueKey/dropUniqueKey,addForeignKey/dropForeignKey,addCheck/dropCheck/renameConstraint,
setDefault/dropDefault,setNotNull/dropNotNull,alterColumnLength,alterColumnType,
backfillColumn,copyColumn,verifyColumnCopy. Это structured operations, не SQL executor.

Explicit addColumn требует nullable/no default. backfillColumn требует nullable literal и where:isNull.
copyColumn: string→integer с conversion:decimalStringToInteger, where:targetIsNull; перед удалением
источника обязателен verifyColumnCopy той же пары, после последней записи в эту пару.
alterColumnType допускает decimalStringToInteger или widenInteger; изменение состава PK и
string→integer для PK запрещены. Dependencies снимаются до удаления columns/keys. Нет произвольного
USING SQL, cascade, автоматического угадывания rename или обхода несовместимого изменения.

## Файлы и адаптеры

MigrationFiles::list(directory), ::parseTimestamp(filename), ::create(directory,slug,string|Closure).
Имена YYYYMMDDTHHMMSSZ_slug.json с уникальными UTC timestamps; slug lowercase a-z0-9_.
Неизвестные/повторные даты, symlink files и не-regular files отвергаются. create использует lock,
temporary file и rename, не перезаписывает существующий migration. Очередь — доверенный локальный
каталог; это не sandbox произвольных путей, нужна защита от сторонней записи и резервная копия.

Файл: base (предыдущий raw JSON SHA256 либо null), schema (целевой JSON string либо null для
data-only), optional operations/confirmation. Хеши вычисляются по ТОЧНЫМ байтам, не по semantic JSON.
Сохраняйте все применённые файлы неизменными вместе с очередью, включая whitespace.

GDBMigratorInterface и абстрактный GMigrator задают readStoredSchema/readDatabaseSchema,
registerDatabaseSchema,getMigrationQueueStatus,buildNextMigrationPlan,createMigration,
generatePhpSchema,executeMigrations. GMigrator делегирует DB validation/execution конкретному адаптеру;
сам по себе не обеспечивает транзакций/permissions. Настройки конструктора: migrationsDirectory,
targetSchemaFile,baseSchemaFile. Pending queue даёт projected base для следующего файла. Ошибки
формата/неподдерживаемого изменения: InvalidArgumentException/JsonException; I/O — RuntimeException.

## Проверки для разработки

`php tests/standalone.php` без dependencies; `php -n tests/standalone.php` без PDO;
`php tests/standalone.php CONSUMER/vendor/autoload.php` проверяет installed classes без source override.
`php tests/lint.php` и `composer validate --strict`. Тесты оставляют только собственные random temp fixtures.
CI проверяет планировщик и независимый Composer-проект на Ubuntu с PHP 8.4.
`GalaxyDBMigrationPostgres` — пример реализации для конкретной СУБД.
