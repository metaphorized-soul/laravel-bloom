# Occupancy and probability

FilterStatistics records dimensions, encoderId, occupiedBitCount and occupancy b/m. PROFILE, POLICY and BIT_ORDER identify the portable formats. dimensions exposes bitCount m, byteCount, hashCount k, options and estimatedErrorRate. Counted bits cannot establish distinct application cardinality.

Keep four different quantities separate.

- options.errorRate is the requested sizing target.
- dimensions.estimatedErrorRate is the [finite model](sizing.md) at design load.
- conditionalErrorRate is the chance of a positive for a fresh uniform k-subset given the current b occupied bits.
- An observed false-positive rate is a measurement on a specific disjoint probe set.

Exactly C(b,k) of C(m,k) masks fit the occupied set. Require integer 0≤b≤m. Return zero below k. Otherwise multiply (b−i)/(m−i) for i=0 through k−1. At most 64 factors in [0,1] avoid huge coefficients. The full case is exactly one. Extremely small products may underflow to zero. Computing statistics takes O(k) and never scans the payload. The uniform probe model does not guarantee behavior on arbitrary inputs.
