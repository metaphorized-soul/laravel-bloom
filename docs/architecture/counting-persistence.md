# Persistent counting filters

Choose a standard filter for compact add-only membership. Choose portable scalable for add-only populations with unpredictable growth. Use counting when an authoritative multiset can authorize individual removals. Width trades space for collision and duplicate headroom. Capacity targets distinct outstanding typed values. See [counting mathematics](counting.md).

## Installation and placement

Install the same Composer package and use its autoloader. The portable core needs 64-bit PHP 8.2 or later. File needs no service. SQL needs a supported PDO driver. Ordinary Redis needs standalone Redis and a supported PhpRedis or Predis client. Native RedisBloom refuses counting. No new Laravel keys, SQL columns or DDL updates are required. Existing database-v1 installations use their current tables unchanged. New installations run DatabaseSchema::install once from a maintenance process with an idle dedicated PDO connection or use the existing [migration](database.md). Use InnoDB for every MySQL or MariaDB table. Never auto-install in a request.

| Placement | Setup | Commit boundary |
|---|---|---|
| Shared host, local private disk | FileStore and a writable private path with flock and replace-by-rename | One manifest rename under the scope lock |
| Shared host, MySQL or MariaDB | DatabaseStore with dedicated primary PDO and InnoDB | Guarded transaction |
| VPS, PostgreSQL or SQLite | DatabaseStore on the primary or a local SQLite database | Guarded transaction |
| VPS, ordinary Redis | RedisStore with a standalone primary, no TTL and no eviction | Revision-fenced final HSET |
| One process | MemoryStore | No durable receipts |

Stop old writers before creating the new types. Older releases do not understand counting descriptors. Existing standard and scalable images are unchanged. Back up every member of a scope at one checkpoint before upgrade. An older deployment must use a separate scope if it cannot read the new type.

## Standalone and Laravel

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

## Authorization and outbox protocol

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

## Layout and integrity

File BLMfile3, database-cbf-v1 and redis-cbf-v1 wrap cbf-v1. The driver binds the name, scope, generation and descriptor. The 96-character canonical hexadecimal shape encodes big-endian capacity, double probability, width, maximum byte budget, packed length, positions, hash count, numerical maximum and data page count. Recompute subset-bound-v1 on load. The outer bitmap-compatible size is the entire page image in bits, with alignment marker 1. It is never used for sampling. Actual masks use typed-v1 and xxh64-floyd-v1 without replacement.

- Page zero is 4096 bytes. It holds the shape digest, 64-bit sequence and sum, 32-bit nonzero and saturation counts, 16-byte directory entries, up to 32 receipts of 64 bytes each and zero padding.
- Each 4096-byte directory holds 256 entries, each with a 14-byte SHA-256 prefix and a 16-bit maximum. The same scheme binds directory pages to the control page. The entry position specifies page identity. The outer checksum also binds the page index and generation. File manifest selectors and digests identify published content. SQL and Redis use a 128-bit control-page digest as the outer revision.
- Packed payload is ceil(mw/8) bytes. Even four-bit positions occupy the high nibble. Unused low padding stays zero. Eight-bit values are unsigned and sixteen-bit words are big-endian. The last data page has exactly the remaining length. Maximum counter values are 15, 255 and 65535.
- Numeric updates preflight the complete distinct mask. Commit groups writes by page and preserves adjacent nibbles. Only affected pages and directories plus page zero change. When a removal touches a page maximum, that bounded page may be rescanned. The aggregate sum equals outstanding multiplicity times k. Nonzero occupancy estimates probability using the conditional subset model. These are not unique item counts.

A complete verify recomputes page summaries and totals. Ordinary operations validate the control page and accessed paths rather than reading unrelated payloads. Structural gates include file length, SQL integer page coverage and Redis catalogue and page lengths. Corruption on an untouched page may remain undetected until access or full verification. A single historical page with an obsolete digest fails against the current parent. Identical bytes are indistinguishable. Checksums detect accidental damage, not a writer capable of forging the whole chain. A coherent historical rollback including its root cannot be detected locally. Fence restores externally.

For a coherent metadata and statistics read use the built-in countingSnapshot() method. See [receipt timing and diagnostic scope](../deployment/production-checks.md#counting-retries).

## Resource and recovery boundaries

The driver ceiling covers packed bytes plus one control page and one directory per 256 data pages. File and database default to 8 MiB and allow up to 32 MiB. Ordinary Redis has a hard 2 MiB image limit. A million positions of expected capacity at 0.001 needs 14377645 counter positions. Even width 4 exceeds the Redis ceiling. Choose a larger backend or partition explicitly. Do not silently switch drivers.

File banks hold two slots per page plus a manifest. SQL adds one row per page plus indexes. Redis adds hash, digest and allocator overhead. These are separate from logical size. Lookup and mutation use bounded page buffers. Metadata scans can still scale with page count. Creation and replacement build a full image and check four image lengths plus 4 MiB against PHP headroom. Redis transport also checks transfer workspace. Leave extra room for allocator, process and concurrent request overhead. A small memory limit can serve reads that cannot build the same filter.

Rebuild consumes one authoritative iterable with repeated values preserved. Pause dispatch at a checkpoint, wait for in-flight events, rebuild, replace the generation and replay only later events with fresh authorization. A revision or generation change during staging causes a conflict. Never retry an already consumed generator. Clear and delete intentionally retire existing state. Prefer clearIfCurrent and deleteIfCurrent on the store with a handle opened by that exact owner.

- On local Linux or Windows files, require reliable locks, flush and same-directory replace-by-rename. The lock covers inactive-slot writes, flush and manifest publication. A failed rename or lost response needs reopening. Never promote pending files manually. Do not use shared hosting or network filesystems without those semantics. Check Windows permissions, file sharing and scanning software on error 5. No unconditional rename retry is used.
- SQL uses the existing guard and owned transactions. Application transactions are refused. Bounded transient retries happen before commit after cleanup. Uncertain counting writes quarantine the store connection. Check migration state, privileges, table engine and connection ownership. Use a new primary connection for recovery.
- Redis validates the scope, current revision and selected pages, then publishes with one HSET. Lua sees packed values as bytes and revisions as strings. Only confirmed CAS conflicts can retry. Require a supported standalone client, no pipelines or transactions, no eviction and no expiry. Lost replies, persistence settings, replication lag and failover can invalidate receipt history. A missing scope is never evidence of negative membership.

Logical atomicity and process termination tests do not establish server crash or physical power-loss durability. Restore only a consistent complete scope. Verify it against an external checkpoint and rebuild from authoritative records if any outcome remains in doubt.
