# Changelog

## Unreleased

- BLOOM-009 adds the optional native redisbloom implementation. R1 verifies Linux Redis 8.2.3 with Bloom 8.2.8, recovers interrupted claims, recognizes explicit capacity replies and renews active rebuild leases. Rename custom factories using redisbloom before upgrading. Existing published configuration remains valid.

- BLOOM-008 adds optional standard Redis bitmap storage and reserves the redis implementation identifier. Rename any custom factory using that identifier before upgrading.

- BLOOM-007-R2 restores SQLite UTF-16LE and UTF-16BE reads for existing database-v1 metadata while retaining bounded transfers. No migration is needed.

- BLOOM-007-R1 bounds SQLite binary and metadata transfers and cleans up failed transaction starts. Existing database-v1 schemas remain supported.

- BLOOM-007 adds optional PDO database-v1 storage and an explicit Laravel migration. The database implementation name is now reserved. Rename custom factories using that name before upgrading.

- BLOOM-006-R1 preserves candidate banks after uncertain publication, bounds membership page caches and makes open, exists and getOrCreate structural checks. Call FileStore::verify for a complete active payload scan. Existing file-v1 data and published configuration remain compatible.

- BLOOM-006 adds optional file-v1 storage, cross-process coordination and recovery checks. The Laravel implementation name file is now reserved. Rename custom factories using that name before updating. Existing published driver maps require an explicit file entry to opt in.

- BLOOM-005 adds optional Laravel discovery, scoped stores, facade and dependency injection, driver extensions and cacheable configuration.

- BLOOM-004 adds named memory filters with generation-bound handles, scoped discovery, explicit lifecycle operations and bounded replacement reservations.

- BLOOM-003 adds standalone standard membership, ordered batches, packed msb0-v1 storage, validated raw restoration and occupancy statistics.

- BLOOM-002-R1 replaces the experimental arithmetic progression generator with xxh64-floyd-v1 and finite subset sizing. The public generator now takes FilterDimensions. Targets below 1e-9 are rejected by this profile.
- BLOOM-002 adds calculated dimensions, load estimates, typed-v1, xxh64-double-v1, independent vectors and standalone verification. FilterInfo now removes duplicate capabilities in first-seen order.
- BLOOM-001 establishes the standalone PHP contracts, immutable configuration, result semantics and development checks.
