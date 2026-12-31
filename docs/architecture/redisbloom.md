# Native RedisBloom

The optional redisbloom driver has been exercised against a standalone Linux Redis 8.2.3 primary running Bloom 8.2.8. Independent review is pending. The tested clients were PhpRedis 6.2.0 and Predis 2.3.0 over RESP2 on Windows PHP 8.4.15, both standalone and through Laravel 10–13. A separate Redis 8.2.3 instance without Bloom and a prior Memurai endpoint refused the driver. A version string cannot identify these capabilities. Other module builds, managed installations and Cluster have no positive result here.

The store uses the existing FilterStore, Filter, FilterDiscovery, ClearFilter, DeleteFilter and RebuildFilter contracts. The optional nativeInfo method reports server counters. No portable sizing, storage statistics or bitset algorithms are involved. The standard redis store still uses redis-v1. Both use the same binary transport and neither can switch to the other automatically.

An unguarded BF.EXISTS can return zero for a missing key. BF.ADD and BF.MADD can create new keys implicitly. The driver instead checks the active generation and key before BF.MEXISTS or BF.INSERT NOCREATE inside the same isolated script. It keeps rebuilding work outside script execution and publishes with a catalogue pointer. The driver never uses a transaction as a rollback mechanism.

## Endpoint requirements

Target a dedicated standalone primary with Redis 7.2 or later and a compatible Bloom module, or Redis 8 with Bloom enabled. Redis Stack, separately installed modules and managed plans vary. Test the exact endpoint. Use 64-bit PHP 8.2–8.5. No module installation, server configuration changes or fallback take place.

Store construction probes INFO replication and COMMAND INFO inside EVALSHA or EVAL. All four of BF.RESERVE, BF.INSERT, BF.MEXISTS and BF.INFO must be registered. redis.acl_check_cmd checks those commands with representative arguments without writing. Missing commands raise UnsupportedCapability. Restrictions on scripts, INFO or introspection are storage failures. No MODULE LIST required. Registration cannot establish that the module will execute writes from scripts, support the expected argument and reply shapes, or accept a requested allocation. Verify on an isolated matching server before deployment.

Grant EVALSHA, EVAL, INFO, COMMAND INFO, TYPE, PTTL, EXISTS, STRLEN, GET, SET, HGET, HSTRLEN, HLEN, HSET, HDEL, DEL, PEXPIRE, PERSIST, RENAMENX and the four BF commands. Include HPTTL from Redis 7.4. Restrict key access to this scope and its descendants. Client initialization can require AUTH or SELECT. Testing additionally reads BF.CARD, BF.EXISTS and server metrics. Protect network traffic and never give application clients arbitrary access to other tenants.

All seven script keys are declared explicitly. The common package prefix and namespace hash form one controlled tag. The layout stays in one slot. Cluster clients, redirects, sharding, failover replay and replica reads are unsupported. Only attached primary connections are acceptable. A promoted stale primary can report the primary role.

## Standalone and Laravel clients

Use a private nonpersistent connection with no serialization, compression or automatic retries. Install PhpRedis 6.2 or require predis/predis 2.3 in the application. Use the concrete Predis stream transport. Use RESP2 on the dedicated connection. Redis scripts consume RESP2 command replies by default, normalize integers and nested errors, and return flat strings. A separate redis-py RESP3 diagnostic observed Boolean flags and nested errors. It does not establish PHP RESP3 compatibility. Automatic prefixes are validated and applied once. Do not share WATCH, transactions, subscriptions, pipelines, coroutines or tenant context. Never change the selected database or endpoint under live handles. The adapter cannot detect all such changes or third-party replay.

Choose one connection in the following example.

```php
require 'vendor/autoload.php';

use SunnyNath\Bloom\Core\Exceptions\UnsupportedCapability;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;

if (extension_loaded('redis')) {
    $client = new Redis();
    $client->connect('127.0.0.1', 6379, 3);
    $client->setOption(Redis::OPT_MAX_RETRIES, 0);
} else {
    $client = new Predis\Client(['host' => '127.0.0.1', 'port' => 6379]);
}

try {
    $store = new RedisBloomStore($client, new RedisBloomStoreOptions(
        namespace: 'demo', scaling: true, expansion: 2
    ));
} catch (UnsupportedCapability $error) {
    throw new RuntimeException('The selected endpoint lacks native Bloom commands.', 0, $error);
}

$name = new FilterName('users');
$options = new FilterOptions(['capacity' => 10000, 'error_rate' => 0.001]);
$users = $store->create($name, $options);
$users->add(123);
$users->addMany(['123', "a\0b", '🌱']);
$opened = $store->open($name);
$present = $opened->mightContain(123);
$results = $opened->checkMany([123, '123', 456]);
$info = $opened->nativeInfo();
$same = $store->getOrCreate($name, $options);
$store->rebuild($name, [123, '123']);
$verified = $store->verify($name);
$store->clear($name);
$store->delete($name);
```

Use create only for deliberate provisioning. For a fixed filter use new RedisBloomStoreOptions(namespace: 'fixed', scaling: false). Use the [standard Redis example](redis.md) for a bitmap deployment. If an expected filter disappears, stop using negative decisions and consult the source of truth. Never call getOrCreate automatically as a read recovery step.

Laravel 10–13 use the existing manager and facade. The package default remains memory. Configure a dedicated connection named bloom_primary in database.redis. The package configuration includes this store. Add the entry manually to older published configurations when opting in.

```php
'redisbloom' => [
    'driver' => 'redisbloom',
    'connection' => 'bloom_primary',
    'namespace' => 'catalogue',
    'prefix' => 'bloom_native',
    'scaling' => true,
    'expansion' => 2,
    'max_capacity' => 1000000,
    'max_filters' => 128,
    'batch_size' => 128,
],
```

Use distinct namespaces or connection prefixes for additional named stores. Set max_retries to integer zero on each private PhpRedis connection. Laravel 10.50.5 and 11.57.2 ignored this setting during standard Redis tests. On those connectors initialize the private client before resolving Bloom and every time it is replaced.

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$client = app('redis')->connection('bloom_primary')->client();
if ($client instanceof Redis) {
    $client->setOption(Redis::OPT_MAX_RETRIES, 0);
}
$users = Bloom::driver('redisbloom')->open('users');
```

Run php artisan config:cache after changing the application configuration. A scoped manager also resolves the store lazily. In PHP-FPM, queues or Octane discard failed handles, purge only the dedicated connection, reset the application scope between jobs or requests and repeat client setup. Never rely on a client reconnect to replay a failed command.

## redisbloom-v1 format and ownership

Root is the validated client prefix plus package prefix, a colon, the braced lowercase SHA-256 of package prefix, NUL and namespace, followed by :filters:redisbloom-v1. The catalogue hash stores s:i to name and m:name to immutable descriptor, bank, revision and slot. Each field starts with a 40-character SHA-1 integrity seal over physical catalogue key, NUL, field name, NUL and value. This detects accidental mixups. It provides no authentication. The catalogue checks both slot ownership and field count, with 128 possible slots.

The descriptor joins redisbloom-v1, typed-v1, filter name, random 128-bit generation in lowercase hexadecimal, requested capacity, locale-independent 17-digit binary64 decimal and expansion with vertical bars. Zero expansion means fixed. Each revision is also a random 128-bit value.

For a name N, append :N to the root. Suffixes :a and :b are alternating persistent owner strings containing the descriptor. Only the catalogue selects the active owner. :data:G is the native module key for generation G. :stage and :lease are the single private rebuilding pair. Ownership checks reject unexpected occupied destinations. A handle knows G. Fresh resolution first reads a descriptor and then revalidates it with the explicit payload key before any membership or mutation. Concurrent lifecycle changes can fail this second step.

Native input is the complete typed-v1 frame. Integer or string tag, four-byte big-endian byte length and exact bytes preserve type and embedded NULs. There is no application prehash or JSON serialization. The server manages hashing and sizing. Native payloads are opaque and cannot be exchanged with redis-v1, file-v1 or database-v1.

## Capacity, scaling and statistics

The default enables scaling with factor 2. An explicit integer 1–8 sets EXPANSION. With scaling disabled omit expansion or set it to null. The server receives NONSCALING. Compatible resolution compares requested capacity, probability and effective expansion. Clear and rebuild preserve those settings.

Creation accepts 1 through max_capacity (default 1,000,000, hard ceiling 10,000,000) and a floating point target from 1e-9 through 0.5. These conservative application limits bound initial sizing input. The server can impose stricter limits. Scaling can allocate further subfilters without a package memory cap. Factor 1 can produce many subfilters. Plan for larger replacement peaks, per-subfilter rounding, increasingly expensive negative lookups and persistence buffers. Use fixed filters if expansion is unacceptable.

Native information includes requested options, generation, revision, expansion, server capacity, bytes, subfilters and reported items. Capacity can grow. Item count tracks server-reported changes. Collisions can make it smaller than submissions. Changed and Unchanged do not establish uniqueness. A full fixed filter can still recognize a duplicate. NativeCapacityExceeded indicates saturation and a batch prefix may already have committed. Reconcile against the source before provisioning a larger filter. Never clear a full filter automatically.

The requested probability is a target. Native growth tightens per-filter probabilities and combines multiple membership checks. The portable subset bound does not describe that process. No portable occupied-bit count, hash count, current error estimate or exact cardinality is exposed.

## Native replies and reconciliation

The [BF.INSERT specification](https://redis.io/docs/latest/commands/bf.insert/) permits a per-item simple string. [Bloom 8.2.8](https://github.com/RedisBloom/RedisBloom/blob/v8.2.8/src/rebloom.c#L285-L315) stops on an error. In a fixed three-item filter already containing a, inserting b,a,b,c,d,e produced 1,0,0,1 and a nested ERR non scaling filter is full. Both d and e were absent in this sample. Lua call and pcall both preserved the nested error. Predis raw dispatch returned an error object. PhpRedis raw dispatch returned false with a last error. The package interprets the Lua reply before client conversion. Only 0 and 1 count as success flags. Exact case-insensitive capacity messages are accepted in errors, statuses and strings with an optional ERR prefix. Allocation and other failures remain storage errors. Responses cannot fill in missing flags.

Changed acknowledges a native change at this primary. Unchanged includes possible collisions. Neither proves durable insertion history. Treat a timeout, capacity exception or incomplete batch as possible prefix progress. Stop the old writer, reopen independently, compare generation and revision, and reconcile from authoritative input. Rebuild from a consistent source when coverage is uncertain. Never infer exact progress from positive probes or replay a generator automatically. Choose scalable mode for uncertain growth with memory headroom. Choose fixed mode with a planned replacement threshold when predictable initial allocation matters.

The tested type is MBbloom--. The RESP2 BF.INFO contract requires ordered Capacity, Size, Number of filters, Number of items inserted and Expansion rate. Fixed mode returned null expansion and the requested capacity. Scalable mode reports aggregate capacity and growth. Incompatible shapes fail closed.

## Operation and failure boundaries

Lua provides isolation. There is no rollback assumption. A server-side error after a write can leave persistent changes. Only the catalogue HSET decides which prepared generation is active.

| Operation | Order within a primary script | Failure handling |
|---|---|---|
| Open, membership | Check primary role, TTL, metadata, generation, ownership, exact native type and BF.INFO. Read using BF.MEXISTS while still isolated. | Wrong or missing state fails explicitly. No writes. |
| Create or first compatible resolution | Verify catalogue, quota, empty owner banks and unused generation key. Claim A with SET NX. Reserve the native key and inspect it. Publish slot and metadata in one HSET. | Caught failures with proven ownership and no publication remove the new pair. Unexpected keys are never adopted. |
| Insert | Check active state. Advance the revision with HSET before BF.INSERT NOCREATE ITEMS. | Every accepted block including duplicates fences old rebuilds. A failure can advance revision and apply a prefix. A prior rebuild can conflict unnecessarily. No metadata write follows insertion. |
| Clear | Capture generation and revision. Check both again. Claim spare bank, reserve and verify fresh native data. Publish, then delete previous owner and payload. | Only a successful switch makes old handles stale. Old cleanup failure leaves a blocked spare. |
| Rebuild | Claim lease, reserve private stage, set expiry. Fill in bounded scripts. Check lease, TTL, generation and revision at each step. Claim spare, RENAMENX to unused destination, PERSIST and inspect before HSET. Delete old pair and lease after publication. | Concurrent writes including duplicates or competing replacements conflict. A stopped worker can leave expiring staging. A lost reply never triggers destructive client cleanup. |
| Delete | Resolve and recheck the generation. Reject occupied spare. HDEL the two catalogue fields together before deleting the active owner and payload. | An interrupted cleanup can block recreation. No other key is removed. |

Blocks accept at most 512 frames (default 128), 262144 encoded bytes and 65531 application string bytes per value. Four MiB of PHP headroom is required before dispatch. Size the returned lists and input iterators separately. Results preserve iteration order and repeated keys. Empty batches check the generation. User iterators run between scripts. Exceptions can leave committed earlier blocks. Multi-item server replies can contain nested errors or stop early. No unresolved flags are synthesized. Reads across blocks can span intervening commits.

## Expiration, loss and integrity

Require a noeviction primary and prohibit external TTLs. The catalogue, active owner and native payload must be persistent. On Redis 7.4+ the script checks HPTTL for examined catalogue fields. Unexpected TTL, loss of a required owner, missing payload and mismatched type prevent a definite negative. Losing the catalogue alone leaves a deterministic owner that prevents empty recreation. Losing the owner alone leaves metadata that fails validation.

Discovery enumerates catalogue entries only. Use verify for each expected target. It checks ownership, generation and BF.INFO shape and counters. It cannot authenticate native bytes, detect an external same-shape replacement under the identical key, recover the original probability independently or prove freshness after a restore. If both the catalogue record and its deterministic owner disappear, an isolated generation key cannot be discovered from a name. External inventory is essential even when some physical keys survive. Never allow other clients to edit these keys.

## Recovery and orphan reconciliation

Only an explicit canonical NOSCRIPT error from EVALSHA permits one EVAL. A timeout, disconnect, redirect, OOM, ACL error or lost response does not authorize replay. Discard the handle and failed client. Open a new dedicated connection to the authoritative primary, compare expected names, generation and revision with a durable inventory, verify native state and reconcile from an authoritative source or ordered outbox. Do not resubmit a partially consumed iterator. Changes in a separate application database are independent transactions.

A rebuild has a five-minute inactivity window. Each successful bounded fill refreshes both expirations in the same script after checking the original generation and revision, exact random candidate descriptor and matching positive time-to-live. Empty input and commit do not renew it. No wall-clock cap applies while fills progress. Keep pauses between complete blocks below five minutes. Choose smaller blocks for slow iterators. Losing either key, conflicting writes, deletion or replacement invalidates publication. Do not resume a failed iterator. Wait for expiry, then build a new snapshot and reconcile intervening writes. The active generation stays persistent.

The catalogue limits committed names to max_filters (at most 128). Each name has one stage and one lease. Their keys can outlive deletion for up to five minutes after the last fill. With rapid name churn the temporary count depends on distinct names prepared in that window. There is no global byte limit. Budget for two generations and limit churn. No pending key survives an ordinary failed initial create when the script can complete its cleanup.

Before claiming a bank or preparing a stage the script checks absence and cleanup permissions. On caught errors it reads the catalogue again under isolation. Only the unchanged previous record (or confirmed missing initial record) plus the matching owner permits discarding the new pair. The same rule protects the reserve-to-expiry gap. After a proven switch or deletion only the previously validated retired pair can be reclaimed. A lost response never authorizes a second cleanup. Reopen and verify the expected generation and settings. Retry exclusive creation only after establishing absence. An interrupted server, corrupt restore, failed cleanup or external mutation can still leave persistent debris. Existing redisbloom-v1 records are unchanged. Earlier orphan owners still fail closed and require the maintenance procedure below.

For manual reconciliation, stop all writers and prevent new requests. Back up the entire scope. Check the catalogue, both deterministic owners, the stage and lease and the generation keys named by the owner descriptors. Verify the published target first. Wait out outstanding leases. Remove only demonstrably owned inactive remnants under exclusive maintenance with a reliable external record. Leave unknown keys untouched. When evidence conflicts, rebuild into a clean namespace from authoritative records, catch up writes, verify and then redirect traffic. Never replay cleanup after an ambiguous publication. No global key scans are required.

Backup and restore the whole scope at one checkpoint. AOF, RDB, replication and failover can lose acknowledged history. After promotion or partial restoration suspend negative decisions until synchronized. Checksums and possible membership alone cannot prove synchronization.

## Deployment and troubleshooting

| Store | Suggested use |
|---|---|
| memory | Disposable one-process or standalone work. Default. |
| file | One host with local storage and reliable locking, including suitable shared hosting. |
| database | Shared hosting or multiple application servers with a supported transactional database. |
| redis | Standard Redis with scripting and portable bitmap semantics. |
| redisbloom | Native-capable dedicated endpoints with the commands and operational safeguards above. Validate runtime first. |

For a VPS or dedicated server restrict network access, provision memory and monitor slow scripts, latency, rejected writes, evictions, expirations, replication lag and persistence. On Docker, Kubernetes, stateless instances or multiple application servers keep database, prefix and namespace consistent. Separate namespaces share server memory. Isolate noisy workloads. For a managed service verify command registration and scripting permissions with the provider. If unsupported choose another driver explicitly.

For unsupported commands check the actual server and module build. For ACL errors check COMMAND INFO and script subcommands. For invalid clients check transport, serialization, retries and prefix. For a blocked rebuild inspect its lease. For a missing or damaged committed filter use the recovery procedure. Never convert a storage exception to false.

See [test instructions](../development/testing.md) for repeatable performance and accuracy studies. Local measurements used an emulated Linux primary. They cannot predict production latency. Benchmark the actual native service including scripting overhead, client transport, expansion and peak replacement memory before production deployment.

## Observed small-filter accuracy

Requested probability is a sizing input. In the BLOOM-INFRA-001 focused study, 180 rows covered 26,100,000 negative probes and 135,480 cumulative retained checks. There were zero observed false negatives and zero direct RedisBloom membership mismatches. The 53 statistical warnings concentrated at initial capacities 50, 100 and 200.

For example, a fixed capacity of 50 with 50 submissions and a requested rate of 0.0001 produced 64 positives among 100,000 negative probes for seed 1. The observed rate was 0.00064, or 6.4 times the request. The study establishes neither a root cause nor a safe cutoff above which every target is met. Measure representative loads and inputs, verify positives with authoritative data and budget for a higher observed rate.

### Small native filters

The requested rate is a sizing input. It is not a measured upper bound. In the RedisBloom 8.2.8 tests a fixed capacity of 10 at a requested 0.00001 returned 229 positives in 20,000 absent binary values. Direct commands and the package agreed on every result. Scaling also showed excesses. Increasing capacity helped in the tested datasets but supplies no universal cutoff. See [BF.RESERVE](https://redis.io/docs/latest/commands/bf.reserve/), [allocation](https://github.com/RedisBloom/RedisBloom/blob/v8.2.8/deps/bloom/bloom.c#L140-L193) and [layer budgeting](https://github.com/RedisBloom/RedisBloom/blob/v8.2.8/src/sb.c#L90-L132).

Before deploying, measure disjoint negatives from your actual input distribution at expected occupancy and after expansion. Use several independent insertion sets. Verify positives at the source of truth. If the observed cost is too high, benchmark another configuration or explicitly select a portable driver. The package preserves your requested options and driver.

### Observed native rates

Redis 8.2.3 with module 80208, 20,000 fresh negative queries per row. Both paths used identical encoded bytes. These examples are individual workloads.

Seed | Initial capacity | Scaling | Submitted | Target | Observed
---|---:|---|---:|---:|---:
15033 | 10 | fixed | 10 | 0.001% | 1.145%
15120 | 50 | expansion 2 | 100 | 0.001% | 0.030%
15316 | 10,000 | expansion 2 | 20,000 | 0.001% | 0%

Zero observed hits does not establish zero probability. Across 320 configurations, 99 warned and 90 lower Wilson endpoints exceeded the configured rate. The package matched direct native queries in all 6.4 million comparisons. API options and Artisan requested_error_rate describe configuration. Native capacity can grow during expansion and items can be lower than submitted count. Neither provides a measured error rate.
