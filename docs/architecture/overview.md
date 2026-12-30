# Package boundaries

SunnyNath\Bloom\Core owns contracts, enums, exceptions and value objects. PHP alone loads them. See [ADR 1](../decisions/001-boundaries.md).

[StandardBloomFilter](standard-bloom-filter.md) connects calculated dimensions and typed encoding to Floyd positions and the BitStorage aggregate contract. [BinaryBitSet](bitset.md) supplies instance-local packed bytes. tests/Fixtures freezes the layout across runtimes.

[MemoryStore](memory-driver.md) owns named generations. MemoryFilter validates handle lifetime before delegating to StandardBloomFilter. FilterDiscovery is optional alongside the existing lifecycle interfaces. See [ADR 3](../decisions/003-memory-generations.md).

[FileStore](filesystem-driver.md) supplies persistent local storage through shadow pages and atomic publication. [ADR 5](../decisions/005-file.md) explains the design. PortableKernel shares membership operations with StandardBloomFilter.

Integration and planned backends

- Drivers/Database supplies PDO persistence. [Drivers/Redis](redis.md) supplies scripted bitmap operations. [Drivers/RedisBloom](redisbloom.md) uses native server commands and separate metadata. Third parties inject a FilterStore scoped to a backend and tenant. No global registry.
- [Laravel](laravel-integration.md) registers a scoped manager and default store with application-wide factory registration. See [scope boundaries](laravel-lifecycle.md).
- Health probes will report reachability separately from generation readiness and source checkpoints. Keep probes outside the membership interface.
- tests/{Contract,Integration,Feature,Support} and benchmarks/ arrive with runnable consumers. See the [testing plan](../development/testing.md).
