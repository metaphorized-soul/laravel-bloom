# FileStore

Use a dedicated private local directory on a volume with [reliable locks](filesystem-locking.md) and atomic rename. The path must remain stable across deployments. A different path, application namespace or trusted tenant selects a different store. Configure these server-side. Scope components are 1–128 ASCII letters, digits, underscores or hyphens. Omitted tenant means no tenant. Namespace defaults to default in standalone PHP.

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

## Laravel

The default remains memory. For a new install set BLOOM_DRIVER=file or use the explicit store. If a previously published drivers map omits file, add the entry from config/bloom.php. Rebuild cached configuration and restart long-lived workers.

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

Bloom::driver('file')->getOrCreate('users')->add('john@example.com');
// In another request
$possible = Bloom::driver('file')->filter('users')->mightContain('john@example.com');
```

Multiple configured names with identical path, namespace and tenant deliberately share membership. Use distinct namespaces for isolation. No Laravel application name is inferred. Consistently configure limits across processes. Driver resolution is lazy and provider registration never creates directories. The facade and scoped managers retain their existing lifetimes. Scope reset drops memory stores while committed files persist.

## Bounds

| Constructor option | Laravel key | Default | Maximum |
| --- | --- | ---: | ---: |
| maxFilterBytes | max_filter_bytes | 8388608 | 33554432 |
| maxFilters | max_filters | 1024 | 10000 |
| batchSize | batch_size | 1024 | 4096 |
| lockTimeoutMs | lock_timeout_ms | 5000 | 600000 |

All budgets are positive integers. Enforce count at creation and length before payload allocation. No automatic eviction. A transaction holds at most 512 distinct pages (2 MiB logical bytes). For larger filters the effective block size is min(batch_size, floor(512 / hash_count)). Every item commits as a whole. Before each block the driver estimates pages as min(total pages, items × hash count). A positive PHP memory limit must leave 10 KiB per estimated page plus 4 MiB above allocator usage. This allows for rounded strings, page and dirty arrays, digest and manifest copies and block results. MemoryLimitExceeded rejects insufficient room. Unlimited PHP memory still has the 512-page ceiling. Large strings and the returned list can exceed the reserve. This guard cannot guarantee total process memory. Keep caller values, returned lists, number of scopes and concurrent builds bounded separately. Creation and rebuild allocate one packed payload plus scratch, subject to BinaryBitSet headroom checks. Allocation failure and quota exhaustion remain possible. See [hosting](../deployment/shared-hosting.md) and [format](filesystem-format.md).

## Explicit integrity check

```php
$store->verify($name);
```

FileStore::verify(FilterName) returns void on success. It validates the manifest, generation and every selected page including padding under one shared lock. It throws FilterNotFound for absence and StorageFailure or a subclass for storage errors. It checks a snapshot in time. The next operation revalidates identity and affected pages. A cold open plus check reads the complete manifest twice. Its 33-byte entry per page makes that work proportional to total page count, even for a single lookup. Reuse a handle to avoid one structural read. No cross-process cache is assumed.
