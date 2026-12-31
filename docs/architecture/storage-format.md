# Storage rules

[File-v1](filesystem-format.md) is the first implemented container. It uses fixed-width and NUL-separated identities with SHA-256 path mapping and a separate atomic manifest. [Recovery](filesystem-recovery.md) covers interruption. The following are general design guidelines for other backends.

The package defines the raw [msb0-v1 payload](bitset.md) only. Its final byte may have unused zero low bits. Restore exact stored dimensions after verifying the envelope. Never recalculate dimensions or trust raw bytes alone.

FilterName preserves case and matches ASCII [A-Za-z0-9][A-Za-z0-9_-]{0,63} across all platforms. Bind the authenticated tenant and application namespace separately from the logical name. Length-frame each component and encode the tuple as lowercase hex with a fixed safe prefix. Bound backend lengths and reject overflow. Use binary SQL comparisons and bound parameters in fixed tables, safe filenames under a trusted root and fixed Redis commands with separate key arguments. Never interpret logical names as paths, SQL identifiers or commands.

Define a portable header with magic, format version, algorithm and revision, encoder ID, index profile ID, sizing policy ID, capacity, error rate, dimensions, byte and bit order, generation, readiness, payload length and checksum. Specify numeric wire encodings and fixtures before persistence. Validate lengths against configured bounds before reading or allocating. Reject unsupported versions, mismatches, checksum failures, missing chunks and truncation explicitly. Never decode PHP objects from storage.

Build replacements privately, capture concurrent changes by replay or dual writes, fence writers at cutover and atomically switch the active generation after validation. Retain old data until readers drain. Recover from a crash using the last verified committed generation or fail closed to unknown. Changing driver settings does not migrate data. Require explicit verified conversion or repopulation from authoritative values across incompatible formats.

The [database-v1 format](database-format.md) stores a canonical descriptor and checksummed binary pages.
