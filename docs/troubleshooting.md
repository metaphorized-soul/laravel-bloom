# Troubleshooting

Symptom | Check first
---|---
No Artisan commands | Run package discovery and check the provider and config cache
Unexpected empty memory store | Check request and process lifetime. Use persistence across requests
Missing filter or stale handle | Verify connection, tenant, namespace and generation. Reopen after intentional replacement
Permission or lock timeout | Test private directory access, local lock semantics and concurrent sync latency
Size refused | Include control pages, growth reserve and staging. See [planning](capacity-planning.md)
Redis capability failure | Check command registration, script ACLs, primary role, TTL and eviction policy
SQL transaction failure | Use a dedicated idle connection and verify schema and engine
Ambiguous counting result | Follow [recovery](recovery.md) before any new submission

Record versions, non-sensitive configuration, error class and reproduction steps. Remove raw keys, operation identifiers and credentials from reports.
