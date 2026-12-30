# Portable scalable persistence

Choose a standard filter for a known size. Choose portable scaling for an uncertain count with a finite storage budget. Read the [model and parameters](scalable.md) before sizing. Sizes are planned from state-changing additions. Positive results include duplicates and false positives. Neither counts nor probability estimates establish exact cardinality or a guaranteed observed rate.

| Store | Portable scaling | Deployment |
| --- | --- | --- |
| Memory | Yes | One owner scope, lazy allocation |
| File | Yes | Private local disk with cooperative locks |
| Database | Yes | SQLite, PostgreSQL or InnoDB MySQL and MariaDB primary |
| Redis | Yes | Dedicated Predis 2 or PhpRedis connection to one primary |
| RedisBloom | No | Its native EXPANSION and NONSCALING policies remain separate |

## Deploy and reopen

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

For a VPS or managed database use the [database installation](database.md) with a dedicated connection. The existing database-v1 schema and guard support both types without extra tables or migration. Install once on a fresh prefix. Never rerun the installer over live data. No automatic DDL or destructive rollback. For Redis use the ordinary [Redis connection requirements](redis.md) with no eviction, expiration, transparent replay or cluster routing.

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

The schema 1 envelope adds type, requested_capacity, requested_error_rate, capacity, growth_factor, tightening_ratio, active_layer (zero-based), layer_count, bitmap_bytes, fill_ratio, allocated_rate, estimated_current, estimated_at_capacity, changes, max_layers, max_bytes, max_layer_bytes, remaining_bytes and saturated in scalable info. Optional layers reports each plan and occupancy. Remaining bytes describe logical limits. Inspect deployment limits separately. Doctor reports portable_scalable as implementation support and checks existing prerequisites read-only. It cannot prove write success or validate every page. See [confirmation and exit codes](artisan.md).

## Planning and diagnostics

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

## Reservation and compatibility

At creation each persistent filter reserves a 4096-byte control page plus the largest complete prefix of planned byte-aligned layers fitting all mathematical, logical and local limits. Uncommitted space contains zeros. This trades creation cost and idle storage for fixed page ownership, bounded growth and one publication protocol. A small initial capacity alone does not imply a small reservation. Set max_layers and max_bytes deliberately. The first layer must fit. Reopening uses the original physical size, even if local limits increased. A stricter reader rejects an oversized reservation. Growth past this prefix fails. A new name and rebuild are needed to enlarge it.

File and SQL default to 8 MiB with a 32 MiB ceiling (8192 pages). Redis permits 2 MiB (512 pages) and 128 names per scope. These limits include the control page. For example, at 1 million initial capacity and P = 0.001 the first bitmap alone takes 1,977,542 bytes. Redis cannot grow this example beyond one layer. File banks need twice the reservation plus 16 bytes and a selector table of 33 bytes per page. Allow space for a second bank, pending head and old generation during replacement. SQL needs transaction log and index space. Redis needs memory for the old and new payload and transient script arguments.

The immutable profile is sbf-pages-v1:typed-v1:xxh64-floyd-v1:subset-bound-v1:sbf-layer-v1:msb0-v1:4096. File uses BLMfile2 with the profile SHA-256 in its fixed field and 98 extra ASCII bytes before selectors. Database and Redis prefix the profile with database-sbf-v1 and redis-sbf-v1 respectively. The outer headers bind scope, name, generation and revision. Physical length fixes the page count. The outer placeholder hash count of one on file and Redis describes no membership algorithm.

Options use lowercase hex of big-endian PHP pack JEJECJJ in order of capacity, aggregate rate, growth, ratio, maximum layers, logical bytes and layer bytes. E preserves binary64 without locale conversion. Page zero starts with the raw SHA-256 of the profile, option hex and every reserved plan in order (JENC capacity, rate, bits, hashes). Next is one count byte and one JN pair per committed layer (changes and occupied bits), followed by zero padding. Indexes are implicit, contiguous and unique. The final committed index is active. Data begins at byte 4096 with consecutive msb0-v1 bitmaps including each final byte's low zero padding. Plans determine immutable offsets. Recalculation must match exactly. A runtime rounding difference changing a dimension causes refusal instead of changing positions. Rebuild from source on a compatible runtime.

## Consistency and recovery

Each single-value operation encodes once. A positive in any retained layer prevents a change. Only an all-negative insertion after active capacity commits the next layer and its first mask. Batches consume one item at a time and preserve order, with a possible successful prefix on failure. Negative probes require all layers. The engine reads every selected page before deciding, so a selected-page failure also blocks an earlier positive. Corruption outside selected pages can remain undetected until explicit verify. Verification scans all pages, checks padding and occupancy, and checks the unused reserve. Never use a missing filter, exception or timeout as proof of absence.

* File holds the shared or exclusive scope lock. Insertions write inactive page slots, flush, then rename the head. Rebuild stages the image before the exclusive revision check. Clear publishes a fresh bank and delete renames the directory. Interrupted unselected slots and pending heads do not determine membership. Requires local locking and atomic rename. No network filesystem or power-loss guarantee.
* SQL holds the existing guard in a dedicated transaction. Validate total and in-range integer page counts using at most the expected row count plus one under the composite primary key. SQLite additionally requires integer storage class because INTEGER affinity permits fractional REAL keys. Extra, missing and malformed indexes cause refusal before any membership result. Then fetch the header and selected payload groups of up to 64. At most 12 rows per write statement. Page updates and descriptor revision commit together. Bounded SQL projections apply to SQLite including malformed TEXT. Rebuild consumes the iterator before the final transaction. Commit uncertainty requires reconciliation.
* Redis uses one tagged scope hash. The snapshot checks catalogue, field lengths, deadlines and header. A second script checks generation and revision and retrieves selected sealed pages. A changing insertion publishes all dirty pages, control page and revision with a single final HSET. Only explicit revision conflicts retry, up to 32 attempts. No script depends on rollback. Replacement uses HSET and delete uses HDEL. A check linearizes at the validated page read, a successful mutation at publication. A missing whole key cannot be distinguished from an unused scope on fresh discovery. A live handle refuses stale storage. Never recreate automatically after loss.

Generation comparison occurs inside each mutation fence, including conditional clear and delete. Growth keeps the generation. A competing revision prevents stale rebuild publication. Separate requests must reopen after a lifecycle change. Failed acknowledgement can mean a committed write. Consult the authoritative source before repeating operations.

Normal lookups avoid whole-image transfer. File still reads all selectors, SQL checks the indexed page range, Redis checks up to 128 catalogue entries and 512 field sizes. Scalable Redis lookups normally need two script calls and changing adds three, excluding client setup and conflicts. Full Redis verification transfers the reservation. Creation, clearing and rebuild stage full images with PHP headroom checks. Bound input strings and batch result sizes separately. Use smaller settings on constrained hosts.

Checksums detect accidental damage and page misplacement within the trusted storage model. They are unkeyed. A hostile writer, valid historical replay of a same-generation SQL or Redis page, and complete storage rollback require independent checkpoints and external access controls. After uncertainty stop serving definitive negatives, reconcile source changes, verify and rebuild. A saturated retained layer makes every answer possibly present. Extra layers cannot fix this. Rebuild from authoritative data with suitable settings under a fresh name.
