# ADR 2 — Portable indexing revised in The package

The original xxh64-double-v1 survives only in tests/Diagnostics and historical fixtures. It used two digests, coprime steps and bounded retries. Uniform marginal positions hid strong mask correlations. Reversing start and step direction preserves the same unordered arithmetic progression. With m possible starts and φ(m) permitted steps there are at most mφ(m) ordered choices, regardless of the original digests' entropy.

| m | k | coprime steps | ordered | distinct masks |
|---:|---:|---:|---:|---:|
|15|9|8|120|60|
|144|10|48|6912|3456|
|354|64|116|41064|20532|

These counts come from exhaustive enumeration. For two independent draws from the same mask distribution the equality probability is the sum of squared mask probabilities, at least the reciprocal of the count, with equality under uniformity. A fixed stored mask has its own probability. The uniform 1/60 example explains the scale of 3371 positives in 200000 probes. Even 20532 masks give a floor around 4.87e−5 under the independent same-law assumption, incompatible with 1e−50. Multiple stored masks can cover a probe through their union without any exact match.

Independent ordinal hashes with replacement simplify indexing but duplicates reduce effective k and make small-query masks variable. Rejection sampling distinct positions has variable work as density rises. Adopt [Floyd sampling](../reference/mathematics.md#xxh64-floyd-v1) with a full frame per ordinal for exactly k hashes, and [finite subset sizing](../reference/mathematics.md#subset-bound-v1). This costs more CPU than progression expansion. No adaptive or legacy production switch. Freeze the new pairing and retain the prior 64-bit arithmetic and typed framing.
