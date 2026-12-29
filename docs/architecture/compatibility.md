# Compatibility plan

Core targets PHP 8.2–8.5 on Windows and Linux. No runtime extensions beyond standard PHP are required. The current contracts work with platform integers. See [ADR 2](../decisions/002-hashing.md) for the 64-bit sizing and indexing requirement. The generator verifies built-in xxh64 at construction and fails explicitly if unavailable. Foundation and encoder have no 64-bit gate. The [vectors](test-vectors.md) target 64-bit hosts. R1 retains typed-v1 but replaces the unreleased double-hash profile with xxh64-floyd-v1 under subset-bound-v1. Reject unknown profile pairs. Persist exact dimensions across machines because libm rounding near whole-bit boundaries can differ.

Composer resolves development tools against 8.2.0. The selected [PHPUnit 11.5](https://github.com/sebastianbergmann/phpunit/blob/11.5/composer.json) requires PHP >=8.2, [PHPStan 2](https://github.com/phpstan/phpstan/blob/2.1.x/composer.json) supports ^7.4 or ^8.0 and [Pint 1.30.7](https://github.com/laravel/pint/blob/v1.30.7/composer.json) requires ^8.2.0. Check actual platform requirements in CI. Revisit tooling as support windows change.

Future integration jobs intersect the [Laravel release table](https://laravel.com/docs/13.x/releases#support-policy) with package targets.

| Laravel | PHP minors |
|---|---|
| 10 | 8.2, 8.3 |
| 11 | 8.2, 8.3, 8.4 |
| 12 | 8.2, 8.3, 8.4, 8.5 |
| 13 | 8.3, 8.4, 8.5 |

These are candidates only. Isolate integration dependency resolution per job, respect security advisories and upstream end of support, and verify Testbench constraints before claiming support. Add optional suggestions and conflicts when actual adapters exist.
