# Contributing

Use Composer 2 and 64-bit PHP 8.2–8.5 with xxh64. From the repository root, run

```sh
composer install
composer test
composer check
```

`composer test` runs PHPUnit. Use `composer test:unit` for focused behavior and `composer test:contract` for shared store guarantees. `composer check` repeats PHPUnit and adds strict metadata validation, a standalone smoke test, PHPStan and Pint. Use `composer format` to apply Pint. Neither Python nor a running Laravel or Redis service is required for these checks.

## Optional checks

- **Laravel and storage** — Use disposable consumers for discovery, configuration and driver integration. The Laravel PHPStan configuration needs the Laravel 12 consumer.
- **Independent references** — Python 3.11+ checks mathematical models, frozen vectors and documentation. Some generators also use Python xxhash. Run `python tools/release/docs.py` after documentation changes.
- **Concurrency and recovery** — Run process and fault tests only against disposable infrastructure with synthetic data. Never use production credentials or shared services.
- **Benchmarks** — Record versions, hardware, workload and trial counts. Keep timing results separate from correctness assertions.
- **Release verification** — Build both ZIPs and install them in independent consumers before proposing distribution changes.

See the [source checkout guides](https://github.com/metaphorized-soul/laravel-bloom/tree/main/docs/development) for testing, independent verification and design decisions. The [tools guide](https://github.com/metaphorized-soul/laravel-bloom/blob/main/tools/README.md) covers Docker and release checks.

## Changes and review

Preserve the `SunnyNath\Bloom` namespace and keep installation free of Node.js requirements. Keep Core independent of frameworks and Laravel and Redis optional. Use strict types. Preserve PHP 8.2 compatibility on Windows and Linux. Follow the [correctness rules](docs/reference/extensions.md#membership-guarantees). Surface unavailable stores explicitly. Never silently switch drivers or interpret an unavailable filter as empty. Version persistent formats and avoid unsafe deserialization.

Before proposing a backend, check the [driver matrix](docs/driver-selection.md) and explain its failure modes, atomicity and recovery against the [driver contracts](docs/reference/extensions.md#driver-extensions). For hashing, encoding or storage changes, identify readable images and describe migration, verification and rollback under the [compatibility policy](docs/upgrading.md).

Include a deterministic regression test with a fix. Describe the affected drivers, public API, storage compatibility, migration steps and relevant statistical assumptions. Update the documentation and report which checks you ran. Keep unrelated changes separate.

For bug reports include a minimal reproduction, versions and sanitized expected and actual results. Follow [private reporting instructions](SECURITY.md) for security issues.
