# Standard Redis bitmap storage

BLOOM-008 uses ordinary Redis commands and Lua. No RedisBloom module is required. [Native RedisBloom](redisbloom.md) is a separate driver. Memory remains the default. Applications using other stores need no Redis service or client.

Use 64-bit PHP 8.2+ and a dedicated single-primary endpoint. Target Redis Open Source 7.2+ with scripting and the commands below. This is a conservative support floor. Windows tests used Memurai reporting Redis 8.2.10 compatibility. Ubuntu Redis 7.2 and 8.2 CI is configured and awaits execution. No Cluster run.

One hash per scope permits a single final multi-field command for each publication, including creation, catalogue changes and deletion. A string per bitmap plus separate metadata would require coordinating multiple writes and detecting split eviction. Independent SETBIT calls could expose incomplete masks. The driver keeps 4096-byte packed pages so a normal read or insertion touches only selected pages in the server. PHP sends positions computed with TypedValueEncoder and IndexedHashGenerator. PHP rebuilds use PortableKernel and BinaryBitSet. No application values are persisted.

## Standalone PHP

Use a dedicated client whose connection you own. For Predis install `composer require 'predis/predis:2.3.*'`. For PhpRedis install a PHP-matched ext-redis 6.2 build. Set host, port, TLS, authentication and timeouts for your environment. This example assumes a private unauthenticated local development primary on port 6379.

```php
<?php
require 'vendor/autoload.php';

use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Redis\RedisConnection;
use SunnyNath\Bloom\Drivers\Redis\RedisStore;
use SunnyNath\Bloom\Drivers\Redis\RedisStoreOptions;

$client = new Predis\Client(['host' => '127.0.0.1', 'port' => 6379]);
$connection = new RedisConnection($client);
$store = new RedisStore($connection, new RedisStoreOptions(namespace: 'example'));
$name = new FilterName('users');
$options = new FilterOptions(['capacity' => 100000]);

// Provision a fresh test name once.
$filter = $store->create($name, $options);
$filter->add(1);
$filter->addMany([2, '2', 3]);
$same = $store->getOrCreate($name, $options);
$possible = $store->open($name)->mightContain(1);
$results = $same->mightContainMany([1, '2', 5]);
$stats = $filter->statistics();
$store->verify($name);
$names = $store->names();

// Lifecycle example for this disposable filter only.
$store->clear($name);
$store->rebuild($name, [1, 2, 3]);
$filter = $store->open($name);
$store->delete($name);
```

Alternatively, inject a connected PhpRedis client directly.

```php
$client = new Redis();
$client->connect('127.0.0.1', 6379, 2.0);
$client->setOption(Redis::OPT_MAX_RETRIES, 0);
$store = new SunnyNath\Bloom\Drivers\Redis\RedisStore($client);
```

## Clients and Laravel

Use a new, nonpersistent, dedicated connection on the intended logical database. Never share it with a pipeline, subscription, WATCH, transaction, concurrent coroutine or tenant. Do not change its selected database, prefix or other settings while handles exist. Never route through a replaying proxy. The driver does not select a database or change client options. It clears the native client's last error before each raw command.

PhpRedis requires atomic mode, zero max retries, no serialization and no compression. Predis uses its 2.x standalone StreamConnection and executeRaw. The development version was 2.3.0. Predis 3, aggregate routing and custom retry connections are unsupported. Raw dispatch bypasses automatic key processing. The adapter reads the prefix and prepends it once. Client prefixes may contain up to 128 ASCII letters, digits, dots, colons, underscores or hyphens. Changing prefix changes physical identity and scope checksums. Do not rename keys directly.

Laravel resolves the Redis factory only when a configured Redis store is requested. Configure a dedicated named connection in database.redis, with client predis or phpredis. Keep credentials in the application connection. Add the following entry to an existing explicit bloom.drivers map, or edit the shipped redis entry. Repeat under a different configured name with another namespace for independent data.

```php
'redis' => [
    'driver' => 'redis',
    'connection' => 'bloom_primary',
    'namespace' => 'customers',
    'prefix' => 'bloom',
    'max_filter_bytes' => 2097152,
    'max_filters' => 128,
    'batch_size' => 128,
],
```

For PhpRedis set max_retries to integer 0 on that dedicated application connection. Laravel 10.50.5 and 11.57.2 ignored this parameter locally. Where the connector does not apply it, configure the dedicated new client before its first use and on reconnection. Do this in your own lazy connection setup, never on the shared default client.

```php
$dedicated = app('redis')->connection('bloom_primary')->client();
$dedicated->setOption(\Redis::OPT_MAX_RETRIES, 0);
```

Use the concrete Predis 2 StreamConnection. Transport subclasses, replaying proxies, custom client retry layers and aggregate connections are outside support. The adapter cannot detect every application wrapper, WATCH state, subscription or pending Predis transaction. PhpRedis exposes MULTI and pipeline mode, which are refused. Use a private client from initialization through disposal. Never reconfigure or concurrently share it.

After failure in a Laravel worker, discard all affected handles. Purge the named connection with app('redis')->purge('bloom_primary') and reset the application scope at the worker boundary. Reapply the dedicated connection setup above before resolving Bloom again on Laravel 10 and 11. On Laravel 12 and 13 use max_retries set to 0 in the dedicated connection configuration. Confirm the application checkpoint before resuming reads. The package does not change global connection options.

Rebuild configuration with php artisan config:cache. Select BLOOM_DRIVER=redis only to make it the application default. Otherwise use the named driver.

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

Bloom::driver('redis')->getOrCreate('users')->add(42);
$possible = Bloom::driver('redis')->filter('users')->mightContain(42);
```

The shipped connection name is default. Use it only if specifically dedicated and safe. Explicit published maps replace the driver list. The redis implementation identifier is now reserved. Use a fresh scope after reconnects, worker resets and tenant changes. Discard both the failed underlying connection and scoped Bloom handles. No boot migration or provider-time Redis access.

## redis-v1 format

The key is clientPrefix + prefix + `:{` + lowercase SHA-256 of prefix, one NUL and namespace + `}:filters`. Package prefix is 1–48 and namespace 1–128 ASCII letters, digits, underscores or hyphens. FilterName enforces its existing 1–64 character alphabet. Names and namespaces are case-sensitive. The key contains a controlled hash tag. Prefix and namespace are trusted configuration.

The hash has these fields, with canonical decimal indices starting at zero.

- s:i holds the name occupying catalogue slot i, from 0 to 127.
- m:name holds the immutable body followed by pipe, revision, pipe, slot number.
- p:name:i holds logical page i. Pages have exactly 4096 bytes except the final remainder. High bits come first. Unused low bits must be zero.

For slot and metadata fields prepend 40 lowercase SHA-1 hex characters over physical key, NUL, field name, NUL and value. The immutable body joins these ASCII fields with a literal pipe and no trailing delimiter.

1. `redis-v1:standard:typed-v1:xxh64-floyd-v1:subset-bound-v1:msb0-v1:4096`
2. Namespace
3. FilterName
4. Generation
5. Capacity
6. Requested error rate as hex of big-endian binary64
7. Exact usable bit count
8. Hash count
9. Byte count

Generation and revision are independent random 16-byte values in lowercase hexadecimal. PHP checks the canonical body against FilterSizer for this profile. Any incompatible change needs a new format. Each page has a 40-character lowercase SHA-1 prefix over immutable body, NUL, decimal page number, NUL and exact data. Revision is outside the page digest so unchanged pages stay untouched. Digests use the server's redis.sha1hex primitive to catch accidental damage. They are unauthenticated.

## Keyspace and Cluster

Every script receives only KEYS[1]. The catalogue, all metadata and every page for this scope live inside it. There is no generated secondary key, database scan or cleanup key. Creation checks occupied slots and the configured maximum atomically. Discovery scans at most 128 slots and validates structural cardinality before returning sorted names. Deletion removes the current generation's fields including its slot.

One scope occupies one slot. This trades horizontal distribution within that scope for consistent quotas and lifecycle operations. Split independent namespaces if needed. Key layout is single-slot compatible. Runtime support is limited to standalone clients. Cluster routing, MOVED and ASK handling have not been validated. Redirects are errors. No automatic reroute.

## Publication and concurrency

Redis script isolation does not undo prior writes on script error. The script checks primary role, TTL, metadata and required state first. All edits happen in Lua strings and tables. Create and replacement construct all new fields privately and issue one final HSET. Insertion builds a single HSET with changed pages and the new revision, including on a duplicate-only block. Delete ends in one HDEL. No intermediate published writes, staging keys, locks or cleanup commands. Readers linearize inside a script. A successful write linearizes at that single final command. A failure to receive the result may occur after publication.

Batches retain iterator order, including repeats. External iteration occurs in PHP. Each bounded block commits separately. Earlier blocks can survive a later exception. Reads across multiple blocks can observe intervening commits. Handles compare their immutable body including generation on each operation. Rebuild captures generation and revision, streams private input outside Redis, verifies the prior image and fences both at publication. Concurrent duplicate-only writes also invalidate a rebuild. Clear uses the same fence. Delete checks generation and removes the then-current contents. Reopen after replacement. Retry a lifecycle conflict only from a new authoritative snapshot.

## Integrity, resource limits and statistics

Normal open, discovery and compatible resolution check structure, slot identity and hash cardinality. A membership block validates the descriptor, slot and every required page before returning any negative, even if a prior bit was zero. HSTRLEN precedes HGET. Slot, metadata and page values are capped at 104, 640 and 4136 bytes respectively. Wrong types, missing fields, checksum failures and invalid padding fail explicitly. Use verify for a full coherent target scan. Statistics requests the complete checked image, counts occupied bits using BinaryBitSet and uses FilterStatistics. There is no separate occupancy counter. Damage outside touched pages can remain undetected until verification. Replaying an earlier valid page of the same generation, restoring an older valid image and coordinated tampering are outside this model.

Configure maxFilterBytes from 1 to 2097152, maxFilters from 1 to 128, batchSize from 1 to 512. Defaults are 2097152, 128 and 128. Keep limits consistent across clients. At most 512 pages, 2048 packed positions (8192 bytes) per block and 1028 field/value arguments to the largest HSET. Normal replies contain one digit per item. Discovery is bounded by 128 metadata bodies. Complete replacement may send 2 MiB plus protocol and script overhead. Script cache misses send the fixed package script. PHP checks estimated remaining memory before transfers and bitset allocation. Budget separately for individual input strings, iterator storage, client buffers and returned lists.

Open and discovery scale with the bounded catalogue. Membership work scales with position count, distinct pages and page copies for new bits. Full scans, clear, delete and replacement can block the Redis event loop. Reserve room for the old data, a private image, page copies, command buffers and persistence overhead. Measure on representative hardware. For larger filters or tighter latency targets choose another driver or split independent workloads. No implicit staging or expiry.

## Catalogue integrity and publication

HLEN alone cannot prove ownership. Removing one required page and inserting an orphan preserves cardinality. Opening and listing check bounded catalogue slots, metadata, matching ownership and cardinality, so a balanced substitution may still pass. Normal membership and insertion check only the active generation, its slot and every page needed by the block. The driver checks all required pages even after finding a zero bit. A missing or invalid required page prevents an answer.

Use RedisStore::verify(name) for full page lengths, padding and checksums on one filter. Use RedisStore::verifyScope() for structural diagnosis. It captures the catalogue in one isolated Lua pass and checks every expected page with HEXISTS. Each slot maps to a distinct validated name and each metadata record points back to that slot. These unique fields plus equal cardinality leave no space for any extra field, regardless of its length or value. PHP validates returned descriptors against the portable dimensions. The scope pass does not read page payloads or verify checksums. Run both checks during recovery. Separate calls observe separate snapshots, so fence writers for a combined audit.

For new names both create and getOrCreate require structural integrity and check each proposed page for absence, including empty values. The script checks quota and slot availability and builds the new image privately before its sole HSET. A damaged destination is never cleaned up automatically. Existing compatible handles still use lightweight open checks. No format change or migration is required.

A full scope holds at most 128 × 512 pages, 256 MiB of logical payload plus metadata, seals and Redis overhead. Structural verification and new-name creation can inspect 65,536 existing page identities in one script, with up to 512 destination checks. No unbounded key scans or per-page network requests. A full scope can block other users of the primary. Partition busy independent workloads and schedule diagnostics outside peak traffic.

## Expiration and eviction

PTTL rejects a deadline on the whole key. On Redis 7.4+ the script also requires HPTTL to return -1 for each present slot, metadata field and page it examines. A pending deadline causes rejection before rewriting that field. Untouched pages can have undetected deadlines until accessed or checked by verifyScope. On Redis 7.2 there is no field expiration command. After disappearance the usual missing-field checks apply. A whole scope lost to eviction cannot be distinguished from a never-created scope by discovery alone. Reconcile with external inventory before provisioning anything. Keep noeviction and prohibit external deadlines even with these checks.

## Permissions and recovery

Permit EVALSHA, EVAL, INFO replication, PTTL, HLEN, HEXISTS, HSTRLEN, HGET, HSET, HDEL and (from Redis 7.4) HPTTL for the dedicated scope key pattern. Provision AUTH, SELECT or TLS as required by the client. No native module, SCRIPT FLUSH, key scanning or configuration command is needed. Restricted hosting plans can deny INFO or Lua. Treat such endpoints as unsupported. The role check rejects a reported replica but cannot detect a promoted primary that is missing acknowledged data.

The first EVALSHA cache miss can return NOSCRIPT. Only this explicit pre-execution response permits one EVAL with the same arguments. No retries on uncertain dispatch, connection loss, timeout, READONLY, memory pressure, ACL denial or script failure. The adapter refuses reuse after command or protocol failure. Keep the previous exception for diagnosis. Do not infer non-publication or compensate by deleting fields. Reconnect to a fresh authoritative primary, verify the expected names and image, compare application checkpoints and reconcile from the source before trusting negatives. Never blindly replay generators. A membership positive cannot prove a particular mutation committed.

The driver sets no TTL. It rejects expiring scope keys. Do not set hash-field TTLs. Missing required pages never mean zero. Missing whole keys can be indistinguishable from initial absence. An existing handle fails stale after total loss. Only create or getOrCreate may provision absent names. Avoid getOrCreate on ordinary reads because a lost scope could be recreated empty. Keep an external inventory of expected names.

Official references include [Redis scripting and script-cache behavior](https://redis.io/docs/latest/develop/programmability/eval-intro/), the [Lua API](https://redis.io/docs/latest/develop/programmability/lua-api/), [HSET](https://redis.io/docs/latest/commands/hset/), [HDEL](https://redis.io/docs/latest/commands/hdel/), [HSTRLEN](https://redis.io/docs/latest/commands/hstrlen/) and [PTTL](https://redis.io/docs/latest/commands/pttl/).
