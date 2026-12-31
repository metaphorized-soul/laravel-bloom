# Production deployment

Start with the [deployment matrix](deployment/environments.md) for PHP-FPM, dedicated servers, containers and multi-host applications. Decide which source checkpoint a filter must cover. During initial loading, rebuilds and recovery, send queries to the authoritative source until [synchronization](deployment/environments.md#keeping-membership-current) is verified.

Use a security-maintained Laravel release and a maintained, tested PhpRedis build where applicable. Check [dependencies](installation.md) in the actual worker environment. Provision SQL tables or verify Redis permissions before accepting traffic. Reload long-running workers after caching configuration. Review [operator checks](deployment/production-checks.md) for connection settings, counting retries and file contention.

Monitor source lag, occupancy, estimated error, capacity, remaining layers, saturation, disk space, lock wait, failed publications and oldest eligible receipt. Schedule full verification off the request path. Rebuild before the cost of false positives or remaining headroom becomes unacceptable. Back up source records and checkpoints with filter state. After restore stop negative shortcuts until [reconciliation](recovery.md).
