# Sizing, hashing and probability

- [subset-bound-v1](#subset-bound-v1)
- [typed-v1](#typed-v1)
- [xxh64-floyd-v1](#xxh64-floyd-v1)
- [Occupancy and probability](#occupancy-and-probability)
- [Packed payload — msb0-v1](#packed-payload--msb0-v1)
- [StandardBloomFilter](#standardbloomfilter)
- [Compatibility and membership diagnostics](#compatibility-and-membership-diagnostics)

## subset-bound-v1

The portable profile sizes a filter for n distinct typed values, requested rate p, m usable bits and k distinct positions. FilterDimensions::estimate(t) takes the number of distinct inputs supplied by the caller. It returns zero at t=0. Insertion attempts and observed positives are separate quantities.

### Finite probability model

Assume each item independently chooses a uniformly random k-subset. Given b occupied bits, a fresh probe succeeds with probability C(b,k)/C(m,k), zero for b<k. Evaluate as a product of k ratios (b-i)/(m-i) or sum their logs. For one item b=k, so the model gives exactly 1/C(m,k). Choose the first m from 2 through 128 whose central binomial coefficient meets the target with k=floor(m/2). That coefficient maximizes mask diversity at each m.

For t≥2 the expected marginal occupancy is q=1−(1−k/m)^t. The estimator uses q^k as a conservative upper bound in the ideal model. To see why, fix the k probe bits. In each insertion, conditioning on one specified bit being absent gives a uniform k-subset of the remaining bits. Couple by replacing that bit if selected with a random unused one. This can only increase coverage of other probe bits. Applying this independently to every insertion shows that coverage of one bit conditioned on all the others being covered is at most q. Multiply along the conditional chain. This argument needs independent uniform masks. It does not establish independence of hash outputs.

The exact unconditional probability averages C(b,k)/C(m,k) over the entire occupancy distribution. Substituting the mean b into this nonlinear function is generally wrong. A specific populated filter can exceed the requested rate. The historical conventional estimate (1−exp(−kt/m))^k ignores finite draws and is retained for comparison only.

### Sizing and limits

For n≥2 invert the bound for each k from 1 through 64. Use m=max(k+1,ceil(k/[1−(1−p^(1/k))^(1/n)])). Choose the smallest m, then lower k for ties. This adds roughly k/2 bits to the continuous inverse for fixed k at large n. No blanket percentage is added. Require ln(estimate) ≤ ln(p)+1e−12 for constructed dimensions. Use log1p and expm1 to protect small differences. Check finite range before casting. At extreme loads saturation to one or underflow to zero is possible. Counts above 2^53 may round together in the floating estimate.

Use 64-bit PHP. Both n and m are capped at 2^47−1. Validate 1≤k<m. Allocation is floor((m−1)/8)+1 bytes with trailing padding excluded from indexing. Sizing uses bounded computation and constant space without allocation proportional to capacity. Drivers must separately enforce memory budgets.

FilterOptions still accepts finite 0<p<1. This portable policy accepts 1e−9≤p<1 subject to size limits. The floor is an engineering support decision. Limit the target to roughly 30 bits of surprise (the tightest whole decimal decade within 30 bits), leaving over 34 bits of headroom relative to a single 64-bit output and keeping typical optimal k around 30 or less. Even one item at the floor has C(33,16)=1,166,803,110 potential masks. A full frame per ordinal avoids an explicit single-digest bottleneck, but related non-cryptographic hashes do not imply 64k independent bits. The floor is neither a theoretical cutoff nor an empirical certification. At 1e−9 even 100 expected hits need 100 billion probes. Lower targets such as 1e−30, 1e−50 and the smallest positive double fail explicitly. Native engines need their own policy.

## typed-v1

TypedValueEncoder emits one ASCII tag, four unsigned big-endian bytes of payload length, then the exact payload. Tag s (73 hex) preserves arbitrary PHP string bytes including NUL, invalid UTF-8, UUID text and whitespace. Tag i (69 hex) uses decimal ASCII with a minus only for negative integers and no redundant zeros. Integer 1 is 690000000131 and string "1" is 730000000131. Empty string is 7300000000.

Four bytes keep the frame compact while covering payloads up to 2^32−1 bytes. Reject larger values or lengths above PHP_INT_MAX−5 before packing. Callers must still budget memory for input and output. Encoding takes linear time and space. Reject every other type including booleans and Stringable with InvalidArgumentException. No automatic normalization or coercion.

Use a new ID for any representation change. Composite encoding is deferred. Ordinary PHP arrays can already have lost duplicate keys or coerced numeric keys before the encoder sees them. A future codec needing duplicate detection must accept ordered pairs before map construction and specify canonical key ordering and framing.

## xxh64-floyd-v1

IndexedHashGenerator::indexes takes [typed-v1](#typed-v1) bytes and [subset-bound-v1](#subset-bound-v1) dimensions. The constructor requires 64-bit PHP and built-in xxh64 with the zero-seed empty digest ef46db3751d8e999. Hashes are for distribution only. They provide no security or anonymity.

For i=0…k−1 let j=m−k+i. Hash byte 03 (hex), the zero-based ordinal i in four unsigned big-endian bytes and the complete binary frame. Reduce the raw eight-byte xxh64 digest modulo j+1. If the result is already selected, append j instead. Otherwise append the result. Return positions in selection order.

Floyd's algorithm introduces a fresh upper endpoint each round. For ideal uniform draws any particular size-r subset of 0…j has probability 1/C(j+1,r) by induction. A subset excluding j can arise by drawing any of its r members last. A subset including j arises from its other r−1 members by drawing one of those members or j. Both give r equally weighted possibilities. Order itself need not be uniform. There are exactly k full-input hashes and zero retries. Even dense sampling terminates without a fallback. An internal sampler allows k=m for testing, whereas usable filter dimensions exclude this certain-positive case.

Fold unsigned big-endian 16-bit words from r=0 via (65536r+word) mod (j+1). The bound m≤2^47−1 keeps every intermediate below 2^63. For uniform 64-bit output residue counts differ by at most one, with relative deviation below 2^−17 at the maximum modulus. Statistical independence of domain-separated digests remains an assumption.

Work is O(k × frame length) with O(k) selected positions and one temporary prefixed frame. Preserve the exact profile, sizing policy, encoder, m, k, expected capacity, requested probability, bit order and format version. Never recalculate stored dimensions. Reject unsupported combinations or explicitly rebuild from authoritative values. No native RedisBloom compatibility is implied.

## Occupancy and probability

FilterStatistics records dimensions, encoderId, occupiedBitCount and occupancy b/m. PROFILE, POLICY and BIT_ORDER identify the portable formats. dimensions exposes bitCount m, byteCount, hashCount k, options and estimatedErrorRate. Counted bits cannot establish distinct application cardinality.

Keep four different quantities separate.

- options.errorRate is the requested sizing target.
- dimensions.estimatedErrorRate is the [finite model](#subset-bound-v1) at design load.
- conditionalErrorRate is the chance of a positive for a fresh uniform k-subset given the current b occupied bits.
- An observed false-positive rate is a measurement on a specific disjoint probe set.

Exactly C(b,k) of C(m,k) masks fit the occupied set. Require integer 0≤b≤m. Return zero below k. Otherwise multiply (b−i)/(m−i) for i=0 through k−1. At most 64 factors in [0,1] avoid huge coefficients. The full case is exactly one. Extremely small products may underflow to zero. Computing statistics takes O(k) and never scans the payload. The uniform probe model does not guarantee behavior on arbitrary inputs.

## Packed payload — msb0-v1

BinaryBitSet::create(bitCount, maxBytes) allocates one zero-filled PHP string of intdiv(bitCount−1,8)+1 bytes. Number bytes in sequence starting at zero. Position i selects byte intdiv(i,8) and mask 0x80 >> (i % 8). Thus 0, 1, 2 and 7 select 80, 40, 20 and 01 hex. Position 8 starts the next byte. Final unused low bits are zero and inaccessible. Host integer endianness is irrelevant.

| Usable bits | Positions | Hex |
|---:|---|---|
|8|none|00|
|8|0,2,7|A1|
|8|0 through 7|FF|
|16|0,7,8,15|8181|
|9|0,8|8080|
|13|0,7,8,12|8188|

Use test and set for one position. testAll and setMany accept arrays of up to 64 positions, ignoring keys. Require actual integers in [0,bitCount) even for weak PHP callers. Validate the whole array before any mutation or early lookup exit. Duplicates are harmless. Empty testAll is true and empty setMany is false. Writes return whether anything changed. String offsets are updated directly. Each transition increments occupiedBitCount once. bitCount, byteCount and occupiedBitCount are constant-time reads. Each aggregate takes O(number of positions).

### Budget and restoration

Use a positive integer maxBytes. Both low-level factories and StandardBloomFilter::create default to 8 MiB per payload. This accommodates the default 179722 bytes and a million-item example while bounding accidental allocations on shared hosts. Pass maxBytes: 2097152 for a 2 MiB cap. On 64-bit PHP the 2^47−1 bit ceiling implies at most 2^44 bytes, within string length arithmetic. The budget check precedes allocation. For positive memory_limit, create also reserves 4 MiB above allocator usage for runtime work. Neither check guarantees memory availability. Account separately for inputs, results, multiple instances and allocator overhead. Out-of-memory errors can be fatal.

bytes() and filter snapshot() return binary strings by value. PHP may share the buffer until either side changes. Retaining a snapshot or imported payload can require another payload-sized allocation on write. Ordinary writes need no full-string reconstruction.

BinaryBitSet::fromBytes(bitCount, bytes, maxBytes) requires a positive supported integer size, an actual string of exactly the computed length within budget, and zero padding. InvalidConfiguration rejects bad values. 8080 passes for nine bits but 8081 fails. FFF8 passes for thirteen while FFFF fails. Restoration counts set bits through 64 KiB chunks and 256-bin byte histograms in linear time with bounded scratch space. The caller already owns the input buffer.

This checks shape only. A changed usable bit can still pass validation. The raw bytes lack identity, readiness, version envelope and integrity protection. No high-level filter import exists. See [future storage](storage-formats.md#storage-rules).

## StandardBloomFilter

The [standalone example](../../README.md) creates an empty object. create(FilterName, FilterOptions, maxBytes) defaults to 100000 expected distinct inputs and 0.001 target. Names label independent objects. The private constructor verifies the storage length. No registry, lifecycle operations, raw filter import or item deletion are available.

Each instance reuses the [typed-v1 encoder](#typed-v1), [xxh64-floyd-v1 generator](#xxh64-floyd-v1) and [subset-bound-v1 dimensions](#subset-bound-v1). Before mutating, add encodes a string or integer and generates all positions. It returns Insertion::Changed for any newly set bit or Unchanged when all were set. check returns Membership::DefinitelyAbsent for any zero or PossiblyPresent for all ones. mightContain delegates to the enum. Invalid inputs raise InvalidArgumentException. Invalid dimensions and budgets raise InvalidConfiguration. Local operations never fabricate Unknown or hide exceptions.

addMany, checkMany and mightContainMany consume iterables incrementally. Each returns a zero-based list of the corresponding single-operation results, preserving repeats and ignoring keys. Empty input yields []. Results use linear memory. Batches are sequential and non-atomic. On an exception earlier writes remain, the failing item is not applied and no partial result list is returned.

info() exposes immutable name and options with no administrative capabilities. statistics() gives an immutable [occupancy snapshot](#occupancy-and-probability). snapshot() deliberately exposes [raw bytes](#packed-payload--msb0-v1) by value.

BitStorage groups testAll and setMany per item. Future portable stores can coordinate an entire operation remotely. They must keep errors distinct from absence and report accurate occupancy for this engine. Raw export stays outside BitStorage. Native RedisBloom can implement Filter directly without these statistics or bit operations.

## Compatibility and membership diagnostics

Run composer test on 64-bit PHP. tests/Fixtures/portable-v1.json preserves typed-v1 bytes, the original 70 unsigned reductions, 18 progression vectors and nine conventional sizing examples. The historical PHP implementation is test-only. floyd-v1.json freezes the same 18 frames with m, k, ordered positions and per-ordinal hex digests plus 12 revised sizing cases.

Use Python 3.13 with xxhash 4.1.0 in isolation for optional verification. Run python tests/reference.py first, then python tests/reference_r1.py. The latter reuses checked frames, uses unbounded modulo and combinations, searches all k with 90-digit Decimal arithmetic and enumerates historical masks. Add --probe for the revised integer and prefix trials. Add --cost with bench output on standard input to count historical retries. Use --write only for reviewed fixture creation. Never replace historical answers to hide a mismatch.

Run php -n tests/Diagnostics/study.php with baseline for four integer cases, study for five families across 40 shapes or bench for five timing samples. Accuracy rows show profile, capacity, target, bits, k, estimate, family, occupancy, probes, false positives and observed rate. Each PHP trial rechecks every insertion. Bench rows show profile, capacity, target, bits, k, median milliseconds per 5000, sequences/second and incremental peak PHP bytes. Diagnostics use test-only byte strings and no persistent storage. Local observations are recorded in the the current profile reports.
