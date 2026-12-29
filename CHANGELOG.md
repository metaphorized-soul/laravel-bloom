# Changelog

## Unreleased

- BLOOM-002-R1 replaces the experimental arithmetic progression generator with xxh64-floyd-v1 and finite subset sizing. The public generator now takes FilterDimensions. Targets below 1e-9 are rejected by this profile.
- BLOOM-002 adds calculated dimensions, load estimates, typed-v1, xxh64-double-v1, independent vectors and standalone verification. FilterInfo now removes duplicate capabilities in first-seen order.
- BLOOM-001 establishes the standalone PHP contracts, immutable configuration, result semantics and development checks.
