# Choosing storage

All three drivers work in standalone PHP. Use MemoryStore for isolated short-lived state. Its lifecycle follows the object. Choose FileStore for cooperating processes with a private persistent local volume and reliable locking and publication. Choose [DatabaseStore](../architecture/database.md) for a common transactional primary. Laravel is optional.

| Deployment | Practical choice |
|---|---|
| Shared hosting | Use the host’s InnoDB primary with PDO MySQL and explicit provisioning, or local file storage after checking [shared hosting requirements](shared-hosting.md). Verify quotas and allowed connections. |
| VPS or dedicated server | Local file or SQLite on one machine, server database for multiple machines or managed backups. Measure contention under FPM. |
| Docker | Mount persistent private storage for a single local owner or use an external database. Container layers are disposable. |
| Kubernetes or multiple application servers | Configure the same write endpoint, schema, limits and namespace everywhere. Avoid SQLite on shared network volumes. Run installation once before rollout. |
| Octane and queue workers | Resolve stores per request or job. Release handles on tenant changes and reconnects. Restart workers after configuration changes. Never share PDO across coroutines. |
| Serverless | Use a durable primary with bounded connection concurrency. Local memory and scratch volumes can disappear between invocations. |
| Standalone PHP | Supply your own PDO or use [file](../architecture/filesystem-driver.md) or [memory](../architecture/memory-driver.md) constructors. |

## Operating a primary

Use transactional InnoDB on MySQL or MariaDB, PostgreSQL with a trusted schema, or local SQLite with isolation enabled. PostgreSQL has CI coverage configured and awaits runtime validation. Check PDO availability in the actual worker SAPI, schema version, namespace, grants, packet and memory budgets and primary routing. An absent filter requires provisioning or investigation. For corruption or ambiguous commits, stop trusting negatives, discard stale connections, verify on a new primary connection and compare against application checkpoints. For lock timeouts check for long transactions, split independent workloads across prefixes and reduce batch size. Monitor connection counts, transaction time, retry errors, WAL or journal growth and table sizes. Full scans and rebuilds can block writers.

Take transactionally consistent backups of all three tables together with the corresponding application checkpoint. Restore into an isolated prefix or database, verify every expected name and replay later changes before routing readers. Retire old handles. Checksums cannot detect a consistent but stale restore. Allow space for indexes, old row versions, logs and replacement work. Failover to a lagging primary needs the same reconciliation.

## Keeping membership current

Bloom commits are independent of application commits. Record changes in an outbox in the source transaction, replay committed additions and track progress separately. Until caught up, query the authoritative source for negatives too. Reconcile periodically against that source. For deletions or drift, pause source writes, rebuild from a complete snapshot, verify and resume from its checkpoint. Alternatively build a separate namespace and catch up changes before coordinated cutover. On a revision conflict take a new snapshot. Never interpret an unavailable store as empty.

## Database tradeoffs

For development, local SQLite gives repeatable persistent tests without a service. For cloud deployments use the primary endpoint and budget for connection limits, failover and network round trips. Database-backed membership can cost more than one indexed SQL existence query. Use it when multiple workers need a compact shared set and a negative result can avoid an expensive downstream operation. Measure against the indexed query first. A positive result still needs authoritative confirmation.

One guard serializes writers across every filter under its prefix. Separate prefixes can reduce InnoDB contention but do not create independent SQLite writers on the same database. Each MySQL and MariaDB operation also verifies transactional table engines. Full verification, statistics and replacement scale with payload size. Respect the 8 MiB per-filter default and 32 MiB hard limit. See [database configuration](../architecture/database.md) for installation, limits and safe retirement.
