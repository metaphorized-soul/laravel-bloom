# Backend responsibilities

Bind one driver per FilterStore. Fail explicitly on missing commands or connectivity errors. Never switch stores silently. Follow the [generation protocol](storage-format.md) and [correctness rules](correctness.md).

## Memory

[MemoryStore](memory-driver.md) implements process-local storage, discovery and lifecycle. Each instance owns a separate registry. Its [replacement protocol](filter-lifecycle.md) rejects conflicting writes while readers use the old generation.

[Native RedisBloom](redisbloom.md) uses a separate representation.

## [FileStore](filesystem-driver.md)

Use a stable separate lock file, shared for readers and exclusive for writers. Stream bounded binary chunks and verify lengths and checksums. Flush complete temporary generations on the same volume before publishing via atomic replacement. Coordinate open handles on Windows, test rename and durability on Linux and reject filesystems lacking reliable locks or atomic publication. On restart verify the committed generation before reclaiming abandoned files. Require only local PHP and suitable storage on shared hosts.

## Database

[DatabaseStore](database.md) coordinates writers through a locked schema marker and binds checksummed binary pages to the current generation. See [transactions](database-transactions.md).

## Redis bitmaps

[RedisStore](redis.md) keeps a bounded catalogue, generation metadata and checksummed binary pages in one scope hash. It validates required pages before a result and publishes each block with a single hash command. Ordinary Redis scripting is sufficient.

## Native RedisBloom

Use [redisbloom-v1](redisbloom.md) with BF.RESERVE, BF.INSERT NOCREATE, BF.MEXISTS and BF.INFO. Use authoritative rebuilds to change representations.

[Laravel configuration](laravel-configuration.md) separates configured store names from implementations. See [custom factories](driver-extensions.md).
