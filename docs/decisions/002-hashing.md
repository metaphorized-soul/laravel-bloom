# ADR 2 — Portable indexing direction

Accepted constraint: the foundation does no sizing arithmetic and requires no 64-bit runtime. Require 64-bit PHP for the planned portable indexing engine to hold unsigned 32-bit words and bounded intermediate sums. Check PHP_INT_SIZE at that boundary. Revisit before freezing the wire format.

Proposed for BLOOM-002: hash binary-safe, framed encoder output with two domain-separated xxh64 inputs using PHP hash. Verify availability. Non-cryptographic indexing is for distribution, never security. Double hashing saves repeated digest computation. Read raw digest bytes as big-endian unsigned 32-bit halves. Reduce incrementally without casting unsigned 64-bit values to signed integers. Derive a nonzero step coprime to the bit count, handling one bit separately. Advance by modular addition with a subtraction guard to prevent signed overflow.

Bound rounded bit counts, index counts and byte lengths before casts, multiplication or allocation. Reject unrepresentable sizing and backend limits. Version the digest, domain tags, reduction, step rule and bit order together. Freeze vectors for empty, NUL, high-bit, UTF-8 and integer inputs including bytes, digest, indexes and bitmap across Windows and Linux. Portable backends must agree or reject the version. Native BF commands make no bit compatibility promise.
