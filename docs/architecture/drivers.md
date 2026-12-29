# Backend responsibilities

Bind one driver per FilterStore. Fail explicitly on missing commands or connectivity errors. Never switch stores silently. Follow the [generation protocol](storage-format.md) and [correctness rules](correctness.md).

## Memory

[MemoryStore](memory-driver.md) implements process-local storage, discovery and lifecycle. Each instance owns a separate registry. Its [replacement protocol](filter-lifecycle.md) rejects conflicting writes while readers use the old generation.

Database, Redis and RedisBloom remain planned.

## [FileStore](filesystem-driver.md)

Use a stable separate lock file, shared for readers and exclusive for writers. Stream bounded binary chunks and verify lengths and checksums. Flush complete temporary generations on the same volume before publishing via atomic replacement. Coordinate open handles on Windows, test rename and durability on Linux and reject filesystems lacking reliable locks or atomic publication. On restart verify the committed generation before reclaiming abandoned files. Require only local PHP and suitable storage on shared hosts.

## Database

Store binary chunks keyed by scope, generation and chunk number. Group touched bits by chunk and update only affected rows within a transaction. Lock rows in consistent order or use versioned compare-and-swap with bounded retries. Test MySQL and MariaDB transactional BLOB rows, PostgreSQL bytea row locks and SQLite BLOB writes with serialized writers and busy handling. Protect creation with unique constraints and verify the active generation before commit.

## Redis bitmaps

Use portable indexes and explicit bit order. Apply configured prefixes once. Co-locate metadata, generation and bitmap keys via a safe shared Redis Cluster hash tag. Preallocate known lengths and atomically verify key existence, length and active generation before GETBIT or SETBIT. Use bounded scripts and pipelined batches. Missing data after eviction cannot mean all zeros. No module required.

## Native RedisBloom

Probe command availability and fixed versus scalable options before BF.RESERVE. Normalize PhpRedis and Predis replies, including booleans, integers, arrays and errors. Guard BF.ADD, BF.MADD, BF.EXISTS, BF.MEXISTS and BF.INFO with atomic existence and generation checks. Reject writes if the backend cannot prevent implicit creation with default settings. Map per-item results in order. Gate native export/import via BF.SCANDUMP and BF.LOADCHUNK on capability and version checks. Treat native storage as opaque. Rebuild from source when switching representations.

[Laravel configuration](laravel-configuration.md) separates configured store names from implementations. See [custom factories](driver-extensions.md).
