# Independent verification

Run commands from a trusted source checkout after following [test setup](testing.md). Keep generated data and credentials out of version control. For archive comparison and the historical upgrade probe, see [distribution checks](../../tools/README.md#distribution-checks).

## Local checkout

Place the source in a sibling directory called `laravel-bloom`. From a fresh consumer project with a `composer.json` file, run

```sh
composer config repositories.bloom path ../laravel-bloom
composer require "sunnynath/laravel-bloom:@dev"
composer check-platform-reqs
```

For an isolated ZIP install use the source repository's `tools/release/consumer.py` with the Composer archive. It assigns a local development version only to the consumer repository. Do not carry that override into production.

Use `python tools/release/api.py` to inventory candidate API changes. Compare the results with the [compatibility policy](../upgrading.md).

## Portable vectors and diagnostics

Run `composer test` on 64-bit PHP. tests/Fixtures/portable-v1.json preserves typed-v1 bytes, the original 70 unsigned reductions, 18 progression vectors and nine conventional sizing examples. The historical PHP implementation is test-only. floyd-v1.json freezes the same 18 frames with m, k, ordered positions and per-ordinal hex digests plus 12 revised sizing cases.

Use Python 3.13 with xxhash 4.1.0 in isolation for optional verification. Run `python tests/reference.py` first, then `python tests/reference_r1.py`. The latter reuses checked frames, uses unbounded modulo and combinations, searches all k with 90-digit Decimal arithmetic and enumerates historical masks. Add --probe for the revised integer and prefix trials. Add --cost with bench output on standard input to count historical retries. Use --write only for reviewed fixture creation. Never replace historical answers to hide a mismatch.

Run `php -n tests/Diagnostics/study.php` with `baseline` for four integer cases, study for five families across 40 shapes or bench for five timing samples. Accuracy rows show profile, capacity, target, bits, k, estimate, family, occupancy, probes, false positives and observed rate. Each PHP trial rechecks every insertion. Bench rows show profile, capacity, target, bits, k, median milliseconds per 5000, sequences/second and incremental peak PHP bytes. Diagnostics use test-only byte strings and no persistent storage.

The full study runs 400 trials with 20,000 probes each. Run it separately from CI. For packed payloads, see [bitmap verification](testing.md#bitmap-accuracy-and-performance).

## File fixtures

tests/Fixtures/file-v1.json stores exact head and data hex for nine deterministic images. The source and count fields select a zero-based case and prefix of rows in binary-v1.json. Namespace fixtures has no tenant. The name hashes to a deterministic fixture generation, then the generation hashes to its revision, both truncated to 16 raw bytes. Only test fixtures use deterministic IDs. Run `python tests/reference_file.py` to independently reconstruct and compare every byte. FileStoreTest installs and opens those images and compares the logical payload with StandardBloomFilter.

The six additional file-pages-v1.json images use explicitly validated dimensions for 4095, 4096, 4097 (both final selectors), 8192 and 9001 logical bytes. Run `python tests/reference_pages.py` to reconstruct them. Inactive slots deliberately contain nonzero data. Full verification applies to selected bytes only.

## Scalable filter studies

Run `php -n tests/Scalable/reference.php`, `php -n tests/Scalable/study.php`, `php -n tests/Scalable/study.php --extended` and `php -n tests/Scalable/benchmark.php` from an installed checkout. The independent `python3 tests/reference_scalable.py` uses the same development-only xxhash module as the standard reference. The Docker core stage runs the ordinary study on PHP 8.4 and both references across the matrix. The benchmark reports microseconds. Each rollover and first insertion is a single event, so its percentiles reduce to that sample. Negative probes are disjoint inputs that may produce false positives.

Use disjoint deterministic sequences and two-sided Wilson intervals with z=3.29. FAIL on a retained miss, a positive on empty, or a lower endpoint above twice the request. WARN when the lower endpoint exceeds the request. Flag fewer than 30 expected hits at the target as underpowered. Rows share probes across growth phases. Intervals are descriptive per row without family-wise correction. Zero hits is not proof of zero probability.

## Compatibility evidence

Composer resolves development tools against 8.2.0. The recorded versions include [PHPUnit 11.5](https://github.com/sebastianbergmann/phpunit/blob/11.5/composer.json) (PHP >=8.2), [PHPStan 2](https://github.com/phpstan/phpstan/blob/2.1.x/composer.json) (^7.4 or ^8.0) and [Pint 1.30.7](https://github.com/laravel/pint/blob/v1.30.7/composer.json) (^8.2.0). Check actual platform requirements in CI. Revisit tooling as support windows change.

Windows x64 results with real framework consumers, using the [current](https://laravel.com/docs/13.x/releases#support-policy) and [historical](https://laravel.com/docs/11.x/releases#support-policy) PHP ranges. These results describe compatibility only. Use maintained framework releases in production.

| laravel/framework | PHP versions passed |
| --- | --- |
| 10.50.5 | 8.2.29, 8.3.28 |
| 11.57.2 | 8.2.29, 8.3.28, 8.4.15 |
| 12.78.0 | 8.2.29, 8.3.28, 8.4.15, 8.5.0 |
| 13.49.0 | 8.3.28, 8.4.15, 8.5.0 |

Each major used one production installation across the listed runtimes. See [disposable Laravel consumers](testing.md#disposable-laravel-consumers) for setup.

## Architecture decisions

- [ADR 1 — One installable core](decisions/001-boundaries.md)
- [ADR 2 — Distinct portable positions with Floyd sampling](decisions/002-hashing.md)
- [ADR 3 — One object per memory generation](decisions/003-memory-generations.md)
- [ADR 4 — Optional Laravel adapter](decisions/004-laravel-scopes.md)
- [ADR 5 — Shadow pages with one atomic manifest](decisions/005-file.md)
