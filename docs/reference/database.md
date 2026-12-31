# Database storage

- [Transactional database storage](#transactional-database-storage)
- [Coordination and recovery](#coordination-and-recovery)
- [database-v1](#database-v1)

## Transactional database storage

Use DatabaseStore for named portable filters shared by cooperating applications using the same primary. The default remains MemoryStore. This is database-v1. It does not read file-v1 containers. The logical bit layout is shared.

### Standalone installation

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

### Laravel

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

### Limits

| Option | Laravel | Default | Valid range |
|---|---|---:|---|
| namespace | namespace | default | 1–128 ASCII letters, digits, underscores or hyphens |
| tablePrefix | table_prefix | bloom_ | 1–40 lowercase letters, digits or underscores, initial letter |
| maxFilterBytes | max_filter_bytes | 8388608 | 1–33554432 |
| maxFilters | max_filters | 1024 | 1–10000 |
| batchSize | batch_size | 512 | 1–4096 |
| transactionAttempts | transaction_attempts | 3 | 1–8 |

Numeric options require actual integers. Capacity is a sizing target. At most 8192 pages per filter. Enforce consistent settings across instances. Count is checked inside the writer transaction per namespace, independent of the payload budget. A batch block holds at most 4096 computed positions and 256 distinct pages. For larger filters the block size is also capped at floor(256 / hash count). Every item remains in one transaction. Before membership work a finite PHP memory limit must leave 4 MiB plus 16 KiB per potentially loaded page above allocator usage. Keep large individual values, total input and result lists bounded. This check is an estimate. Rebuild uses one private BinaryBitSet with its own headroom check. Creation streams zero pages without constructing a full-size image.

See [layout](#database-v1), [locking and failure handling](#coordination-and-recovery) and [deployment](../deployment/environments.md).

### Runtime and retirement

Use 64-bit PHP 8.2 or newer with the matching PDO extension and a dedicated idle primary. All three [SQLite encodings](#sqlite-read-limits) passed on real reopened files. Windows regression runs covered SQLite 3.39.2, 3.40.0 and 3.49.2, MySQL 8.4.7 and MariaDB 11.4.9. PostgreSQL 16 is a CI target awaiting a real run. Linux CI execution is also outstanding.

The published migration opts out of Laravel's migration transaction even on PostgreSQL. Run it in its own deployment batch. A repeated migrate skips the recorded migration. Calling up directly against an existing or partial installation fails. A rollback that reaches down stops with an exception and leaves the Bloom migration recorded. Other migrations in that batch may already have rolled back. For retirement, stop all clients, confirm table and namespace ownership, back up and verify all three tables and application checkpoints, move clients to replacement storage, then have the database owner explicitly retire pages before filters and guard. Record retirement with a separate reviewed application migration. Never drop another namespace's shared tables.

## Coordination and recovery

Require a dedicated, idle, exception-mode PDO connection to the authoritative primary. Laravel resolves DatabaseManager::connection(...)->getPdo(), never getReadPdo. The scoped adapter retains that PDO. Do not interleave users on a connection, use SQL BEGIN manually or wrap Bloom operations in application transactions. Existing PDO transactions are explicitly rejected before work. There is no savepoint participation. No application transaction is committed or rolled back. Use normal PDO transaction APIs. If a worker loses its connection, discard the connection, handles and store, reconnect to the authoritative endpoint and resolve in a fresh scope. Do not rely on an old PDO after Laravel reconnects.

A single guard row per table prefix orders all cooperating writers including creators, count checks, page mutations and publication. Writer UPDATE is first inside the transaction. It takes the exclusive row lock and toggles a coordination token. On MySQL/MariaDB require InnoDB on all three tables, check before transaction start and use LOCK IN SHARE MODE for readers before taking a data snapshot. Use standard READ COMMITTED or REPEATABLE READ. PostgreSQL readers use FOR SHARE. SQLite begins a PDO transaction and obtains writer intent by updating the guard before any reads. Read transactions use a coherent snapshot starting at the guard. SQLite read_uncommitted must be OFF. Set connection timeouts at deployment. No driver changes to journal mode, busy waits or isolation.

Open, discovery, info, full verification, statistics and membership reads linearize at the protected read snapshot. Each successful mutation block, create, clear, delete or replacement becomes visible at commit. getOrCreate holds writer coordination through compatible resolution. Every handle checks generation inside the transaction used for page access. Deletion and recreation never reuse a generation by design. Each nonempty write block advances a random revision, even if all masks already match. Earlier blocks may survive a later error. Duplicate iterator keys preserve iteration order. The caller supplies iterables outside transactions. Rebuild captures generation and revision, streams a private replacement outside locks, then verifies both under the writer lock and atomically replaces the original rows. An intervening duplicate, write, replacement or deletion raises LifecycleConflict. Retry from a new authoritative snapshot.

Precommit errors roll back only a transaction started by this driver. Recognized transient SQLite busy/locked, MySQL 1205/1213 and PostgreSQL 40001/40P01 may retry up to transaction_attempts total starts. Sleep a random 1–3 ms times the attempt between tries. Only materialized operations are replayed. No automatic retry after entering commit. A failed commit may already have published. StorageFailure requires reconciliation using a fresh primary connection and full verification. Never restore old rows or blindly replay lifecycle work. Discard the connection on rollback failure. There are no staging generations to clean up. Durability depends on database logging, sync, backup and failover settings. A successful Bloom commit alone says nothing about an application transaction.

Writers serialize across namespaces sharing a prefix. This is the cost of safe count enforcement and simple portable coordination. Separate prefixes allow separate server row locks. SQLite still limits concurrent writers per database. Large rebuilds can hold locks through verification, deletion and page inserts. Budget transaction logs and maintenance windows accordingly.

### Failed starts and connection recovery

Every attempt checks for an idle connection before beginning. A driver start can fail after PDO opens the transaction. The driver then inspects state and rolls back only an active transaction attributable to its own begin attempt. A successful rollback must leave PDO idle. A caller transaction is refused before ownership can transfer. Do not share the connection concurrently.

An inspection error or failed rollback can leave a lock held. Discard that store and all its handles, release the PDO and purge the framework connection. Resolve a new dedicated primary PDO in a fresh scope. A confirmed rollback permits reuse. A reporting failure after a real commit can leave fully published data. A disconnected client cannot infer the outcome. Stop writes for that scope, compare the expected generation and application checkpoint with the authoritative primary, run verify, then reconcile from the source. Do not infer success from a positive Bloom lookup.

## database-v1

The validated prefix defaults to bloom_. The canonical schema is generated by DatabaseSchema::install. Each filter has one filters row and ceil(B/4096) explicitly allocated pages for logical length B. All application data values are bound. SQL names are derived only from the constrained prefix and fixed suffixes.

| Table | Identity and columns | Access |
|---|---|---|
| guard | id integer primary key 1, version_tag database-v1, token integer toggled by writers | primary key coordination |
| filters | filter_id primary key, scope_id, descriptor, checksum | indexed lookup by digest, scope_id index for discovery and limits |
| pages | primary key (filter_id,page_no), payload, checksum | indexed equality or IN lookup, foreign key to filters with cascade |

The writer explicitly deletes page rows first, including when SQLite foreign-key enforcement is disabled. No uncommitted staging rows or permanent tombstones. Engines can choose a scan for tiny tables. Ordinary lookup addresses one primary filter key and only the selected page keys. Discovery returns verified descriptor names sorted by byte value and is bounded to 10000 results.

Use lowercase hexadecimal SHA-256 of namespace for scope_id and of namespace, a single NUL byte and logical FilterName for filter_id. Validate the original case-sensitive namespace and name before trusting a row. The alphabet excludes NUL and pipe. Digest keys avoid reliance on database case folding. MySQL tables use InnoDB with ascii_bin. Descriptor is a canonical ASCII sequence joined by literal pipes, without whitespace or final delimiter. SHA-256 over the exact descriptor yields the 64-character hexadecimal checksum.

1. Literal standard profile `database-v1:standard:typed-v1:xxh64-floyd-v1:subset-bound-v1:msb0-v1:4096`
2. Namespace
3. FilterName
4. Generation (16 random bytes as 32 lowercase hex digits)
5. Mutation revision (same encoding)
6. Capacity in canonical unsigned decimal
7. Requested error probability as 16 lowercase hex digits of big-endian binary64
8. Exact usable bits in decimal
9. Exact hash count in decimal
10. Exact byte count in decimal

Verify the digest, identifiers, dimensions, probability bound, size budget and canonical round trip before use. Never rerun the sizer to derive persisted positions. Unknown profiles raise UnsupportedStorageFormat. Every page is a BLOB or PostgreSQL BYTEA bound via PDO::PARAM_LOB. Resource results are read with a length cap. Page i begins at logical byte 4096i. Its length is min(4096, B − 4096i). Within each byte use high bits first. Unused low bits are zero. Page checksum is hexadecimal SHA-256 of ASCII filter_id, ASCII generation, four-byte big-endian page number and exact packed bytes. Revision is excluded so an unrelated mutation need not rewrite earlier pages.

Open, exists and compatible getOrCreate verify structural metadata only. Missing metadata with remaining pages raises CorruptFilter. Whole-filter removal cannot be distinguished from a legitimate delete without outside records. Every lookup checks all required pages before evaluating a negative. Damaged or missing pages throw. DatabaseStore::verify(FilterName) scans page count and every expected page under one coherent read. Statistics derives exact occupancy by counting verified bits and delegates probability estimates to FilterStatistics. No separate occupancy counter can drift. Replacements and delete verify the original image first. Untouched corruption may remain undetected until a full check. Digests detect accidental changes, not coordinated tampering, consistent backups rolled back to an earlier state or replay of an old valid page from the same generation.

Each membership block loads unique pages in groups of at most 64 (65 bound parameters including filter identity), then writes up to 12 dirty pages per CASE update (61 parameters and 48 KiB of logical payload maximum). Duplicate inserts advance revision but write no payload. Leave space for SQL and binary escaping in max_allowed_packet. Full verification uses bounded groups. Initial allocation and replacement issue multi-row inserts of at most 12 pages per statement. The 4 KiB choice preserves byte boundaries familiar from file storage and bounds binary transfers. Many changed pages mean many round trips. Benchmark representative traffic on remote engines.

### SQLite read limits

SQLite's type affinity alone cannot enforce field types or VARCHAR limits. The payload projection requires a BLOB with at most 4096 bytes. A TEXT value can have a zero character length and contain megabytes after an initial NUL. Do not use character length as a binary guard. For text metadata the projection checks storage class and byte length using length(CAST(field AS BLOB)). The projected original must still pass complete canonical and digest validation. Exact page keys are bounded integers, orphan checks select a constant, and the guard accepts only 0 or 1 tokens. Discovery uses the same descriptor checks as direct access. These limits bound transfer into PHP. SQLite may still allocate memory and read entire fields internally. Maintain database and filesystem quotas.

SQLite database-v1 supports UTF-8, UTF-16LE and UTF-16BE. A 64-character ASCII digest casts to 64 bytes in UTF-8 and 128 in UTF-16. The SQL projection permits twice each logical field limit in storage bytes, without truncation. The ceilings are 64 bytes for the version tag, 128 for filter and scope IDs and both checksum fields, and 2048 for the descriptor. Wrong storage classes and oversized fields project to NULL so validation fails. Binary pages retain the same 4096-byte cap in every encoding.

PDO supplies text to PHP in UTF-8. The version must equal database-v1. Identities and checksums must equal the expected 64 lowercase hexadecimal characters. The descriptor is limited to 1024 PHP bytes and must match its checksum, fixed profile, namespace, filter name, generation, revision, probability and canonical dimensions. The larger SQL ceiling does not extend these logical limits. Existing valid files need no migration or rewrite. The driver never sets the database encoding, caches it or queries it on the membership path. Corruption aborts the operation under the existing [transaction rules](#coordination-and-recovery).

Server schemas enforce integer and VARCHAR widths. Payloads use octet_length before transfer. No schema change is needed. An altered lookup key can make a row unreachable through its original index. Keep an external inventory and verify restored names and checkpoints. Only a consistent backup of all package rows is suitable for restore.
