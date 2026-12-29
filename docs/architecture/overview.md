# Package boundaries

SunnyNath\Bloom\Core owns contracts, enums, exceptions and value objects. PHP alone loads them. See [ADR 1](../decisions/001-boundaries.md).

[StandardBloomFilter](standard-bloom-filter.md) connects calculated dimensions and typed encoding to Floyd positions and the BitStorage aggregate contract. [BinaryBitSet](bitset.md) supplies instance-local packed bytes. tests/Fixtures freezes the layout across runtimes.

Planned integration:

- Drivers/{Memory,File,Database,Redis} supply storage and generation coordination. Drivers/RedisBloom supplies its own Filter. Third parties inject a FilterStore scoped to a backend and tenant. No global registry.
- Laravel/{Providers,Facades,Console,Events,Eloquent} will adapt the core. Auto-discovery registers a provider, config/ defines named drivers and filters, database/migrations supports optional SQL. Resolve tenant scope per request or job and release it after use.
- Health probes will report reachability separately from generation readiness and source checkpoints. Keep probes outside the membership interface.
- tests/{Contract,Integration,Feature,Support} and benchmarks/ arrive with runnable consumers. See the [testing plan](../development/testing.md).
