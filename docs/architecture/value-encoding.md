# Proposed typed encoding

ValueEncoder.id identifies an immutable schema and version. Store it with each generation and reject mismatches. Encode each value with a distinct type tag, unsigned big-endian byte length and payload. Reject lengths outside the chosen wire width. Strings preserve all bytes including NUL, empty input and UUID spelling. Integers use canonical signed decimal ASCII without redundant zeros or plus signs.

Integer 1 differs from string "1". Integer 0 differs from "0" and "". Reject true in the default string/integer encoder. An explicit boolean codec must distinguish it from "true" and 1. No automatic coercion, trimming, case folding or Unicode normalisation. Use the same versioned custom encoder on every read and write.

Composite codecs must identify list versus map, frame counts and every key and value recursively, preserve list order and sort maps by encoded key bytes. Reject duplicate keys before PHP array coercion, cycles and unsupported types. Define depth and byte limits. Never use PHP serialize or unserialize. Feed the resulting bytes to [index generation](../decisions/002-hashing.md) or native commands.
