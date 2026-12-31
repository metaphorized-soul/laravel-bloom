# Production deployment

For PHP-FPM cap concurrent publishers and measure scope waits. Use one queue writer per busy file scope if possible. Resolve fresh scoped managers after job boundaries and reload long-running workers after caching configuration. In Docker, use a durable local volume for files on a single host. For multiple cloud hosts prefer a dedicated transactional SQL primary or a qualified Redis deployment. Do not assume shared mounts preserve locking.

Keep connections dedicated, idle and nonpersistent. Configure the database schema before traffic. Use a standalone Redis primary with noeviction, no expiry and enough memory for scripts and staging. Check native command support and permissions before choosing RedisBloom. See [driver requirements](driver-selection.md).

Monitor source lag, occupancy, estimated error, capacity, remaining layers, saturation, disk space, lock wait, failed publications and oldest eligible receipt. Schedule full verification off the request path. Rebuild before the cost of false positives or remaining headroom becomes unacceptable. Back up source records and checkpoints with filter state. After restore stop negative shortcuts until [reconciliation](recovery.md). See [operator checks](deployment/production-checks.md).
