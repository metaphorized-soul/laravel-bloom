# Filesystem storage

- [FileStore](#filestore)
- [Coordination](#coordination)
- [file-v1 binary layout](#file-v1-binary-layout)
- [Publication and recovery](#publication-and-recovery)

## FileStore

Use a dedicated private local directory on a volume with [reliable locks](#coordination) and atomic rename. The path must remain stable across deployments. A different path, application namespace or trusted tenant selects a different store. Configure these server-side. Scope components are 1–128 ASCII letters, digits, underscores or hyphens. Omitted tenant means no tenant. Namespace defaults to default in standalone PHP.

```php
<?php
require 'vendor/autoload.php';

use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;

$options = new FileStoreOptions(
    path: '/srv/example/private/bloom',
    namespace: 'example',
    tenant: 'west',
);
$store = new FileStore($options);
$name = new FilterName('users');
$filter = $store->getOrCreate($name, new FilterOptions(['capacity' => 100000]));
$filter->add('john@example.com');
$possible = (new FileStore($options))->open($name)->mightContain('john@example.com');
```

In another process use open with the same scope. Create rejects existing names. Compatible getOrCreate compares capacity and binary64 probability. Open, exists and compatible getOrCreate validate the manifest, identity, exact bank length and generation prefix. These certify structural presence only. They can succeed with an unrelated damaged page. Missing active data in an existing directory raises a storage exception. No damaged generation is reinitialized. Names, statistics and lifecycle operations still scan the complete selected payload. A handle lookup verifies metadata, file length, generation and all requested pages, even after observing a zero. Untouched corruption may remain undetected until full verification. Reuse a handle for multiple lookups. info is metadata only. Statistics derives occupancy by scanning committed bytes. FileStore::FORMAT is file-v1.

Discovery returns FilterName objects in ascending byte order. Missing names raise FilterNotFound on open. Corruption, storage and lock failures propagate. FilterInfo advertises clear, delete and rebuild. Clear retains dimensions. Delete retires the name. Rebuild streams values into a private packed image. After any successful replacement reopen the name. Ordinary insertions keep handles valid. No individual removal.

### Laravel

The default remains memory. For a new install set BLOOM_DRIVER=file or use the explicit store. If a previously published drivers map omits file, add the entry from config/bloom.php. Rebuild cached configuration and restart long-lived workers.

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

Bloom::driver('file')->getOrCreate('users')->add('john@example.com');
// In another request
$possible = Bloom::driver('file')->filter('users')->mightContain('john@example.com');
```

Multiple configured names with identical path, namespace and tenant deliberately share membership. Use distinct namespaces for isolation. No Laravel application name is inferred. Consistently configure limits across processes. Driver resolution is lazy and provider registration never creates directories. The facade and scoped managers retain their existing lifetimes. Scope reset drops memory stores while committed files persist.

### Bounds

| Constructor option | Laravel key | Default | Maximum |
| --- | --- | ---: | ---: |
| maxFilterBytes | max_filter_bytes | 8388608 | 33554432 |
| maxFilters | max_filters | 1024 | 10000 |
| batchSize | batch_size | 1024 | 4096 |
| lockTimeoutMs | lock_timeout_ms | 5000 | 600000 |

All budgets are positive integers. Enforce count at creation and length before payload allocation. No automatic eviction. A transaction holds at most 512 distinct pages (2 MiB logical bytes). For larger filters the effective block size is min(batch_size, floor(512 / hash_count)). Every item commits as a whole. Before each block the driver estimates pages as min(total pages, items × hash count). A positive PHP memory limit must leave 10 KiB per estimated page plus 4 MiB above allocator usage. This allows for rounded strings, page and dirty arrays, digest and manifest copies and block results. MemoryLimitExceeded rejects insufficient room. Unlimited PHP memory still has the 512-page ceiling. Large strings and the returned list can exceed the reserve. This guard cannot guarantee total process memory. Keep caller values, returned lists, number of scopes and concurrent builds bounded separately. Creation and rebuild allocate one packed payload plus scratch, subject to BinaryBitSet headroom checks. Allocation failure and quota exhaustion remain possible. See [hosting](../deployment/shared-hosting.md) and [format](#file-v1-binary-layout).

### Explicit integrity check

```php
$store->verify($name);
```

FileStore::verify(FilterName) returns void on success. It validates the manifest, generation and every selected page including padding under one shared lock. It throws FilterNotFound for absence and StorageFailure or a subclass for storage errors. It checks a snapshot in time. The next operation revalidates identity and affected pages. A cold open plus check reads the complete manifest twice. Its 33-byte entry per page makes that work proportional to total page count, even for a single lookup. Reuse a handle to avoid one structural read. No cross-process cache is assumed.

## Coordination

One persistent scope.lock per application and tenant directory survives all lifecycle changes. Shared flock guards lookup, metadata, statistics, discovery and open. Exclusive flock guards creation, getOrCreate, write blocks, replacement publication, deletion and scratch cleanup. All participants must cooperate. Only one lock is needed. This bounds lock files by trusted scopes and serializes writers even for different names in one scope. Quiesce all users before retiring an entire scope. Never rotate or unlink live locks.

Nonblocking acquisition retries after 2 ms sleeps against hrtime. Default wait budget 5000 ms. Scheduling and filesystem calls can extend elapsed time. LockTimeout signals contention. Other coordination failures raise StorageFailure. Locks and streams release in finally. The timeout does not limit running callbacks or disk operations. Use local filesystems with verified PHP flock semantics. No NFS, remote wrappers, distributed coordination or guarantees with thread-only locking.

An insertion block reads current slots under lock, applies ordered updates in memory, writes changed pages to the opposite slots, flushes and syncs data, then publishes the complete manifest. Every successful nonempty write block advances revision, including duplicates. Readers cannot see half a mask. Results preserve repeated inputs and duplicate keys. Iterators run outside locks. Blocks commit separately. An exception discards the response list. Earlier blocks can remain committed and buffered values can be lost. Do not depend on immediate visibility inside a generator.

Rebuild snapshots generation and revision under a shared lock. The source runs unlocked. Revalidate both under the exclusive lock before publishing. Concurrent writes, deletion or replacement cause LifecycleConflict. A stale handle raises StaleFilterHandle even after recreation. Retry a conflicted rebuild from fresh authoritative data. Changes to a database before or during the source snapshot require application coordination.

## file-v1 binary layout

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

The active bank is the file named 0 or 1. It holds the generation as 16 raw bytes then two consecutive equal slots per page, total 16 + 2B. For page i, L = min(4096, B − 4096i). Read L bytes at 16 + 8192i + selector × L. Digest input is raw generation, i as four big-endian bytes and the selected L bytes. Concatenate selected slots for the canonical [msb0-v1 payload](mathematics.md#packed-payload--msb0-v1). Unused low bits in the last byte must be zero. Ignore inactive bytes. Occupancy is the popcount of selected bytes and has no stored field. No journal.

tests/Fixtures/file-v1.json stores exact head and data hex for nine deterministic images. The source and count fields select a zero-based case and prefix of rows in binary-v1.json. Namespace fixtures has no tenant. The name hashes to a deterministic fixture generation, then the generation hashes to its revision, both truncated to 16 raw bytes. Only test fixtures use deterministic IDs. Run python tests/reference_file.py to independently reconstruct and compare every byte. FileStoreTest installs and opens those images and compares the logical payload with StandardBloomFilter. Checksums detect accidental damage. They provide no authentication or rollback protection.

The six additional file-pages-v1.json images use explicitly validated dimensions for 4095, 4096, 4097 (both final selectors), 8192 and 9001 logical bytes. Run python tests/reference_pages.py to reconstruct them. Inactive slots deliberately contain nonzero data. Full verification applies to selected bytes only.

## Publication and recovery

Require reliable same-directory replacement of a closed file and atomic directory rename within one volume. A fresh filter is built under stage then renamed to its final directory. Delete renames the complete directory to stage before reclaiming it. Only known internal files under that reserved directory are removed. The next create or delete reclaims abandoned stage data. No recursive removal. The stable lock remains.

For ordinary writes only inactive slots change. A replacement writes the opposite bank, verifies its pages and switches the manifest before removing the retired bank. Checked full-write loops reject zero progress. Flush and fsync changed data and pending manifest separately. Rename pending over head for commit. Readers use only head. No replay or log compaction. A killed worker can leave unselected bytes, a pending file or a spare bank. They are ignored and reused or reclaimed on the next corresponding publication. Repeated opens have identical logical results.

Before publication a process interruption preserves the old committed view. After publication the new view can exist without an acknowledgement. I/O failure during cleanup, unlock or close can also leave the caller uncertain. Reopen and verify, consult authoritative records and retry idempotently as appropriate. Never select a retired bank on validation failure. CorruptFilter and UnsupportedStorageFormat extend StorageFailure. Keep chained causes private.

A missing active bank or head inside a filter directory is an error. Losing the whole directory, mount or scope cannot be distinguished from absence without external records. Open expected filters explicitly, guard mount identity operationally and avoid getOrCreate as a health check. A newly created empty filter says nothing about preexisting application data.

The model covers normal exit and abrupt process death on a healthy local filesystem. Directory entries are not independently synced. There is no promise for power loss, controller caches, malicious edits, directory loss or broken rename semantics. Quiesce all users for a consistent full snapshot. Restore into a separate private path, verify every filter and reconcile later writes before switching traffic. For damaged data isolate the directory and repopulate a fresh scope from authoritative records. Do not copy a changing set of files as a guaranteed backup.

### Ambiguous completion

Before the manifest rename the candidate is unpublished. After a successful rename the new state is authoritative even if a later unlink, close or unlock fails. If rename throws, callers cannot infer which state won. The driver preserves both banks and propagates StorageFailure. It never rolls back or removes the candidate on that exception. The next verified replacement may reuse the opposite bank. Pending files are disposable at the next locked publication. Creation and deletion commit at the directory rename, independently of manifest construction and later cleanup.

Reopen and call verify before deciding how to reconcile uncertain writes. For uncertain deletion, check existence first. A stage containing unknown entries or an invalid surviving head is rejected before cleanup. A valid staged head must match the configured scope and reference a correctly sized bank. After interruption with no head, the remaining reserved scratch names belong exclusively to this application. Never mix user files with this tree. An unexpected stage requires operator inspection with all users stopped.
