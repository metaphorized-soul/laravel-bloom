# Backend responsibilities

Bind one driver per FilterStore. Fail explicitly on missing commands or connectivity errors. Never switch stores silently. Follow the [generation protocol](storage-format.md) and [correctness rules](correctness.md).

## Memory

[MemoryStore](memory-driver.md) implements process-local storage, discovery and lifecycle. Each instance owns a separate registry. Its [replacement protocol](filter-lifecycle.md) rejects conflicting writes while readers use the old generation.

Native RedisBloom remains planned.

## [FileStore](filesystem-driver.md)

Use a stable separate lock file, shared for readers and exclusive for writers. Stream bounded binary chunks and verify lengths and checksums. Flush complete temporary generations on the same volume before publishing via atomic replacement. Coordinate open handles on Windows, test rename and durability on Linux and reject filesystems lacking reliable locks or atomic publication. On restart verify the committed generation before reclaiming abandoned files. Require only local PHP and suitable storage on shared hosts.

## Database

[DatabaseStore](database.md) coordinates writers through a locked schema marker and binds checksummed binary pages to the current generation. See [transactions](database-transactions.md).

## Redis bitmaps

[RedisStore](redis.md) keeps a bounded catalogue, generation metadata and checksummed binary pages in one scope hash. It validates required pages before a result and publishes each block with a single hash command. Ordinary Redis scripting is sufficient.

## Native RedisBloom

Probe command availability and fixed versus scalable options before BF.RESERVE. Normalize PhpRedis and Predis replies, including booleans, integers, arrays and errors. Guard BF.ADD, BF.MADD, BF.EXISTS, BF.MEXISTS and BF.INFO with atomic existence and generation checks. Reject writes if the backend cannot prevent implicit creation with default settings. Map per-item results in order. Gate native export/import via BF.SCANDUMP and BF.LOADCHUNK on capability and version checks. Treat native storage as opaque. Rebuild from source when switching representations.

[Laravel configuration](laravel-configuration.md) separates configured store names from implementations. See [custom factories](driver-extensions.md).
