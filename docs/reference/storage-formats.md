# Portable storage and filter lifecycles

- [Storage rules](#storage-rules)
- [Memory lifecycle](#memory-lifecycle)
- [Named memory filters](#named-memory-filters)
- [MemoryStore budgets](#memorystore-budgets)
- [Counting Bloom filters](#counting-bloom-filters)
- [Persistent counting filters](#persistent-counting-filters)
- [Portable scalable filters](#portable-scalable-filters)
- [Portable scalable persistence](#portable-scalable-persistence)

## Storage rules

[File-v1](filesystem.md#file-v1-binary-layout) is the first implemented container. It uses fixed-width and NUL-separated identities with SHA-256 path mapping and a separate atomic manifest. [Recovery](filesystem.md#publication-and-recovery) covers interruption. The following are general design guidelines for other backends.

The package defines the raw [msb0-v1 payload](mathematics.md#packed-payload--msb0-v1) only. Its final byte may have unused zero low bits. Restore exact stored dimensions after verifying the envelope. Never recalculate dimensions or trust raw bytes alone.

FilterName preserves case and matches ASCII [A-Za-z0-9][A-Za-z0-9_-]{0,63} across all platforms. Bind the authenticated tenant and application namespace separately from the logical name. Length-frame each component and encode the tuple as lowercase hex with a fixed safe prefix. Bound backend lengths and reject overflow. Use binary SQL comparisons and bound parameters in fixed tables, safe filenames under a trusted root and fixed Redis commands with separate key arguments. Never interpret logical names as paths, SQL identifiers or commands.

Define a portable header with magic, format version, algorithm and revision, encoder ID, index profile ID, sizing policy ID, capacity, error rate, dimensions, byte and bit order, generation, readiness, payload length and checksum. Specify numeric wire encodings and fixtures before persistence. Validate lengths against configured bounds before reading or allocating. Reject unsupported versions, mismatches, checksum failures, missing chunks and truncation explicitly. Never decode PHP objects from storage.

Build replacements privately, capture concurrent changes by replay or dual writes, fence writers at cutover and atomically switch the active generation after validation. Retain old data until readers drain. Recover from a crash using the last verified committed generation or fail closed to unknown. Changing driver settings does not migrate data. Require explicit verified conversion or repopulation from authoritative values across incompatible formats.

The [database-v1 format](database.md#database-v1) stores a canonical descriptor and checksummed binary pages.

## Memory lifecycle

- create validates and sizes the options, reserves space, constructs an empty generation and publishes it. A duplicate raises FilterAlreadyExists. open returns a new handle to existing data or raises FilterNotFound. Neither open nor compatible resolution allocates another payload.
- getOrCreate creates only when absent. For an existing name it compares integer capacity and floating target exactly, even if rounding produces the same dimensions. All entries use StandardBloomFilter with typed-v1, xxh64-floyd-v1, subset-bound-v1 and msb0-v1. There is no selectable alternative or raw import. Administrative limits are separate. A mismatch raises IncompatibleConfiguration without replacing data.
- clear publishes an empty replacement with the same options. delete retires the generation and releases active accounting without promising physical erasure. All lifecycle operations require an existing name.
- rebuild streams the caller's complete authoritative replacement into private storage. Repeated inputs use ordinary insertion semantics. Empty input explicitly empties the filter. Source or encoding exceptions propagate and leave the old generation and its handles usable. A successful swap invalidates all prior handles. There is no external database snapshot, replay or background coordination.

### Interleaving

Each registry entry is a unique object. The store marks it busy during replacement and checks identity before publication. Reads, discovery and compatible opens see the current generation. Writes including addMany and nested clear, delete or rebuild on that name throw LifecycleConflict. A callback may catch the conflict and continue. Unrelated filters remain available within shared limits. Finally releases the guard and reservation on both success and failure.

A suspended Fiber retains the busy state and reservation until it unwinds or resumes. This policy covers cooperative PHP interleaving at iterator callbacks, without thread or cross-process atomicity. Keep sources bounded and finish or cancel outstanding work before disposing of a scope.

Batches check the generation at entry, for each item and on completion, including empty inputs and iterator callbacks after the last yield. Earlier writes can stand if the iterator fails. An explicit replacement between items makes the batch stale. No later item reaches the replacement. StaleFilterHandle covers reads, writes, metadata and statistics as well as batches. Reopen the name after successful clear or rebuild. A missing name remains missing until explicitly created.

### Conditional clear and delete

The optional `SunnyNath\Bloom\Core\Contracts\ConditionalLifecycle` contract binds a destructive operation to a handle from the same store instance. It adds no requirement to Filter or FilterStore.

```php
use SunnyNath\Bloom\Core\Contracts\ConditionalLifecycle;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;

if (!$store instanceof ConditionalLifecycle) {
    throw new LogicException('Conditional lifecycle unavailable');
}
$opened = $store->open(new FilterName('users'));
// Obtain approval for this generation.
$store->clearIfCurrent($opened); // or deleteIfCurrent($opened)
```

Built-ins reject foreign or retired handles with StaleFilterHandle. The successful operation also retires its own handle. An integrity or availability fault can take precedence. Existing clear(name) and delete(name) remain name-based. Custom implementations must bind both operations to the original store and generation and compare inside their mutation fence.

| Store | Linearization point |
| --- | --- |
| Memory | Registry swap or removal after owner and published object identity checks, with no intervening user callbacks. |
| File | Exclusive rename of the head or retirement directory. Clear rechecks generation and preparation revision before publication. |
| Database | Transaction commit after checking generation under the write guard. Every permitted retry keeps the same expected generation. |
| Redis bitmap | Final hash publication or field deletion in the script after checking descriptor, catalogue and pages. |
| Native RedisBloom | Catalogue publication or removal within the existing script after matching descriptor and owner. The clear script reserves and publishes atomically with respect to other clients. |

The expectation concerns identity, not a snapshot of all insertions. A completed insertion into that generation before the operation can be removed. Rebuild continues to fence revisions across preparation. No caller should blindly retry an ambiguous outcome. Protect against external rollback and loss of storage using the deployment guidance.

## Named memory filters

Use StandardBloomFilter::create for a single isolated object. Use MemoryStore when callers need to reopen a named filter or manage its lifecycle. A store owns one in-process isolation scope. Only that store can resolve its registry. FilterName spelling and case are preserved by prefixing internal array keys with a colon so PHP cannot coerce numeric strings. names() returns a zero-based insertion-order snapshot of immutable FilterName objects. Replacement preserves order. Deletion followed by creation appends a new entry.

Run from the project root after composer install.

```php
<?php
declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;
use SunnyNath\Bloom\Drivers\Memory\MemoryStoreOptions;

require 'vendor/autoload.php';

$limits = new MemoryStoreOptions(
    maxFilterBytes: 2_097_152,
    maxStoreBytes: 8_388_608,
    maxFilters: 32,
);
$a = new MemoryStore($limits);
$b = new MemoryStore($limits);
$name = new FilterName('users');
$options = new FilterOptions(['capacity' => 1000]);
$writer = $a->create($name, $options);
$writer->add(42);
$reader = $a->open($name);
var_dump($reader->mightContain(42)); // true
var_dump($a->getOrCreate($name, $options)->mightContain(42)); // true
var_dump($b->getOrCreate($name, $options)->mightContain(42)); // false
var_dump($a->exists($name)); // true
foreach ($a->names() as $registered) {
    echo $registered->value, PHP_EOL;
}

$a->clear($name);
try {
    $reader->check(42);
} catch (StaleFilterHandle $error) {
    $reader = $a->open($name);
}
var_dump($reader->mightContain(42)); // false
$source = static function (): Generator {
    yield 7;
    yield 8;
};
$a->rebuild($name, $source());
var_dump($a->open($name)->mightContain(8)); // true
$a->delete($name);
var_dump($a->exists($name)); // false
```

info() advertises Clear, Delete and Rebuild on the store. Only [counting handles](#counting-bloom-filters) support Remove through removeKnownPresent. statistics() returns immutable portable dimensions, occupancy, conditional probability and compatibility identifiers. Memory handles expose no binary snapshot or mutable engine. Direct filters keep their original capabilities.

### Lifetime

Keep a strong reference to the store. Handles hold weak references to both owner and generation. Cloning is disabled and PHP serialization and restoration throw UnsupportedCapability. Dropping the owner makes subsequent handle access stale. Previously returned metadata and statistics remain historical snapshots.

In PHP-FPM assume request scope. CLI state lasts only while the process and owner live. Separate OS processes, queue workers, restarts and deployments do not share or recover these bytes. In Octane or queue workers, construct a store per tenant and request or job. Reuse one deliberately only within the same trusted scope, bound its lifetime and release references on job completion. Avoid global caches of tenant stores. Durable coordination requires a future shared backend.

## MemoryStore budgets

MemoryStoreOptions accepts only positive PHP integers. The immutable limits are available as $store->limits.

| Option | Default | Purpose |
|---|---:|---|
| maxFilterBytes | 8388608 | Same 8 MiB packed payload limit as direct filters |
| maxStoreBytes | 33554432 | 32 MiB for live and pending payloads in one scope |
| maxFilters | 1024 | Bound registry metadata even with tiny payloads |

count() counts active names. activeBytes() sums their exact raw payload lengths. reservedBytes() counts pending creations and replacements. These counters exclude metadata, handles, input iterators, returned lists, retained snapshots, allocator rounding and other stores. The aggregate default fits four maximum payloads, but replacing one requires free room for a second copy.

FilterSizer computes the length before allocation. Compare the request with limit minus active minus reserved before adding to the pending total. MemoryLimitExceeded rejects per-filter, aggregate and count violations. BinaryBitSet still checks its process headroom. A budget cannot guarantee that PHP or the OS can satisfy an allocation.

Creation transfers a successful reservation to active bytes. Clear and rebuild reserve the entire new payload while keeping the existing one active. Successful replacements preserve active bytes because options are unchanged. Failures release reservations in finally. Delete makes the active bytes reusable. Opening handles leaves both counters unchanged. Caller-owned handles and lists need independent application limits.

## Counting Bloom filters

**Only remove an outstanding insertion confirmed independently for the exact typed value in the current generation.** Resolve ambiguous outcomes before issuing another operation. A successful numerical decrement proves nothing about which item contributed the counters. Serialize concurrent ledger decisions so two callers cannot spend the same occurrence. Keep a source of truth outside the filter. Rebuild from its complete multiset if synchronization is uncertain.

### Use

See the [standalone example](../counting-bloom.md). With a named store, keep the owner alive throughout the operation.

```php
use SunnyNath\Bloom\Core\Contracts\CountingFilter;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;

$store = new MemoryStore;
$name = new FilterName('users');
$writer = $store->createCounting($name);
$writer->addMany([1, 1, '1']);
$reader = $store->open($name);
if ($reader instanceof CountingFilter) {
    // Consume one of the two integer additions acknowledged above.
    $reader->removeKnownPresent(1);
}
$store->rebuild($name, [1, '1']);
$current = $store->open($name);
```

The original handles are now stale. A failed rebuild leaves them live. Clear publishes an empty replacement with the same immutable settings. Delete retires the generation. During staging, reads see the old image and same-name writes fail. Conditional lifecycle checks owner and publication identity. A store can host all three portable algorithms. Standard getOrCreate refuses counting names.

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$users = Bloom::driver('memory')->createCounting('users', [
    'capacity' => 100000, 'error_rate' => 0.001, 'counter_bits' => 8,
]);
$users->add('alice');
$stats = $users->countingStatistics();
```

Manager creation uses existing name routes and strict size defaults. CountingCreation is optional. File, SQL and ordinary Redis support counting. Native RedisBloom refuses it. No fallback or new required configuration. Use bloom:info within the live application scope for schema 1 diagnostics. Reopen persistent names in each invocation. Memory state is local to the store. No removal command is provided. Doctor stays read-only.

### Contract

Each add including a duplicate returns Insertion::Changed and contributes one occurrence. removeKnownPresent returns void on success. The final valid removal can leave a positive response due to other values. A zero at any position means DefinitelyAbsent under valid use. All positive means PossiblyPresent. Local failures throw, with no unknown converted to absence. Invalid typed inputs fail before writes. addMany, checkMany and mightContainMany consume the iterable once in order. An exception discards results and keeps completed writes. Use an explicit loop for removals and track each acknowledgment.

Every operation frames one typed-v1 integer or string. Integer 1 and string "1" remain distinct inputs. Reusing xxh64-floyd-v1 gives the same k distinct positions as a standard bitmap independent of width. Preflight a complete mask, then write each validated value while preserving its current neighbor. CounterOverflow or CounterUnderflow leaves every byte and aggregate unchanged. Clamping would lose a contribution and allow a later valid removal to erase a retained item. Repeated identical adds can overflow even at low occupancy. A saturated counter blocks only masks touching that position.

**Intentional misuse in tests only.** At capacity 1 and target 0.1, integers 1 and 4 both select positions 1 and 2 among five. After inserting only 1, removing 4 clears both positions. The retained integer becomes a false negative. This violation is excluded from accuracy results.

### Dimensions and resources

CountingFilterOptions accepts exactly capacity (positive integer, default 100000), error_rate (finite float from 1e-9 inclusive to 1 exclusive, default 0.001), counter_bits (integer 4, 8 or 16, default 8) and max_bytes (positive integer, default 8388608). Planning allocates no image. As for [portable sizing](mathematics.md#subset-bound-v1), capacity and m are at most 2^47−1 on 64-bit PHP and k is at most 64. Impossible shapes fail. Capacity describes expected distinct outstanding typed inputs. It is a soft target. Above capacity accuracy can degrade.

The options expose dimensions, byteCount, maximum and maxBytes. dimensions.bitCount means m positions. dimensions.byteCount describes the equivalent standard bitmap. Use options.byteCount for the actual ceil(mw/8) bytes. Even indexes occupy the high nibble at width 4. Odd indexes occupy the low nibble and unused low padding stays zero. Width 8 uses unsigned bytes. Width 16 uses high byte first. The numerical maximum is 2^w−1. The largest possible sum (2^47−1) × 65535 fits signed 64-bit arithmetic. Only internal allocations from zero are supported. No raw image imports, public counter setters or serialized storage are accepted.

Store defaults allow 8 MiB per filter, 32 MiB total and 1024 names. Both active and staged images count during replacement. Allocation checks PHP memory_limit with 4 MiB headroom. Allocator fragmentation, disabled limits, OS constraints, application objects, input frames and batch result lists remain separate. Avoid retaining raw strings through introspection, which can trigger copy-on-write. No ordinary operation copies the image. Working storage for a mask is O(k) plus the encoded input.

### Measurements

countingStatistics returns an immutable snapshot. nonzero, zero, sum, saturated and maximumObserved describe the current counters. occurrences = sum/k counts outstanding acknowledged occurrences under the contract. Neither maximum nor sum gives distinct cardinality. occupancy = nonzero/m. The maximum is cached and can require one O(m) scan after decrementing a maximum. Ordinary add, remove and membership do not scan the image.

The nonzero support of valid contributions equals the standard filter over the distinct outstanding set. For b nonzero positions the conditional probability under independent uniform masks is C(b,k)/C(m,k), computed by multiplying k bounded ratios. For b below k it is zero. Width affects storage and overflow risk only. conditionalErrorRate estimates current probability. options.dimensions.estimatedErrorRate gives the subset-bound-v1 design estimate for capacity. Compare empirical rates separately. No guarantee applies against chosen inputs.

See [persistent counting and receipt recovery](#persistent-counting-filters).

## Persistent counting filters

Choose a standard filter for compact add-only membership. Choose portable scalable for add-only populations with unpredictable growth. Use counting when an authoritative multiset can authorize individual removals. Width trades space for collision and duplicate headroom. Capacity targets distinct outstanding typed values. See [counting mathematics](#counting-bloom-filters).

### Installation and placement

Install the same Composer package and use its autoloader. The portable core needs 64-bit PHP 8.2 or later. File needs no service. SQL needs a supported PDO driver. Ordinary Redis needs standalone Redis and a maintained PhpRedis client. Native RedisBloom refuses counting. No new Laravel keys, SQL columns or DDL updates are required. Existing database-v1 installations use their current tables unchanged. New installations run DatabaseSchema::install once from a maintenance process with an idle dedicated PDO connection or use the existing [migration](database.md#transactional-database-storage). Use InnoDB for every MySQL or MariaDB table. Never auto-install in a request.

| Placement | Setup | Commit boundary |
|---|---|---|
| Shared host, local private disk | FileStore and a writable private path with flock and replace-by-rename | One manifest rename under the scope lock |
| Shared host, MySQL or MariaDB | DatabaseStore with dedicated primary PDO and InnoDB | Guarded transaction |
| VPS, PostgreSQL or SQLite | DatabaseStore on the primary or a local SQLite database | Guarded transaction |
| VPS, ordinary Redis | RedisStore with a standalone primary, no TTL and no eviction | Revision-fenced final HSET |
| One process | MemoryStore | No durable receipts |

Stop old writers before creating the new types. Older releases do not understand counting descriptors. Existing standard and scalable images are unchanged. Back up every member of a scope at one checkpoint before upgrade. An older deployment must use a separate scope if it cannot read the new type.

### Standalone and Laravel

```php
use SunnyNath\Bloom\Core\Contracts\PersistentCountingFilter;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Redis\RedisStore;

require 'vendor/autoload.php';
$store = new FileStore(new FileStoreOptions('/srv/private/bloom'));
// For installed SQL tables use $store = new DatabaseStore($pdo).
// For ordinary Redis use $store = new RedisStore($client).
$name = new FilterName('users');
$f = $store->createCounting($name, new CountingFilterOptions([
    'capacity' => 100000, 'error_rate' => 0.001, 'counter_bits' => 8,
]));
$f->add('alice');
$f->add('alice');
// Both writes completed here. This caller owns both outstanding occurrences.
$f->removeKnownPresent('alice');
$reopened = $store->open($name);
if (!$reopened instanceof PersistentCountingFilter) {
    throw new LogicException('Expected persistent counting');
}
assert($reopened->mightContain('alice'));
```

Use the create call once. A duplicate name fails. Standard getOrCreate refuses counting names. open loads the persisted settings. Compare countingStatistics()->options with your expected immutable options if an application requires an exact match. String "1" and integer 1 are distinct. For composite keys supply a stable unambiguous binary string, for example length-prefixed typed components. Arrays are invalid typed-v1 inputs.

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$users = Bloom::driver('file')->createCounting('users', [
    'capacity' => 100000, 'error_rate' => 0.001, 'counter_bits' => 8,
]);
// Later in a web request or job
$reader = Bloom::driver('file')->open('users');
$possible = $reader->mightContain('alice');
```

Bloom::createCounting follows normal named routes. Explicit stores bypass the name route. Use a new scoped owner in each job and after connection errors. Avoid sharing transaction state or handles across tenants. Use bloom:create users --driver=file --counter-bits=8 or specify 4 or 16. Growth options and --scalable cannot be combined with counting. bloom:info users --driver=file --json adds positions, hashes, counter statistics, generation, logical revision, image bytes, page count and retention. The integrity label refers to the control page only. Use store verify for a complete check. Doctor reports driver capability without writing. There is no removal command. Do not retry an ambiguous CLI add.

### Authorization and outbox protocol

**Never remove on a positive membership check.** With capacity 1 and target 0.1 the integer 4 is positive after inserting only integer 1. Removing 4 on this disposable example would erase 1. Numerical underflow protection cannot authorize a removal. The same hazard occurs if two consumers spend the same authorized occurrence.

Maintain exact typed occurrence records with a generation and applied checkpoint. Before dispatch, atomically reserve one unspent, successfully applied occurrence in your application transaction, using a conditional update or row lock and a unique event constraint. Store the direction, exact typed payload, scope, generation and complete operation token in an outbox row. Serialize dependent events. Never let a second worker reserve that occurrence. Finish the application transaction before accessing the Bloom driver. The two systems do not commit atomically.

```php
use SunnyNath\Bloom\Core\Contracts\PersistentCountingFilter;
use SunnyNath\Bloom\Core\Exceptions\IndeterminateMutation;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;

// Issue once before first dispatch. Persist the result in the outbox.
$token = $reopened->operationId(bin2hex(random_bytes(16)));

// A queue worker receives an already authorized event from that outbox.
function applyRemoval(PersistentCountingFilter $filter, string $token, int|string $value): void
{
    try {
        $filter->removeKnownPresentOnce($value, $token);
    } catch (IndeterminateMutation | StaleFilterHandle $e) {
        // Leave the event pending for authoritative reconciliation.
        throw $e;
    }
}
```

For insertion, dispatch addOnce($value, $token) instead. Mark the event applied only after acknowledgment. A redelivery must present exactly the same complete token, typed input and direction. operationId accepts a caller-supplied 32-character lowercase hexadecimal nonce or generates 16 random bytes. The nonce alone is **not** the identity. Regenerating a token later may issue a different operation. Protect the outbox as trusted data. Tokens are not authorization credentials.

The token combines random generation, observed sequence and nonce. Each generation belongs to one scoped name. Successful mutations advance the sequence by one. The control page retains the last 32 committed token digests and direction-plus-typed-frame digests. Receipt presence records successful publication. Matching replay returns Changed for addition or normal void completion for removal, with no second mutation. Conflicting reuse raises LifecycleConflict. A missing token is eligible only within 32 commits of its issue sequence. Under a continuous, authoritative generation it could not have committed and fallen out of that window. Older or future tokens without a matching receipt raise IndeterminateMutation even if never submitted. No wall-clock expiry. Busy filters can exhaust the window quickly.

| Observation | Action |
|---|---|
| Invalid input, numerical refusal or confirmed rollback | No item committed. Correct the request and authorization. |
| Confirmed commit or matching replay | Record success once. |
| Lost acknowledgment or uncertain commit | Discard the suspect connection and reopen on the authoritative primary. If history is intact, resubmit the original token only. |
| Missing or expired evidence, restored backup, failover, suspected rollback or corruption | Stop dispatch. Reconcile against the authoritative multiset and checkpoint. Rebuild before resuming. |
| Replaced generation | Reject old tokens and stale handles. Reconcile pending events against the new checkpoint. |

Convenience add and removeKnownPresent issue fresh tokens internally. IndeterminateMutation carries operation when publication may have occurred. Failure obtaining the initial token occurs before the write. For a batch, each completed item stands. Results are discarded on failure and an unbounded generator is never replayed automatically. For recoverable batches persist one token per event before dispatch. A check, an aggregate or the absence of a receipt after history loss cannot establish exactly-once delivery.

### Layout and integrity

File BLMfile3, database-cbf-v1 and redis-cbf-v1 wrap cbf-v1. The driver binds the name, scope, generation and descriptor. The 96-character canonical hexadecimal shape encodes big-endian capacity, double probability, width, maximum byte budget, packed length, positions, hash count, numerical maximum and data page count. Recompute subset-bound-v1 on load. The outer bitmap-compatible size is the entire page image in bits, with alignment marker 1. It is never used for sampling. Actual masks use typed-v1 and xxh64-floyd-v1 without replacement.

- Page zero is 4096 bytes. It holds the shape digest, 64-bit sequence and sum, 32-bit nonzero and saturation counts, 16-byte directory entries, up to 32 receipts of 64 bytes each and zero padding.
- Each 4096-byte directory holds 256 entries, each with a 14-byte SHA-256 prefix and a 16-bit maximum. The same scheme binds directory pages to the control page. The entry position specifies page identity. The outer checksum also binds the page index and generation. File manifest selectors and digests identify published content. SQL and Redis use a 128-bit control-page digest as the outer revision.
- Packed payload is ceil(mw/8) bytes. Even four-bit positions occupy the high nibble. Unused low padding stays zero. Eight-bit values are unsigned and sixteen-bit words are big-endian. The last data page has exactly the remaining length. Maximum counter values are 15, 255 and 65535.
- Numeric updates preflight the complete distinct mask. Commit groups writes by page and preserves adjacent nibbles. Only affected pages and directories plus page zero change. When a removal touches a page maximum, that bounded page may be rescanned. The aggregate sum equals outstanding multiplicity times k. Nonzero occupancy estimates probability using the conditional subset model. These are not unique item counts.

A complete verify recomputes page summaries and totals. Ordinary operations validate the control page and accessed paths rather than reading unrelated payloads. Structural gates include file length, SQL integer page coverage and Redis catalogue and page lengths. Corruption on an untouched page may remain undetected until access or full verification. A single historical page with an obsolete digest fails against the current parent. Identical bytes are indistinguishable. Checksums detect accidental damage, not a writer capable of forging the whole chain. A coherent historical rollback including its root cannot be detected locally. Fence restores externally.

For a coherent metadata and statistics read use the built-in countingSnapshot() method. See [receipt timing and diagnostic scope](../deployment/production-checks.md#counting-retries).

### Resource and recovery boundaries

The driver ceiling covers packed bytes plus one control page and one directory per 256 data pages. File and database default to 8 MiB and allow up to 32 MiB. Ordinary Redis has a hard 2 MiB image limit. A million positions of expected capacity at 0.001 needs 14377645 counter positions. Even width 4 exceeds the Redis ceiling. Choose a larger backend or partition explicitly. Do not silently switch drivers.

File banks hold two slots per page plus a manifest. SQL adds one row per page plus indexes. Redis adds hash, digest and allocator overhead. These are separate from logical size. Lookup and mutation use bounded page buffers. Metadata scans can still scale with page count. Creation and replacement build a full image and check four image lengths plus 4 MiB against PHP headroom. Redis transport also checks transfer workspace. Leave extra room for allocator, process and concurrent request overhead. A small memory limit can serve reads that cannot build the same filter.

Rebuild consumes one authoritative iterable with repeated values preserved. Pause dispatch at a checkpoint, wait for in-flight events, rebuild, replace the generation and replay only later events with fresh authorization. A revision or generation change during staging causes a conflict. Never retry an already consumed generator. Clear and delete intentionally retire existing state. Prefer clearIfCurrent and deleteIfCurrent on the store with a handle opened by that exact owner.

- On local Linux or Windows files, require reliable locks, flush and same-directory replace-by-rename. The lock covers inactive-slot writes, flush and manifest publication. A failed rename or lost response needs reopening. Never promote pending files manually. Do not use shared hosting or network filesystems without those semantics. Check Windows permissions, file sharing and scanning software on error 5. No unconditional rename retry is used.
- SQL uses the existing guard and owned transactions. Application transactions are refused. Bounded transient retries happen before commit after cleanup. Uncertain counting writes quarantine the store connection. Check migration state, privileges, table engine and connection ownership. Use a new primary connection for recovery.
- Redis validates the scope, current revision and selected pages, then publishes with one HSET. Lua sees packed values as bytes and revisions as strings. Only confirmed CAS conflicts can retry. Require a supported standalone client, no pipelines or transactions, no eviction and no expiry. Lost replies, persistence settings, replication lag and failover can invalidate receipt history. A missing scope is never evidence of negative membership.

Logical atomicity and process termination tests do not establish server crash or physical power-loss durability. Restore only a consistent complete scope. Verify it against an external checkpoint and rebuild from authoritative records if any outcome remains in doubt.

## Portable scalable filters

Use a standard filter for a known size and a single mask lookup. A scalable filter keeps every earlier bitmap and grows on demand. Use [persistent storage](#portable-scalable-persistence) for file, SQL and ordinary Redis. Native RedisBloom has separate semantics.

### Design decision

Reusing identical hash inputs would reuse the same draw before reduction across layers, especially visible at equal or related moduli. The scalable layer domain is ASCII SBF followed by byte 01, a four-byte unsigned big-endian zero-based layer index and the exact typed-v1 frame. Feed that to xxh64-floyd-v1. The profile is sbf-layer-v1. Domain separation avoids systematic identical draws without claiming independence. Encode once per operation. Each visited layer temporarily copies the frame and each hash draw hashes a prefixed copy. Peak scratch is linear in input length, independent of layer count. Bound untrusted input upstream.

### Planning and probability

For initial capacity n, integer growth g, requested probability P and ratio r, layer i receives n*g^i slots and P*(1-r)*r^i probability. The finite geometric sum for L layers is P*(1-r^L), tending to P. The union bound needs no independence. The standard subset sizing model still assumes uniform masks. Neither sizing nor domain separation guarantees an observed rate.

Plan sequentially with checked integer multiplication and float64 multiplication of the preceding budget. Sum positive terms directly, avoiding subtraction of near-equal powers. Reject an increment that cannot advance the sum or would exceed P. The subset-bound-v1 minimum 1e-9 stops planning before numerical underflow. Standard FilterSizer retains its log1p/expm1 policy. Calculations are binary floating approximations, not arbitrary precision. The independent Decimal grid checks relative errors, dimensions and totals.

Allocate layer zero immediately. After its designed count of state-changing insertions, the next value excluded by all layers starts a new bitmap. A positive anywhere returns Unchanged, including false positives. This is safe only because all layers survive until whole-generation replacement. No exact unique count is known. Queries never grow the filter. Errors propagate. A failure before publishing a layer leaves the old bitmaps and counters intact. Batches make one ordered pass and may retain a successful prefix.

### Study protocol fixed before execution

Use disjoint deterministic sequences and two-sided Wilson intervals with z=3.29. FAIL on a retained miss, a positive on empty, or a lower endpoint above twice the request. WARN when the lower endpoint exceeds the request. Flag fewer than 30 expected hits at the target as underpowered. Rows share probes across growth phases. Intervals are descriptive per row without family-wise correction. Zero hits is not proof of zero probability.

### Configuration and failure

Pass an array to ScalableFilterOptions. The first two options reuse FilterOptions. All keys are strict. Explicit floats are required for the rate and ratio.

| Key | Default | Range |
| --- | ---: | --- |
| capacity | 100000 | positive integer within portable dimensions |
| error_rate | 0.001 | finite float between 0 and 1 exclusive |
| growth_factor | 2 | integer at least 2 |
| tightening_ratio | 0.5 | finite float between 0 and 1 exclusive |
| max_layers | 32 | integer 1 through 64 |
| max_bytes | 8388608 | positive integer across live layers |
| max_layer_bytes | 8388608 | positive integer per bitmap |

Use `ScalableFilterSizer::layer($options, $i)` for a zero-based plan without bitmap allocation. The configured maximum is a ceiling. Some later layers may be impossible. Every requested layer must meet the standard minimum rate, at most 64 positions and at most 2^47−1 usable bits and capacity. At most 64 such capacities or bit counts fit comfortably within signed 64-bit totals. Planning checks mathematical feasibility. Allocation also checks physical limits. For constrained hosts reduce initial capacity and both byte ceilings. A configured quota refusal raises MemoryLimitExceeded. Invalid dimensions, probability exhaustion and the bitset PHP headroom guard raise InvalidConfiguration. Catch failures and consult the authoritative data. A denied insertion is not acknowledged.

An active bitmap can become unusually dense, particularly with permissive targets. If every probe is positive, no state-changing insertion can trigger growth. Monitor occupancy and rebuild from source with suitable options. Earlier positives cannot be removed individually. The immutable saturated flag is true if any layer is full. In particular capacity 2, error_rate 0.9 and tightening_ratio 0.1 give two bits. Integers 0 and 3 fill them. Every lookup then returns possibly present. Additional layers cannot restore discrimination. Rebuild from authoritative data with safer dimensions.

### Stores and Laravel

```php
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;

$store = new MemoryStore();
$name = new FilterName('events');
$handle = $store->createScalable($name, new ScalableFilterOptions(['capacity' => 500]));
$handle->add(1);
$stats = $store->open($name)->scalableStatistics();
$store->clearIfCurrent($handle);
```

Open returns the same handle type for both engines. scalableStatistics returns null for standard memory filters. The legacy statistics method remains standard-only. FilterInfo options describe initial capacity and aggregate request. Full growth settings are in the scalable statistics. Standard getOrCreate refuses a scalable name. Duplicate creation never changes type. Conditional clear, delete and rebuild retire prior handles. Rebuild preserves the configuration and stages its own bitmaps alongside the old ones. Store quotas count both. No input history is retained. Bitmap budgets exclude PHP object overhead, result arrays and encoding scratch. Fatal allocator errors cannot be made recoverable.

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$events = Bloom::createScalable('events', [
    'capacity' => 1000, 'error_rate' => 0.001,
    'growth_factor' => 2, 'tightening_ratio' => 0.5,
]);
$events->add('1');
$possible = Bloom::open('events')->mightContain('1');
```

Select memory, file, database or ordinary Redis. Manager routing and configured sizing defaults still apply. Custom stores can implement ScalableCreation. Unsupported stores raise UnsupportedCapability when asked to create scalable layers. Explicit driver resolution still requires a valid backend. Memory lasts only for the owning scope. Artisan info recognizes an existing layered memory handle in that scope. Separate Artisan processes cannot share it. Use bloom:create --scalable for persistent stores.

### Reading statistics

The immutable snapshot includes options, layers, per-layer changes, activeLayer (zero-based), capacity, bits, occupied, bytes, remainingBytes and occupancy (occupied divided by all usable bits). Each layer provides its own dimensions, requested rate, hash count, bytes, occupancy and conditionalErrorRate. allocatedRate sums allocated targets. estimatedAtCapacity sums design estimates and estimatedRate sums conditional occupancy estimates, both capped at one. They are model-based union estimates. Empirical rates come only from measured negative probes. A negative lookup visits every layer, paying the sum of their individual hashing and test costs. Earlier exits depend on workload. See [persistent storage](#portable-scalable-persistence).

### Reproduction

Run `php -n tests/Scalable/reference.php`, `php -n tests/Scalable/study.php`, `php -n tests/Scalable/study.php --extended` and `php -n tests/Scalable/benchmark.php` from an installed checkout. The independent `python3 tests/reference_scalable.py` uses the same development-only xxhash module as the standard reference. The Docker core stage runs the ordinary study on PHP 8.4 and both references across the matrix. The benchmark reports microseconds. Each rollover and first insertion is a single event, so its percentiles reduce to that sample. Negative probes are disjoint inputs that may produce false positives.

## Portable scalable persistence

Choose a standard filter for a known size. Choose portable scaling for an uncertain count with a finite storage budget. Read the [model and parameters](#portable-scalable-filters) before sizing. Sizes are planned from state-changing additions. Positive results include duplicates and false positives. Neither counts nor probability estimates establish exact cardinality or a guaranteed observed rate.

| Store | Portable scaling | Deployment |
| --- | --- | --- |
| Memory | Yes | One owner scope, lazy allocation |
| File | Yes | Private local disk with cooperative locks |
| Database | Yes | SQLite, PostgreSQL or InnoDB MySQL and MariaDB primary |
| Redis | Yes | Dedicated PhpRedis connection to one primary |
| RedisBloom | No | Its native EXPANSION and NONSCALING policies remain separate |

### Deploy and reopen

On shared hosting create a private directory outside the web root. Give only the application access. No daemon, scheduled job or shell is required. In a deployment step run once per name.

```php
require 'vendor/autoload.php';

use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;

$store = new FileStore(new FileStoreOptions('/srv/example/private/bloom'));
$name = new FilterName('users');
$store->createScalable($name, new ScalableFilterOptions([
    'capacity' => 10000, 'max_layers' => 4, 'error_rate' => 0.001,
]));
```

Later requests construct the same store and name and use the following operations.

```php
$filter = $store->open($name);
$filter->add(42);
$possible = $filter->mightContain(42);
$stats = $filter->scalableStatistics();
$store->verify($name);
```

For a VPS or managed database use the [database installation](database.md#transactional-database-storage) with a dedicated connection. The existing database-v1 schema and guard support both types without extra tables or migration. Install once on a fresh prefix. Never rerun the installer over live data. No automatic DDL or destructive rollback. For Redis use the ordinary [Redis connection requirements](redis.md) with no eviction, expiration, transparent replay or cluster routing.

Upgrade every process including queue workers before creating a scalable name. Older readers can reject a mixed catalogue. Standard images are unchanged and need no conversion. Use an explicit creation call. A standard getOrCreate refuses a scalable name. To change settings build a separate name from authoritative records and switch callers after verification.

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$users = Bloom::driver('database')->createScalable('users', [
    'capacity' => 100000, 'error_rate' => 0.001,
    'growth_factor' => 2, 'tightening_ratio' => 0.5,
]);
$users->add('42');
$possible = Bloom::driver('database')->open('users')->mightContain('42');
```

Use file or redis in place of database for those configured stores. Bloom::createScalable follows named routing. Keep open and filter on the same configured store. Native RedisBloom rejects this API. Custom drivers can implement ScalableCreation.

```sh
php artisan bloom:doctor --driver=file
php artisan bloom:create users --driver=file --scalable --capacity=10000 --error-rate=0.001 --growth-factor=2 --tightening-ratio=0.5 --max-layers=4 --max-bytes=1048576 --max-layer-bytes=524288
php artisan bloom:add users 42 --type=int --driver=file
php artisan bloom:check users 42 --type=int --driver=file
php artisan bloom:info users --layers --json --driver=file
php artisan bloom:list --driver=file
```

The schema 1 envelope adds type, requested_capacity, requested_error_rate, capacity, growth_factor, tightening_ratio, active_layer (zero-based), layer_count, bitmap_bytes, fill_ratio, allocated_rate, estimated_current, estimated_at_capacity, changes, max_layers, max_bytes, max_layer_bytes, remaining_bytes and saturated in scalable info. Optional layers reports each plan and occupancy. Remaining bytes describe logical limits. Inspect deployment limits separately. Doctor reports portable_scalable as implementation support and checks existing prerequisites read-only. It cannot prove write success or validate every page. See [confirmation and exit codes](laravel.md#operating-laravel-bloom).

### Planning and diagnostics

Use the store's maxFilterBytes to plan before creating a filter. This computes dimensions without connecting or allocating bitmap data.

```php
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\ScalableReservation;

$options = new ScalableFilterOptions(['capacity' => 1000000, 'error_rate' => 0.001]);
$plan = ScalableReservation::plan($options, 2097152);
$first = $plan->layers[0];
$limit = $plan->ceiling;
```

Here the first layer uses 1,977,542 bitmap bytes. Only that layer fits the given Redis limit. The plan has layerCount 1, capacity 1,000,000 and imageBytes 1,981,638 including ScalableReservation::CONTROL_BYTES (4096). Each ordered entry in layers has options, byteCount, bitCount and hashCount. stopReason reports max_layers, max_bytes, max_layer_bytes, mathematical_limit or store_limit. A reopened reservation uses the saved image size as its effective ceiling. It reports stored_reservation when constrained by that size because the original local ceiling is not persisted. Raising today's ceiling cannot enlarge an existing image. A stricter ceiling below image size prevents access.

Read $stats = $filter->scalableStatistics() on a persistent scalable handle. Its reservation exposes the same plan fields. bytes counts active bitmaps, capacity sums their designed capacities, count($stats->layers) counts active layers and remainingBytes is the unchanged logical allowance. In this example remainingBytes is 6,411,066 even though remainingReservedLayers is zero. nextLayer is the next reserved FilterDimensions or null. canExpand requires a reserved next layer and no saturated layer. This structural check cannot guarantee backend free space, locks or a successful commit. With rolloverRequired false and saturated false, the current layer still has room for state changes. Once rolloverRequired is true an all-negative add needs another layer. Already positive values do not grow the filter. Saturation makes all lookups positive. Memory uses lazy allocation and reports null for the fixed reservation and associated expansion fields.

Artisan info retains remaining_bytes. Its schema 1 data additionally includes logical_remaining_bytes, reserved_bitmap_bytes, control_page_bytes, reservation_bytes, reserved_capacity, reserved_layer_count, remaining_reserved_layers, next_layer_capacity, next_layer_bytes, can_expand, rollover_required and reservation_stop for persistent scalable filters. These are raw image and logical dimensions. They exclude file slots, database indexes, Redis object overhead and staging. The warnings array distinguishes no further reserved layers from a saturated bitmap. Creation warns if only one layer fits. Neither command changes sizing to make growth possible.

### Reservation and compatibility

At creation each persistent filter reserves a 4096-byte control page plus the largest complete prefix of planned byte-aligned layers fitting all mathematical, logical and local limits. Uncommitted space contains zeros. This trades creation cost and idle storage for fixed page ownership, bounded growth and one publication protocol. A small initial capacity alone does not imply a small reservation. Set max_layers and max_bytes deliberately. The first layer must fit. Reopening uses the original physical size, even if local limits increased. A stricter reader rejects an oversized reservation. Growth past this prefix fails. A new name and rebuild are needed to enlarge it.

File and SQL default to 8 MiB with a 32 MiB ceiling (8192 pages). Redis permits 2 MiB (512 pages) and 128 names per scope. These limits include the control page. For example, at 1 million initial capacity and P = 0.001 the first bitmap alone takes 1,977,542 bytes. Redis cannot grow this example beyond one layer. File banks need twice the reservation plus 16 bytes and a selector table of 33 bytes per page. Allow space for a second bank, pending head and old generation during replacement. SQL needs transaction log and index space. Redis needs memory for the old and new payload and transient script arguments.

The immutable profile is sbf-pages-v1:typed-v1:xxh64-floyd-v1:subset-bound-v1:sbf-layer-v1:msb0-v1:4096. File uses BLMfile2 with the profile SHA-256 in its fixed field and 98 extra ASCII bytes before selectors. Database and Redis prefix the profile with database-sbf-v1 and redis-sbf-v1 respectively. The outer headers bind scope, name, generation and revision. Physical length fixes the page count. The outer placeholder hash count of one on file and Redis describes no membership algorithm.

Options use lowercase hex of big-endian PHP pack JEJECJJ in order of capacity, aggregate rate, growth, ratio, maximum layers, logical bytes and layer bytes. E preserves binary64 without locale conversion. Page zero starts with the raw SHA-256 of the profile, option hex and every reserved plan in order (JENC capacity, rate, bits, hashes). Next is one count byte and one JN pair per committed layer (changes and occupied bits), followed by zero padding. Indexes are implicit, contiguous and unique. The final committed index is active. Data begins at byte 4096 with consecutive msb0-v1 bitmaps including each final byte's low zero padding. Plans determine immutable offsets. Recalculation must match exactly. A runtime rounding difference changing a dimension causes refusal instead of changing positions. Rebuild from source on a compatible runtime.

### Consistency and recovery

Each single-value operation encodes once. A positive in any retained layer prevents a change. Only an all-negative insertion after active capacity commits the next layer and its first mask. Batches consume one item at a time and preserve order, with a possible successful prefix on failure. Negative probes require all layers. The engine reads every selected page before deciding, so a selected-page failure also blocks an earlier positive. Corruption outside selected pages can remain undetected until explicit verify. Verification scans all pages, checks padding and occupancy, and checks the unused reserve. Never use a missing filter, exception or timeout as proof of absence.

* File holds the shared or exclusive scope lock. Insertions write inactive page slots, flush, then rename the head. Rebuild stages the image before the exclusive revision check. Clear publishes a fresh bank and delete renames the directory. Interrupted unselected slots and pending heads do not determine membership. Requires local locking and atomic rename. No network filesystem or power-loss guarantee.
* SQL holds the existing guard in a dedicated transaction. Validate total and in-range integer page counts using at most the expected row count plus one under the composite primary key. SQLite additionally requires integer storage class because INTEGER affinity permits fractional REAL keys. Extra, missing and malformed indexes cause refusal before any membership result. Then fetch the header and selected payload groups of up to 64. At most 12 rows per write statement. Page updates and descriptor revision commit together. Bounded SQL projections apply to SQLite including malformed TEXT. Rebuild consumes the iterator before the final transaction. Commit uncertainty requires reconciliation.
* Redis uses one tagged scope hash. The snapshot checks catalogue, field lengths, deadlines and header. A second script checks generation and revision and retrieves selected sealed pages. A changing insertion publishes all dirty pages, control page and revision with a single final HSET. Only explicit revision conflicts retry, up to 32 attempts. No script depends on rollback. Replacement uses HSET and delete uses HDEL. A check linearizes at the validated page read, a successful mutation at publication. A missing whole key cannot be distinguished from an unused scope on fresh discovery. A live handle refuses stale storage. Never recreate automatically after loss.

Generation comparison occurs inside each mutation fence, including conditional clear and delete. Growth keeps the generation. A competing revision prevents stale rebuild publication. Separate requests must reopen after a lifecycle change. Failed acknowledgement can mean a committed write. Consult the authoritative source before repeating operations.

Normal lookups avoid whole-image transfer. File still reads all selectors, SQL checks the indexed page range, Redis checks up to 128 catalogue entries and 512 field sizes. Scalable Redis lookups normally need two script calls and changing adds three, excluding client setup and conflicts. Full Redis verification transfers the reservation. Creation, clearing and rebuild stage full images with PHP headroom checks. Bound input strings and batch result sizes separately. Use smaller settings on constrained hosts.

Checksums detect accidental damage and page misplacement within the trusted storage model. They are unkeyed. A hostile writer, valid historical replay of a same-generation SQL or Redis page, and complete storage rollback require independent checkpoints and external access controls. After uncertainty stop serving definitive negatives, reconcile source changes, verify and rebuild. A saturated retained layer makes every answer possibly present. Extra layers cannot fix this. Rebuild from authoritative data with suitable settings under a fresh name.
