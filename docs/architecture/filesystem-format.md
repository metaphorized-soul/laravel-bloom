# file-v1 binary layout

All offsets are zero-based bytes. All numeric fields are unsigned big-endian except the probability. No PHP serialization, native byte ordering or floating-point text. Scope key is lowercase hex SHA-256 of namespace bytes, one NUL and tenant bytes (empty for none). Directory names are s with the first 32 scope hex digits, then f with the first 32 lowercase SHA-256 hex digits of the case-sensitive FilterName. The full scope and logical name are verified. Reserved device names never become paths.

The committed file head is exactly 290 + 33 × ceil(payload bytes / 4096) bytes. Hard maximum 270626 bytes. Its presence in an active directory is the commit marker. No optional flags, extensions or extra fields.

| Offset | Length | Meaning |
| ---: | ---: | --- |
| 0 | 8 | ASCII BLMfile1 |
| 8 | 64 | standard:typed-v1:xxh64-floyd-v1:subset-bound-v1:msb0-v1:4096, right NUL padded |
| 72 | 64 | scope hex ASCII |
| 136 | 64 | FilterName bytes right NUL padded |
| 200 | 16 | random generation |
| 216 | 16 | random write revision |
| 232 | 1 | active bank 0 or 1 |
| 233 | 8 | capacity |
| 241 | 8 | IEEE 754 binary64 target, big-endian PHP pack E |
| 249 | 4 | usable bits m |
| 253 | 1 | hash count k |
| 254 | 4 | payload length B = ceil(m/8) |
| 258 | 33 per page | one selector byte 0 or 1 followed by raw 32-byte page digest |
| final 32 | 32 | raw SHA-256 of all preceding manifest bytes |

Validate length, magic, exact profile, manifest digest, canonical re-encoding, scope, folder, name, selectors and bank. FilterDimensions validates the stored shape and error bound. Never rerun the sizer to derive positions on reopen. Reject unsupported formats. The fixed format limits payload to 32 MiB or the smaller configured limit.

The active bank is the file named 0 or 1. It holds the generation as 16 raw bytes then two consecutive equal slots per page, total 16 + 2B. For page i, L = min(4096, B − 4096i). Read L bytes at 16 + 8192i + selector × L. Digest input is raw generation, i as four big-endian bytes and the selected L bytes. Concatenate selected slots for the canonical [msb0-v1 payload](bitset.md). Unused low bits in the last byte must be zero. Ignore inactive bytes. Occupancy is the popcount of selected bytes and has no stored field. No journal.

tests/Fixtures/file-v1.json stores exact head and data hex for nine deterministic images. The source and count fields select a zero-based case and prefix of rows in binary-v1.json. Namespace fixtures has no tenant. The name hashes to a deterministic fixture generation, then the generation hashes to its revision, both truncated to 16 raw bytes. Only test fixtures use deterministic IDs. Run python tests/reference_file.py to independently reconstruct and compare every byte. FileStoreTest installs and opens those images and compares the logical payload with StandardBloomFilter. Checksums detect accidental damage. They provide no authentication or rollback protection.

The six additional file-pages-v1.json images use explicitly validated dimensions for 4095, 4096, 4097 (both final selectors), 8192 and 9001 logical bytes. Run python tests/reference_pages.py to reconstruct them. Inactive slots deliberately contain nonzero data. Full verification applies to selected bytes only. No format change in BLOOM-006-R1.
