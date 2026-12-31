# Contracts and driver extensions

- [Package boundaries](#package-boundaries)
- [Membership guarantees](#membership-guarantees)
- [Public API](#public-api)
- [Backend responsibilities](#backend-responsibilities)
- [Driver extensions](#driver-extensions)
- [Compatibility plan](#compatibility-plan)

## Package boundaries

SunnyNath\Bloom\Core owns contracts, enums, exceptions and value objects. PHP alone loads them. See [ADR 1](../decisions/001-boundaries.md).

[StandardBloomFilter](mathematics.md#standardbloomfilter) connects calculated dimensions and typed encoding to Floyd positions and the BitStorage aggregate contract. [BinaryBitSet](mathematics.md#packed-payload--msb0-v1) supplies instance-local packed bytes. tests/Fixtures freezes the layout across runtimes.

[MemoryStore](storage-formats.md#named-memory-filters) owns named generations. MemoryFilter validates handle lifetime before delegating to StandardBloomFilter. FilterDiscovery is optional alongside the existing lifecycle interfaces. See [ADR 3](../decisions/003-memory-generations.md).

[FileStore](filesystem.md#filestore) supplies persistent local storage through shadow pages and atomic publication. [ADR 5](../decisions/005-file.md) explains the design. PortableKernel shares membership operations with StandardBloomFilter.

Integration and backends

- Drivers/Database supplies PDO persistence. [Drivers/Redis](redis.md) supplies scripted bitmap operations. [Drivers/RedisBloom](redisbloom.md) uses native server commands and separate metadata. Third parties inject a FilterStore scoped to a backend and tenant. No global registry.
- [Laravel](laravel.md#laravel-integration) registers a scoped manager and default store with application-wide factory registration. See [scope boundaries](laravel.md#laravel-scope-and-ownership).
- Health probes will report reachability separately from generation readiness and source checkpoints. Keep probes outside the membership interface.

## Membership guarantees

Memory handles refer to one [generation](storage-formats.md#memory-lifecycle). Deletion, successful replacement or loss of the owning store raises StaleFilterHandle on subsequent use. Reopen explicitly after replacement. Reads during rebuild still reflect the original generation. Same-name writes raise LifecycleConflict until completion. A fresh store cannot infer whether an external record exists.

The local [standard filter](mathematics.md#standardbloomfilter) starts empty. Only successful additions set bits. Every acknowledged value remains possibly present while the same instance is intact. Capacity is soft. Additional writes continue without resizing, clearing or dropping values. Saturation makes every valid lookup positive and every further insertion unchanged. See [occupancy](mathematics.md#occupancy-and-probability) for how to interpret the metrics.

A reachable backend may lack the requested filter. Existing metadata may identify an incomplete, stale or corrupt generation. Validate readiness and integrity before consulting bits. Track source synchronisation independently by checkpoint. A healthy generation can lag the database.

Filter.check returns Membership. DefinitelyAbsent excludes the encoded value from a healthy, correctly populated filter only. PossiblyPresent means all required positions match, including collisions from other inputs. Unknown covers indeterminate reads. Missing, damaged or unavailable state must yield Unknown or an explicit exception. Both boolean APIs use Membership::mightContain(), mapping absent to false, possible to true and throwing MembershipUnknown for Unknown. Consult authoritative data on uncertainty.

Filter.add returns Insertion. Changed indicates a state change, Unchanged can mean a duplicate or false positive, Unknown means acknowledgement is uncertain. Neither changed bits nor cardinality estimates count distinct database records. Acknowledged insertions must remain possible while the generation stays intact, with consistent encoding and no intervening reset or removal. Standard filters cannot safely delete items because bits are shared. Require a separate removal capability and algorithm-specific safeguards.

addMany and checkMany return zero-based lists of the corresponding outcomes in iteration order, including repeated values and keys. Empty input returns []. Process duplicates in order. mightContainMany returns a boolean list or throws on any unknown. Batches have no portable atomicity guarantee. Use per-item Unknown for ambiguous outcomes. On invalid input, iterator failure or fatal backend error propagate the exception, discard the result list and assume earlier writes may have persisted.

Never rely solely on filters for database uniqueness, payments, transaction idempotency, access control, authentication, ticket redemption, security or irreversible decisions.

For [file storage](filesystem.md#filestore) the manifest selects one committed generation. A coordinated write advances revision. A concurrent successful writer prevents a rebuild from committing its older snapshot. Check current identity and every consulted page under the lock. Never substitute a negative on storage exceptions. A failed acknowledgement can be ambiguous. See [recovery](filesystem.md#publication-and-recovery).

Bloom commits are separate from source transactions. See [reconciliation](../deployment/environments.md) before trusting persistent membership.

## Public API

### Implemented standalone membership

[StandardBloomFilter::create](mathematics.md#standardbloomfilter) accepts a name, optional options and optional integer maxBytes. Use add, check, mightContain and their Many variants for membership. info returns FilterInfo, statistics returns FilterStatistics and snapshot returns raw bytes by value. No name resolution is involved.

### Implemented primitives

See the [standalone example](../../README.md). FilterSizer::calculate(FilterOptions) returns readonly FilterDimensions with options, bitCount, byteCount, hashCount, estimatedErrorRate and estimate(distinctCount). TypedValueEncoder implements ValueEncoder. IndexedHashGenerator::indexes accepts encoded bytes and a validated FilterDimensions and returns a non-empty ordered list of integers. The load estimate is exact for one draw under the ideal subset model and an upper bound for multiple insertions under that model. Unsupported dimensions, negative loads and incompatible hashing environments throw InvalidConfiguration. FilterInfo reports each capability once in first-seen order.

### Implemented named PHP filters

[MemoryStore](storage-formats.md#named-memory-filters) implements FilterStore plus optional FilterDiscovery, ClearFilter, DeleteFilter and RebuildFilter. Its MemoryFilter return type is a Filter with guarded statistics. Handle operations can throw StaleFilterHandle or LifecycleConflict. Store limits raise MemoryLimitExceeded.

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

### [Laravel manager and facade](laravel.md#laravel-integration)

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

### Contract rules

- FilterOptions accepts only integer capacity from 1 to PHP_INT_MAX and finite float error_rate in (0,1), defaulting to 100000 and 0.001. InvalidConfiguration rejects coercion, null and unknown keys. Sizing must separately check derived limits before allocation. InvalidFilterName rejects names outside the [storage grammar](storage-formats.md#storage-rules).
- FilterStore.create exclusively creates or throws FilterAlreadyExists. open (Laravel filter) resolves or throws FilterNotFound. Call getOrCreate explicitly to race safely on creation and compare capacity, probability, algorithm, encoding and format with the winner. Throw IncompatibleConfiguration on mismatch.
- Filter.info returns a FilterInfo snapshot of name, options and supported Capability values. Check supports before dispatching an optional operation. ClearFilter.clear retains configuration with empty membership. DeleteFilter.delete removes membership and metadata. RebuildFilter.rebuild publishes a complete replacement atomically. Each operates on an existing scoped name or throws FilterNotFound. Reject stale handles after replacement. Remove is reserved for future safe entry removal.
- Dispatchers throw UnsupportedCapability for unavailable operations. Backend failures throw StorageFailure with previous set and a redacted message, except for indeterminate outcomes described in [correctness](#membership-guarantees). Catch BloomException for package errors. Never expose chained diagnostics to clients. ValueEncoder rejects unsupported values with InvalidArgumentException.

### Persistent PHP filters

[FileStore](filesystem.md#filestore) accepts FileStoreOptions and implements FilterStore, FilterDiscovery, ClearFilter, DeleteFilter and RebuildFilter. FileFilter implements Filter with statistics. FileStore::FORMAT identifies the container. LockTimeout, UnsupportedStorageFormat and CorruptFilter extend StorageFailure. Use [explicit lifecycle coordination](filesystem.md#coordination).

FileStore::verify(FilterName): void checks all selected pages in one shared lock. Opening, exists and getOrCreate perform structural checks. See [file verification](filesystem.md#explicit-integrity-check).

DatabaseStore implements named storage, discovery, clear, delete and rebuild. DatabaseStore::verify(FilterName) performs a full scan.

## Backend responsibilities

Bind one driver per FilterStore. Fail explicitly on missing commands or connectivity errors. Never switch stores silently. Follow the [generation protocol](storage-formats.md#storage-rules) and [correctness rules](#membership-guarantees).

### Memory

[MemoryStore](storage-formats.md#named-memory-filters) implements process-local storage, discovery and lifecycle. Each instance owns a separate registry. Its [replacement protocol](storage-formats.md#memory-lifecycle) rejects conflicting writes while readers use the old generation.

[Native RedisBloom](redisbloom.md) uses a separate representation.

### [FileStore](filesystem.md#filestore)

Use a stable separate lock file, shared for readers and exclusive for writers. Stream bounded binary chunks and verify lengths and checksums. Flush complete temporary generations on the same volume before publishing via atomic replacement. Coordinate open handles on Windows, test rename and durability on Linux and reject filesystems lacking reliable locks or atomic publication. On restart verify the committed generation before reclaiming abandoned files. Require only local PHP and suitable storage on shared hosts.

### Database

[DatabaseStore](database.md#transactional-database-storage) coordinates writers through a locked schema marker and binds checksummed binary pages to the current generation. See [transactions](database.md#coordination-and-recovery).

### Redis bitmaps

[RedisStore](redis.md) keeps a bounded catalogue, generation metadata and checksummed binary pages in one scope hash. It validates required pages before a result and publishes each block with a single hash command. Ordinary Redis scripting is sufficient.

### Native RedisBloom

Use [redisbloom-v1](redisbloom.md) with BF.RESERVE, BF.INSERT NOCREATE, BF.MEXISTS and BF.INFO. Use authoritative rebuilds to change representations.

[Laravel configuration](laravel.md#configuration) separates configured store names from implementations. See [custom factories](#driver-extensions).

## Driver extensions

Register a factory once during application boot. For example, this bounded memory variant demonstrates the contract using the existing store.

```php
use Illuminate\Contracts\Foundation\Application;
use SunnyNath\Bloom\Core\Contracts\FilterStore;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;
use SunnyNath\Bloom\Drivers\Memory\MemoryStoreOptions;
use SunnyNath\Bloom\Laravel\DriverRegistry;

// Inside an application provider's boot method
$this->app->make(DriverRegistry::class)->extend(
    'bounded',
    static function (Application $app, array $settings): FilterStore {
        return new MemoryStore(new MemoryStoreOptions(maxFilters: $settings['limit']));
    }
);
```

Put `'small' => ['driver' => 'bounded', 'limit' => 5]` in bloom.drivers alongside the default. Then call `Bloom::driver('small')->create('users')` using the namespaced facade. Bloom::extend forwards to the same application registry but also resolves the current manager. Prefer DriverRegistry when registering providers.

The factory receives the active application and configured options excluding driver. Validate implementation-specific keys and return a fresh FilterStore per invocation. Do not capture a tenant, scoped service, manager or constructed store. Factories live for the application lifetime and must stay out of cached configuration. Registering redis, file, database or memory again or repeating an implementation raises InvalidConfiguration.

Only successful resolutions are cached per configured name per scope. Recursive resolution of a pending name, unknown implementations and invalid results raise InvalidConfiguration. Exceptions propagate unchanged. Finally releases the guard for retry. Optional interfaces FilterDiscovery, ClearFilter, DeleteFilter and RebuildFilter determine which operations the adapter may call. Drivers should advertise corresponding capabilities in FilterInfo.

## Compatibility plan

Core targets PHP 8.2–8.5 on Windows and Linux. No runtime extensions beyond standard PHP are required. The current contracts work with platform integers. See [ADR 2](../decisions/002-hashing.md) for the 64-bit sizing and indexing requirement. The generator verifies built-in xxh64 at construction and fails explicitly if unavailable. Foundation and encoder have no 64-bit gate. The [vectors](mathematics.md#compatibility-and-membership-diagnostics) target 64-bit hosts. The package retains typed-v1 but replaces the unreleased double-hash profile with xxh64-floyd-v1 under subset-bound-v1. Reject unknown profile pairs. Persist exact dimensions across machines because libm rounding near whole-bit boundaries can differ.

Composer resolves development tools against 8.2.0. The selected [PHPUnit 11.5](https://github.com/sebastianbergmann/phpunit/blob/11.5/composer.json) requires PHP >=8.2, [PHPStan 2](https://github.com/phpstan/phpstan/blob/2.1.x/composer.json) supports ^7.4 or ^8.0 and [Pint 1.30.7](https://github.com/laravel/pint/blob/v1.30.7/composer.json) requires ^8.2.0. Check actual platform requirements in CI. Revisit tooling as support windows change.

### Laravel integration

Windows x64 results with real framework consumers, using the [current](https://laravel.com/docs/13.x/releases#support-policy) and [historical](https://laravel.com/docs/11.x/releases#support-policy) PHP ranges. These results describe compatibility only. Use maintained framework releases in production.

| laravel/framework | PHP versions passed |
| --- | --- |
| 10.50.5 | 8.2.29, 8.3.28 |
| 11.57.2 | 8.2.29, 8.3.28, 8.4.15 |
| 12.78.0 | 8.2.29, 8.3.28, 8.4.15, 8.5.0 |
| 13.49.0 | 8.3.28, 8.4.15, 8.5.0 |

Each major uses one production install reused across its listed runtimes. No Testbench dependency. See [testing](../../CONTRIBUTING.md) for reproducible commands. Hosted jobs have not been executed locally.
