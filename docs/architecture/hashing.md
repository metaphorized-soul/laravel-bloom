# xxh64-floyd-v1

IndexedHashGenerator::indexes takes [typed-v1](value-encoding.md) bytes and [subset-bound-v1](sizing.md) dimensions. The constructor requires 64-bit PHP and built-in xxh64 with the zero-seed empty digest ef46db3751d8e999. Hashes are for distribution only. They provide no security or anonymity.

For i=0…k−1 let j=m−k+i. Hash byte 03 (hex), the zero-based ordinal i in four unsigned big-endian bytes and the complete binary frame. Reduce the raw eight-byte xxh64 digest modulo j+1. If the result is already selected, append j instead. Otherwise append the result. Return positions in selection order.

Floyd's algorithm introduces a fresh upper endpoint each round. For ideal uniform draws any particular size-r subset of 0…j has probability 1/C(j+1,r) by induction. A subset excluding j can arise by drawing any of its r members last. A subset including j arises from its other r−1 members by drawing one of those members or j. Both give r equally weighted possibilities. Order itself need not be uniform. There are exactly k full-input hashes and zero retries. Even dense sampling terminates without a fallback. An internal sampler allows k=m for testing, whereas usable filter dimensions exclude this certain-positive case.

Fold unsigned big-endian 16-bit words from r=0 via (65536r+word) mod (j+1). The bound m≤2^47−1 keeps every intermediate below 2^63. For uniform 64-bit output residue counts differ by at most one, with relative deviation below 2^−17 at the maximum modulus. Statistical independence of domain-separated digests remains an assumption.

Work is O(k × frame length) with O(k) selected positions and one temporary prefixed frame. Preserve the exact profile, sizing policy, encoder, m, k, expected capacity, requested probability, bit order and format version. Never recalculate stored dimensions. Reject unsupported combinations or explicitly rebuild from authoritative values. No native RedisBloom compatibility is implied.
