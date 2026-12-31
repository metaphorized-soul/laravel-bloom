# Choosing storage

All five built-in stores work without Laravel. Memory lasts for the lifetime of the store. For persistent filters choose local files, a transactional database, Redis bitmaps or native RedisBloom. Compare [supported filter types and size limits](../driver-selection.md).

| Deployment | Practical choice |
|---|---|
| Shared hosting | Use the host’s InnoDB primary with PDO MySQL and explicit provisioning, or local file storage after checking [shared hosting requirements](shared-hosting.md). Verify quotas and allowed connections. |
| VPS or dedicated server | Use local files or SQLite on one machine. For several hosts use a shared primary. Measure lock waits under PHP-FPM. |
| Containers | Use a durable private volume with one local owner or an external SQL or Redis primary. Container layers are disposable. |
| Kubernetes or multiple application servers | Configure the same write endpoint, schema, limits and namespace everywhere. Avoid SQLite on shared network volumes. Run installation once before rollout. |
| Octane and queue workers | Resolve stores per request or job. Release handles on tenant changes and reconnects. Restart workers after configuration changes. Never share PDO across coroutines. |
| Serverless | Use a durable primary with bounded connection concurrency. Local memory and scratch volumes can disappear between invocations. |
| Standalone PHP | Start with the [PHP examples](../standalone-php.md). Supply your own PDO or dedicated Redis connection for remote storage. |

## Operating a primary

Use transactional InnoDB on MySQL or MariaDB, PostgreSQL with a trusted schema, or local SQLite with isolation enabled. Check PDO availability in the actual worker SAPI, schema version, namespace, grants, packet and memory budgets and primary routing. An absent filter requires provisioning or investigation. For corruption or ambiguous commits, stop trusting negatives, discard stale connections, verify on a new primary connection and compare against application checkpoints. For lock timeouts check for long transactions, split independent workloads across prefixes and reduce batch size. Monitor connection counts, transaction time, retry errors, WAL or journal growth and table sizes. Full scans and rebuilds can block writers.

Take transactionally consistent backups of all three tables together with the corresponding application checkpoint. Restore into an isolated prefix or database, verify every expected name and replay later changes before routing readers. Retire old handles. Checksums cannot detect a consistent but stale restore. Allow space for indexes, old row versions, logs and replacement work. Failover to a lagging primary needs the same reconciliation.

## Keeping membership current

Bloom commits are independent of application commits. Record changes in an outbox in the source transaction, replay committed additions and track progress separately. Until caught up, query the authoritative source for negatives too. Reconcile periodically against that source. For deletions or drift, pause source writes, rebuild from a complete snapshot, verify and resume from its checkpoint. Alternatively build a separate namespace and catch up changes before coordinated cutover. On a revision conflict take a new snapshot. Never interpret an unavailable store as empty.

## Database tradeoffs

For development, local SQLite gives repeatable persistent tests without a service. For cloud deployments use the primary endpoint and budget for connection limits, failover and network round trips. Database-backed membership can cost more than one indexed SQL existence query. Use it when multiple workers need a compact shared set and a negative result can avoid an expensive downstream operation. Measure against the indexed query first. A positive result still needs authoritative confirmation.

One guard serializes writers across every filter under its prefix. Separate prefixes can reduce InnoDB contention but do not create independent SQLite writers on the same database. Each MySQL and MariaDB operation also verifies transactional table engines. Full verification, statistics and replacement scale with payload size. Respect the 8 MiB per-filter default and 32 MiB hard limit. See [database configuration](../reference/database.md#transactional-database-storage) for installation, limits and safe retirement.

## Redis on shared hosting, VPS and managed services

Use [the Redis configuration and recovery guide](../reference/redis.md) before selecting this store. Shared hosting needs a reachable private primary, scripting and INFO permissions, plus a compatible maintained PhpRedis build. If those are unavailable, configure database storage explicitly for shared durable filters or file storage on one host with reliable local locking. Memory suits one process with disposable state.

On a VPS or on premises, firewall the endpoint, restrict ACLs, use authenticated encrypted transport across hosts and provision a dedicated noeviction instance without TTLs. Budget for scripts, replacement copies, client buffers, fragmentation, replication and fork overhead. Benchmark the largest rebuild alongside production traffic before choosing limits. A bitmap scope shares one key and primary. Separate namespaces do not isolate memory pressure.

On multiple servers, containers, Kubernetes and serverless deployments, keep the same primary, database, prefix and namespace across writers and readers. Bound connection counts during autoscaling. Never share a socket across forked workers. Recreate dedicated clients after a disconnect or configuration change and recycle queue and Octane workers. Avoid replica reads, automatic command replay and serverless endpoints that restrict scripting. Cluster clients remain unsupported.

For portable Redis bitmaps, allow HEXISTS and, on Redis 7.4+, HPTTL in addition to the [script ACL requirements](../reference/redis.md). Prohibit key and field expiration. Run `verifyScope` for structural ownership and `verify` for each expected image before restoring traffic. A maximum scope stores 256 MiB before overhead. Reserve headroom for replacement and test script latency under load.

Native RedisBloom needs [Bloom commands and scripting permissions](../reference/redisbloom.md#endpoint-requirements). Check fixed capacity or expansion settings before provisioning. Measure [small-filter accuracy](../reference/redisbloom.md#observed-small-filter-accuracy) with representative negative queries. Native filters do not support counting removal.

Monitor used and peak memory, evicted_keys, expired_keys, rejected commands, replication lag, persistence errors, slowlog, script latency and client timeouts. Investigate a missing key, TTL, checksum error or generation change before serving negatives. Check permissions, database and both prefixes before attempting repair. Keep the authoritative records available.

An acknowledged write can disappear on restart or failover. Select AOF sync and RDB snapshot schedules against the required loss window. Back up the entire scope with an authoritative checkpoint and rehearse restores in isolation. After restore, promotion or ambiguous loss, suspend negative decisions, verify the image and reconcile against the source using a durable ordered change log or rebuild from a consistent snapshot and catch up writes. Fence traffic until synchronization is confirmed. A successful checksum alone cannot prove freshness.
