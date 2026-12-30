# Future scalable persistence requirements

Design input for BLOOM-012 only. No on-disk identifier or wire representation is approved here. Never reinterpret a standard payload, a server-native filter or an unrecognised version as a scalable generation.

## Authoritative manifest

Require a distinct type and format version, store ownership and logical name, generation and revision, typed-v1, sbf-layer-v1 (SBF, 01, unsigned network-order 32-bit ordinal, typed frame), xxh64-floyd-v1, subset-bound-v1, msb0-v1 and rollover policy. Include initial capacity, aggregate target, growth, ratio, maximum layers, aggregate and layer byte budgets, ordered contiguous count, active index and cumulative totals.

Each entry needs its ordinal, capacity, probability, usable bits, hash count, changed count, occupied bits, byte count, payload location and integrity metadata. Store authoritative integer dimensions and exact binary64 parameter bits with defined byte order. Validate against versioned bounds and independent vectors. Define a reproducible rounding rule or exact reference for future planning before freezing the format. Avoid silently resizing persisted masks when platform math differs by an ulp.

Validate the manifest checksum and identity before using any offset or allocating. Check arithmetic, quotas, counters, contiguous sealed layers, padding, revision, per-page checksums and total lengths. Bind page checksums to identity and position. Checksums detect accidental damage. Use authenticated external controls for hostile storage. Load bounded pages and stream verification. Unknown, orphaned or missing data must cause refusal, never an empty layer or a negative answer.

## Publication and recovery

Pin one manifest revision for an entire lookup or retry the read on change. Stage a new layer including its first insertion, checksum and counters before publishing the longer manifest. Serialize growth against ordinary writes with a generation and revision comparison. A losing writer must reevaluate membership against the winner and may clean only its own preparation. Acknowledgement follows publication. Preserve the previous complete image until old readers are safe. Treat an ambiguous result as uncertain. Reconcile before replay.

* Files require scope locks, private same-filesystem staging, durability barriers and atomic head rename. After interruption choose a complete committed generation or fail closed.
* SQL requires transactional guard ownership, page and manifest mutation in one transaction, checked retries and no generator replay.
* Redis requires declared scoped keys, bounded payloads, ownership, TTL and eviction checks and atomic Lua publication. Validate all fallible prerequisites before visible mutations. Redis script errors do not roll back earlier writes.

Clear and delete must compare the opened generation inside the mutation fence. Clear publishes one fresh empty layer. Rebuild prepares a whole generation from a single source pass and checks revision before swap. Never reuse a retired generation. Missing complete storage or external rollback requires an authoritative checkpoint and reconciliation.
