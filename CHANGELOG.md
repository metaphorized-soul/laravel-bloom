# Changelog

## Unreleased

- BLOOM-005 adds optional Laravel discovery, scoped stores, facade and dependency injection, driver extensions and cacheable configuration.

- BLOOM-004 adds named memory filters with generation-bound handles, scoped discovery, explicit lifecycle operations and bounded replacement reservations.

- BLOOM-003 adds standalone standard membership, ordered batches, packed msb0-v1 storage, validated raw restoration and occupancy statistics.

- BLOOM-002-R1 replaces the experimental arithmetic progression generator with xxh64-floyd-v1 and finite subset sizing. The public generator now takes FilterDimensions. Targets below 1e-9 are rejected by this profile.
- BLOOM-002 adds calculated dimensions, load estimates, typed-v1, xxh64-double-v1, independent vectors and standalone verification. FilterInfo now removes duplicate capabilities in first-seen order.
- BLOOM-001 establishes the standalone PHP contracts, immutable configuration, result semantics and development checks.
