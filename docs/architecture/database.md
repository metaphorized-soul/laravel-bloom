# Transactional database storage

Use DatabaseStore for named portable filters shared by cooperating applications using the same primary. The default remains MemoryStore. This is database-v1. It does not read file-v1 containers. The logical bit layout is shared.

## Standalone installation

Install Composer dependencies and enable PDO with pdo_sqlite, pdo_mysql or pdo_pgsql. Supply a trusted dedicated primary connection using normal lowercase column names, exception mode, autocommit and supported transaction semantics. No shell access is required at runtime. For SQLite use an existing private writable directory outside the document root.

```php
<?php
require 'vendor/autoload.php';

use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;

$pdo = new PDO('sqlite:/srv/example/private/bloom.sqlite');
$options = new DatabaseStoreOptions(namespace: 'example', tablePrefix: 'bloom_');

// Run once during provisioning, then omit this line.
DatabaseSchema::install($pdo, $options);

$store = new DatabaseStore($pdo, $options);
$name = new FilterName('users');
$filter = $store->getOrCreate($name);
$filter->add('john@example.com');
$possible = $store->open($name)->mightContain('john@example.com');
$store->verify($name);
```

Install once per database and prefix. Multiple namespaces share one schema. Reinstallation raises StorageFailure. Use a new, exclusively owned prefix. Never point a test at application tables. DDL creates guard, filters, a scope index and pages, then inserts the schema marker last. No DROP or implicit upgrade occurs. DDL can auto-commit or leave partial objects, especially on MySQL and MariaDB. Inspect partial installs and provision a clean prefix before cutover. Future incompatible formats require versioned migration or a new prefix and rebuild.

For provisioning, grant table and index creation, foreign-key REFERENCES where needed and access to insert the version marker. Runtime needs SELECT, INSERT, UPDATE and DELETE on package tables, schema visibility, and visibility of the three engines through information_schema on MySQL/MariaDB. No runtime DDL, admin account or scheduler. PostgreSQL requires a trusted schema search path. SQLite needs writable database and journal directories. No connection attributes or server settings are changed by the driver.

## Laravel

Use the existing provider. Explicit published drivers maps must add the database entry in config/bloom.php. Configure the application connection before migrating. Choose an already configured connection name or null for the application default. A dedicated primary is recommended. Laravel's own table prefix is not appended to raw PDO SQL. Use table_prefix explicitly.

```sh
php artisan vendor:publish --tag=bloom-config
php artisan vendor:publish --tag=bloom-migrations
php artisan migrate
php artisan config:cache
```

Inspect the published migration before deployment. It uses bloom.drivers.database.connection and table_prefix and deliberately refuses down. Its own migration transaction is disabled for compatibility with DDL and standalone transaction ownership. For another connection or prefix publish a separately named copy and change that entry reference, or call DatabaseSchema::install once with the matching write PDO and options. A host without CLI can use the standalone provisioning call from a protected deployment tool. Never install from a public request.

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

Bloom::driver('database')->getOrCreate('users')->add('john@example.com');
$possible = Bloom::driver('database')->filter('users')->mightContain('john@example.com');
```

Set BLOOM_DRIVER=database to use the built-in store by default. Its nonempty partial definition inherits defaults. Other configured names need driver database and an explicit namespace. Identical database, prefix and namespace share data. Use a trusted distinct namespace for each tenant. Driver selection is lazy and the built-in implementation name database is reserved. No provider boot migration, Eloquent dependency or read-replica lookup.

## Limits

| Option | Laravel | Default | Valid range |
|---|---|---:|---|
| namespace | namespace | default | 1–128 ASCII letters, digits, underscores or hyphens |
| tablePrefix | table_prefix | bloom_ | 1–40 lowercase letters, digits or underscores, initial letter |
| maxFilterBytes | max_filter_bytes | 8388608 | 1–33554432 |
| maxFilters | max_filters | 1024 | 1–10000 |
| batchSize | batch_size | 512 | 1–4096 |
| transactionAttempts | transaction_attempts | 3 | 1–8 |

Numeric options require actual integers. Capacity is a sizing target. At most 8192 pages per filter. Enforce consistent settings across instances. Count is checked inside the writer transaction per namespace, independent of the payload budget. A batch block holds at most 4096 computed positions and 256 distinct pages. For larger filters the block size is also capped at floor(256 / hash count). Every item remains in one transaction. Before membership work a finite PHP memory limit must leave 4 MiB plus 16 KiB per potentially loaded page above allocator usage. Keep large individual values, total input and result lists bounded. This check is an estimate. Rebuild uses one private BinaryBitSet with its own headroom check. Creation streams zero pages without constructing a full-size image.

See [layout](database-format.md), [locking and failure handling](database-transactions.md) and [deployment](../deployment/environments.md).

## Runtime and retirement

Use 64-bit PHP 8.2 or newer with the matching PDO extension and a dedicated idle primary. All three [SQLite encodings](database-format.md#sqlite-read-limits) passed on real reopened files. Windows regression runs covered SQLite 3.39.2, 3.40.0 and 3.49.2, MySQL 8.4.7 and MariaDB 11.4.9. PostgreSQL 16 is a CI target awaiting a real run. Linux CI execution is also outstanding.

The published migration opts out of Laravel's migration transaction even on PostgreSQL. Run it in its own deployment batch. A repeated migrate skips the recorded migration. Calling up directly against an existing or partial installation fails. A rollback that reaches down stops with an exception and leaves the Bloom migration recorded. Other migrations in that batch may already have rolled back. For retirement, stop all clients, confirm table and namespace ownership, back up and verify all three tables and application checkpoints, move clients to replacement storage, then have the database owner explicitly retire pages before filters and guard. Record retirement with a separate reviewed application migration. Never drop another namespace's shared tables.
