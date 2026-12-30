# Counting Bloom filters

**Only remove an outstanding insertion confirmed independently for the exact typed value in the current generation.** Resolve ambiguous outcomes before issuing another operation. A successful numerical decrement proves nothing about which item contributed the counters. Serialize concurrent ledger decisions so two callers cannot spend the same occurrence. Keep a source of truth outside the filter. Rebuild from its complete multiset if synchronization is uncertain.

## Use

See the [standalone example](../../README.md#counting-filters). With a named store, keep the owner alive throughout the operation.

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

Manager creation uses existing name routes and strict size defaults. CountingCreation is optional. Built-in file, SQL, Redis and RedisBloom stores cannot create counting filters. No fallback or new required configuration. Use bloom:info within the live application scope for schema 1 diagnostics. Independent Artisan invocations, processes, requests and worker scopes do not share these handles. No removal command is provided. Doctor stays read-only.

## Contract

Each add including a duplicate returns Insertion::Changed and contributes one occurrence. removeKnownPresent returns void on success. The final valid removal can leave a positive response due to other values. A zero at any position means DefinitelyAbsent under valid use. All positive means PossiblyPresent. Local failures throw, with no unknown converted to absence. Invalid typed inputs fail before writes. addMany, checkMany and mightContainMany consume the iterable once in order. An exception discards results and keeps completed writes. Use an explicit loop for removals and track each acknowledgment.

Every operation frames one typed-v1 integer or string. Integer 1 and string "1" remain distinct inputs. Reusing xxh64-floyd-v1 gives the same k distinct positions as a standard bitmap independent of width. Preflight a complete mask, then write each validated value while preserving its current neighbor. CounterOverflow or CounterUnderflow leaves every byte and aggregate unchanged. Clamping would lose a contribution and allow a later valid removal to erase a retained item. Repeated identical adds can overflow even at low occupancy. A saturated counter blocks only masks touching that position.

**Intentional misuse in tests only.** At capacity 1 and target 0.1, integers 1 and 4 both select positions 1 and 2 among five. After inserting only 1, removing 4 clears both positions. The retained integer becomes a false negative. This violation is excluded from accuracy results.

## Dimensions and resources

CountingFilterOptions accepts exactly capacity (positive integer, default 100000), error_rate (finite float from 1e-9 inclusive to 1 exclusive, default 0.001), counter_bits (integer 4, 8 or 16, default 8) and max_bytes (positive integer, default 8388608). Planning allocates no image. As for [portable sizing](sizing.md), capacity and m are at most 2^47−1 on 64-bit PHP and k is at most 64. Impossible shapes fail. Capacity describes expected distinct outstanding typed inputs. It is a soft target. Above capacity accuracy can degrade.

The options expose dimensions, byteCount, maximum and maxBytes. dimensions.bitCount means m positions. dimensions.byteCount describes the equivalent standard bitmap. Use options.byteCount for the actual ceil(mw/8) bytes. Even indexes occupy the high nibble at width 4. Odd indexes occupy the low nibble and unused low padding stays zero. Width 8 uses unsigned bytes. Width 16 uses high byte first. The numerical maximum is 2^w−1. The largest possible sum (2^47−1) × 65535 fits signed 64-bit arithmetic. Only internal allocations from zero are supported. No raw image imports, public counter setters or serialized storage are accepted.

Store defaults allow 8 MiB per filter, 32 MiB total and 1024 names. Both active and staged images count during replacement. Allocation checks PHP memory_limit with 4 MiB headroom. Allocator fragmentation, disabled limits, OS constraints, application objects, input frames and batch result lists remain separate. Avoid retaining raw strings through introspection, which can trigger copy-on-write. No ordinary operation copies the image. Working storage for a mask is O(k) plus the encoded input.

## Measurements

countingStatistics returns an immutable snapshot. nonzero, zero, sum, saturated and maximumObserved describe the current counters. occurrences = sum/k counts outstanding acknowledged occurrences under the contract. Neither maximum nor sum gives distinct cardinality. occupancy = nonzero/m. The maximum is cached and can require one O(m) scan after decrementing a maximum. Ordinary add, remove and membership do not scan the image.

The nonzero support of valid contributions equals the standard filter over the distinct outstanding set. For b nonzero positions the conditional probability under independent uniform masks is C(b,k)/C(m,k), computed by multiplying k bounded ratios. For b below k it is zero. Width affects storage and overflow risk only. conditionalErrorRate estimates current probability. options.dimensions.estimatedErrorRate gives the subset-bound-v1 design estimate for capacity. Compare empirical rates separately. No guarantee applies against chosen inputs.

See [future persistence constraints](counting-persistence.md).
