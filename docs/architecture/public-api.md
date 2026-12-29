# Public API

## Implemented standalone membership

[StandardBloomFilter::create](standard-bloom-filter.md) accepts a name, optional options and optional integer maxBytes. Use add, check, mightContain and their Many variants for membership. info returns FilterInfo, statistics returns FilterStatistics and snapshot returns raw bytes by value. No name resolution is involved.

## Implemented primitives

See the [standalone example](../../README.md). FilterSizer::calculate(FilterOptions) returns readonly FilterDimensions with options, bitCount, byteCount, hashCount, estimatedErrorRate and estimate(distinctCount). TypedValueEncoder implements ValueEncoder. IndexedHashGenerator::indexes accepts encoded bytes and a validated FilterDimensions and returns a non-empty ordered list of integers. The load estimate is exact for one draw under the ideal subset model and an upper bound for multiple insertions under that model. Unsupported dimensions, negative loads and incompatible hashing environments throw InvalidConfiguration. FilterInfo reports each capability once in first-seen order.

## Implemented named PHP filters

[MemoryStore](memory-driver.md) implements FilterStore plus optional FilterDiscovery, ClearFilter, DeleteFilter and RebuildFilter. Its MemoryFilter return type is a Filter with guarded statistics. Handle operations can throw StaleFilterHandle or LifecycleConflict. Store limits raise MemoryLimitExceeded.

```php
use SunnyNath\Bloom\Core\Contracts\FilterStore;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

function provision(FilterStore $store): void
{
    $name = new FilterName('users');
    $store->create($name, new FilterOptions(['capacity' => 100000]));
    $filter = $store->open($name);
    $filter->add('john@example.com');
    $result = $filter->check('john@example.com');
}
```

## [Laravel manager and facade](laravel-integration.md)

Use driver(name) for a configured store or defaultStore() for the default. Both support create, getOrCreate, open, filter, exists, names, clear, delete and rebuild.

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$filter = Bloom::create('users', ['capacity' => 100000, 'error_rate' => 0.001]);
$filter->add('john@example.com');
$filter->mightContain('john@example.com');
$emails = ['alice@example.com'];
$filter->addMany($emails);
$filter->mightContainMany($emails);
$filter->info();
Bloom::filter('users');
Bloom::driver('memory')->open('users');
```

## Contract rules

- FilterOptions accepts only integer capacity from 1 to PHP_INT_MAX and finite float error_rate in (0,1), defaulting to 100000 and 0.001. InvalidConfiguration rejects coercion, null and unknown keys. Sizing must separately check derived limits before allocation. InvalidFilterName rejects names outside the [storage grammar](storage-format.md).
- FilterStore.create exclusively creates or throws FilterAlreadyExists. open (Laravel filter) resolves or throws FilterNotFound. Call getOrCreate explicitly to race safely on creation and compare capacity, probability, algorithm, encoding and format with the winner. Throw IncompatibleConfiguration on mismatch.
- Filter.info returns a FilterInfo snapshot of name, options and supported Capability values. Check supports before dispatching an optional operation. ClearFilter.clear retains configuration with empty membership. DeleteFilter.delete removes membership and metadata. RebuildFilter.rebuild publishes a complete replacement atomically. Each operates on an existing scoped name or throws FilterNotFound. Reject stale handles after replacement. Remove is reserved for future safe entry removal.
- Dispatchers throw UnsupportedCapability for unavailable operations. Backend failures throw StorageFailure with previous set and a redacted message, except for indeterminate outcomes described in [correctness](correctness.md). Catch BloomException for package errors. Never expose chained diagnostics to clients. ValueEncoder rejects unsupported values with InvalidArgumentException.

## Persistent PHP filters

[FileStore](filesystem-driver.md) accepts FileStoreOptions and implements FilterStore, FilterDiscovery, ClearFilter, DeleteFilter and RebuildFilter. FileFilter implements Filter with statistics. FileStore::FORMAT identifies the container. LockTimeout, UnsupportedStorageFormat and CorruptFilter extend StorageFailure. Use [explicit lifecycle coordination](filesystem-locking.md).

FileStore::verify(FilterName): void checks all selected pages in one shared lock. Opening, exists and getOrCreate perform structural checks. See [file verification](filesystem-driver.md#explicit-integrity-check).

DatabaseStore implements named storage, discovery, clear, delete and rebuild. DatabaseStore::verify(FilterName) performs a full scan.
