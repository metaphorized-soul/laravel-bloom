# Packed payload — msb0-v1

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

## Budget and restoration

Use a positive integer maxBytes. Both low-level factories and StandardBloomFilter::create default to 8 MiB per payload. This accommodates the default 179722 bytes and a million-item example while bounding accidental allocations on shared hosts. Pass maxBytes: 2097152 for a 2 MiB cap. On 64-bit PHP the 2^47−1 bit ceiling implies at most 2^44 bytes, within string length arithmetic. The budget check precedes allocation. For positive memory_limit, create also reserves 4 MiB above allocator usage for runtime work. Neither check guarantees memory availability. Account separately for inputs, results, multiple instances and allocator overhead. Out-of-memory errors can be fatal.

bytes() and filter snapshot() return binary strings by value. PHP may share the buffer until either side changes. Retaining a snapshot or imported payload can require another payload-sized allocation on write. Ordinary writes need no full-string reconstruction.

BinaryBitSet::fromBytes(bitCount, bytes, maxBytes) requires a positive supported integer size, an actual string of exactly the computed length within budget, and zero padding. InvalidConfiguration rejects bad values. 8080 passes for nine bits but 8081 fails. FFF8 passes for thirteen while FFFF fails. Restoration counts set bits through 64 KiB chunks and 256-bin byte histograms in linear time with bounded scratch space. The caller already owns the input buffer.

This checks shape only. A changed usable bit can still pass validation. The raw bytes lack identity, readiness, version envelope and integrity protection. No high-level filter import exists. See [future storage](storage-format.md).
