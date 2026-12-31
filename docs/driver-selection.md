# Driver selection

All portable stores support standard, scalable and counting creation. Only counting permits authorized removal. Persistent counting adds a 32-operation receipt window. Native RedisBloom supports fixed and native expanding filters only.

Driver | Lifetime and coordination | Default per filter and ceiling | Choose it for
---|---|---|---
[Memory](reference/storage-formats.md#named-memory-filters) | One live store, no process sharing | 8 MiB, 32 MiB store by default. Configurable within algorithm and PHP limits | Short-lived imports and request scopes
[File](reference/filesystem.md#filestore) | Local processes sharing a scope lock, shadow pages and atomic rename | 8 MiB, configurable to 32 MiB | Small shared hosts with private writable storage
SQLite | File-backed PDO SQLite, one writer at a time | 8 MiB, configurable to 32 MiB | Single host with reliable local locks
MySQL or MariaDB | PDO MySQL, transactional InnoDB primary and guard row | 8 MiB, configurable to 32 MiB | Existing transactional hosting
PostgreSQL | PDO PostgreSQL, primary transactions and guard row | 8 MiB, configurable to 32 MiB | Multiple application hosts
[Redis](reference/redis.md) | Dedicated primary, scripts and revision checks | 2 MiB portable image maximum | Bounded shared indexes
[RedisBloom](reference/redisbloom.md) | Scripted native commands, catalogue and generation | Initial max_capacity 1,000,000 configurable to 10,000,000. Server allocation governs bytes | Native workloads accepting server semantics

Persistent stores can span requests and processes when the same authority and scope are shared. SQL durability depends on engine configuration. Use [separate PDO connections](reference/database.md#transactional-database-storage). For both Redis drivers use a dedicated standalone primary with no eviction, no key TTL and a tested persistence policy. Use a maintained, tested PhpRedis build and follow the [connection requirements](reference/redis.md). Predis 2.x has known advisories and is retained for historical compatibility only. Predis 3.x is unsupported. Do not share a connection that applies automatic prefixes, codecs or transaction state. Native requires BF.RESERVE, BF.INSERT, BF.MEXISTS and BF.INFO, scripting and introspection permissions. A missing capability fails explicitly. Fixed capacity can reject a suffix of a batch. With scaling enabled expansion defaults to 2 (range 1–8). Omit expansion for fixed mode.

Changing a connection or driver creates no data transfer. Rebuild from a checkpoint, replay the delta and validate before routing traffic. See [configuration](configuration.md) and [restore](recovery.md).
