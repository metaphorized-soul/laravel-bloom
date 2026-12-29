# Package boundaries

SunnyNath\Bloom\Core owns contracts, enums, exceptions and value objects. PHP alone loads them. See [ADR 1](../decisions/001-boundaries.md).

Core/Algorithms now calculates dimensions, Core/Encoding frames values and Core/Hashing produces ordered positions. tests/Fixtures freezes their compatibility.

Planned integration:

- Core/Encoding turns typed input into bytes via ValueEncoder. Core/Hashing derives positions. Core/Algorithms applies membership rules over bit operations in Core/Storage. Define their narrower interfaces alongside real implementations.
- Drivers/{Memory,File,Database,Redis} supply storage and generation coordination. Drivers/RedisBloom supplies its own Filter. Third parties inject a FilterStore scoped to a backend and tenant. No global registry.
- Laravel/{Providers,Facades,Console,Events,Eloquent} will adapt the core. Auto-discovery registers a provider, config/ defines named drivers and filters, database/migrations supports optional SQL. Resolve tenant scope per request or job and release it after use.
- Health probes will report reachability separately from generation readiness and source checkpoints. Keep probes outside the membership interface.
- tests/{Contract,Integration,Feature,Support} and benchmarks/ arrive with runnable consumers. See the [testing plan](../development/testing.md).
