# StandardBloomFilter

The [standalone example](../../README.md) creates an empty object. create(FilterName, FilterOptions, maxBytes) defaults to 100000 expected distinct inputs and 0.001 target. Names label independent objects. The private constructor verifies the storage length. No registry, lifecycle operations, raw filter import or item deletion are available.

Each instance reuses the [typed-v1 encoder](value-encoding.md), [xxh64-floyd-v1 generator](hashing.md) and [subset-bound-v1 dimensions](sizing.md). Before mutating, add encodes a string or integer and generates all positions. It returns Insertion::Changed for any newly set bit or Unchanged when all were set. check returns Membership::DefinitelyAbsent for any zero or PossiblyPresent for all ones. mightContain delegates to the enum. Invalid inputs raise InvalidArgumentException. Invalid dimensions and budgets raise InvalidConfiguration. Local operations never fabricate Unknown or hide exceptions.

addMany, checkMany and mightContainMany consume iterables incrementally. Each returns a zero-based list of the corresponding single-operation results, preserving repeats and ignoring keys. Empty input yields []. Results use linear memory. Batches are sequential and non-atomic. On an exception earlier writes remain, the failing item is not applied and no partial result list is returned.

info() exposes immutable name and options with no administrative capabilities. statistics() gives an immutable [occupancy snapshot](occupancy.md). snapshot() deliberately exposes [raw bytes](bitset.md) by value.

BitStorage groups testAll and setMany per item. Future portable stores can coordinate an entire operation remotely. They must keep errors distinct from absence and report accurate occupancy for this engine. Raw export stays outside BitStorage. Native RedisBloom can implement Filter directly without these statistics or bit operations.
