# Portable scalable filters

Use a standard filter for a known size and a single mask lookup. A scalable filter keeps every earlier bitmap and grows on demand. Use [persistent storage](scalable-persistence.md) for file, SQL and ordinary Redis. Native RedisBloom has separate semantics.

## Design decision

Reusing identical hash inputs would reuse the same draw before reduction across layers, especially visible at equal or related moduli. The scalable layer domain is ASCII SBF followed by byte 01, a four-byte unsigned big-endian zero-based layer index and the exact typed-v1 frame. Feed that to xxh64-floyd-v1. The profile is sbf-layer-v1. Domain separation avoids systematic identical draws without claiming independence. Encode once per operation. Each visited layer temporarily copies the frame and each hash draw hashes a prefixed copy. Peak scratch is linear in input length, independent of layer count. Bound untrusted input upstream.

## Planning and probability

For initial capacity n, integer growth g, requested probability P and ratio r, layer i receives n*g^i slots and P*(1-r)*r^i probability. The finite geometric sum for L layers is P*(1-r^L), tending to P. The union bound needs no independence. The standard subset sizing model still assumes uniform masks. Neither sizing nor domain separation guarantees an observed rate.

Plan sequentially with checked integer multiplication and float64 multiplication of the preceding budget. Sum positive terms directly, avoiding subtraction of near-equal powers. Reject an increment that cannot advance the sum or would exceed P. The subset-bound-v1 minimum 1e-9 stops planning before numerical underflow. Standard FilterSizer retains its log1p/expm1 policy. Calculations are binary floating approximations, not arbitrary precision. The independent Decimal grid checks relative errors, dimensions and totals.

Allocate layer zero immediately. After its designed count of state-changing insertions, the next value excluded by all layers starts a new bitmap. A positive anywhere returns Unchanged, including false positives. This is safe only because all layers survive until whole-generation replacement. No exact unique count is known. Queries never grow the filter. Errors propagate. A failure before publishing a layer leaves the old bitmaps and counters intact. Batches make one ordered pass and may retain a successful prefix.

## Study protocol fixed before execution

Use disjoint deterministic sequences and two-sided Wilson intervals with z=3.29. FAIL on a retained miss, a positive on empty, or a lower endpoint above twice the request. WARN when the lower endpoint exceeds the request. Flag fewer than 30 expected hits at the target as underpowered. Rows share probes across growth phases. Intervals are descriptive per row without family-wise correction. Zero hits is not proof of zero probability.

## Configuration and failure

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

## Stores and Laravel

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

## Reading statistics

The immutable snapshot includes options, layers, per-layer changes, activeLayer (zero-based), capacity, bits, occupied, bytes, remainingBytes and occupancy (occupied divided by all usable bits). Each layer provides its own dimensions, requested rate, hash count, bytes, occupancy and conditionalErrorRate. allocatedRate sums allocated targets. estimatedAtCapacity sums design estimates and estimatedRate sums conditional occupancy estimates, both capped at one. They are model-based union estimates. Empirical rates come only from measured negative probes. A negative lookup visits every layer, paying the sum of their individual hashing and test costs. Earlier exits depend on workload. See [persistent storage](scalable-persistence.md).

## Reproduction

Run `php -n tests/Scalable/reference.php`, `php -n tests/Scalable/study.php`, `php -n tests/Scalable/study.php --extended` and `php -n tests/Scalable/benchmark.php` from an installed checkout. The independent `python3 tests/reference_scalable.py` uses the same development-only xxhash module as the standard reference. The Docker core stage runs the ordinary study on PHP 8.4 and both references across the matrix. The benchmark reports microseconds. Each rollover and first insertion is a single event, so its percentiles reduce to that sample. Negative probes are disjoint inputs that may produce false positives.
