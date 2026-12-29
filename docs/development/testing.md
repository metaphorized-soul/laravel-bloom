# Verification

Use composer validate --strict, composer test (or composer test:unit), composer analyse and composer format:check. composer check runs the read-only suite. composer format applies Pint. Check installed PHP extensions with composer check-platform-reqs. CI resolves dependencies on Linux PHP 8.2–8.5 and Windows 8.4. Run GitHub Actions separately from local checks.

composer check also runs php -n tests/standalone.php with a source-only autoloader. It exercises sizing, encoding, indexing and real standalone membership without Composer dependencies. PHPUnit reads [frozen vectors](../architecture/test-vectors.md) directly, including in CI. Python is optional for independent review.

Run php -n tests/Diagnostics/study.php baseline, study or bench separately for R1 comparisons. The full study runs 400 trials with 20,000 probes each and may take several minutes. Keep these diagnostics outside CI. See [fixture verification](../architecture/test-vectors.md) for independent checks.

## BLOOM-003 diagnostics

Run php -n tests/Diagnostics/accuracy.php to recheck all inserted values and 200000 disjoint probes per capacity against the four R1 counts. Run php -n tests/Diagnostics/packed.php for three-trial medians. Columns are capacity, bits, expected bytes, actual bytes, build ms, live byte delta, insertion peak delta, inserts/s, present/s, unseen/s, batch inserts/s, 10000 sets in ms, checked count read in ns and snapshot copy bytes. The final line times 100 long strings.

In the optional Python xxhash environment run python tests/reference_binary.py to check binary-v1.json. Its --write flag regenerates only the new binary vectors. Python combines the R1 subset model with integer masks, big-endian output and exact combinations. PHPUnit directly checks these fixtures on every CI runtime.

## BLOOM-004

composer test:contract runs the shared FilterStoreContract through MemoryStoreContractTest. Implement store() with a fresh isolated scope when adding a driver. Test optional lifecycle capabilities separately. composer test and composer check include both Contract and Unit suites. The standalone smoke check opens a named filter without vendor autoloading.

Run php -n tests/Diagnostics/memory_accuracy.php for the creator, opened and rebuilt paths alongside accuracy.php. Run php -n tests/Diagnostics/memory_store.php for five-trial medians. Columns are capacity, payload, direct and store create ms, live deltas, 1000 open and compatible resolution times in ms, retained handle bytes, clear and rebuild ms, reserved and incremental peak bytes, delete ms, then direct and handle rates for add, positive, negative and duplicate batch operations. It inspects private payloads by reflection only for weak-reference reclamation checks.

## Future contract suite

Run the same lifecycle and ordered batch cases against every driver, gating optional operations on advertised flags. After acknowledged inserts probe all inserted values on the same healthy generation, including after restart for persistent drivers. Estimate false positives with deterministic disjoint samples at specified loads and a precomputed binomial tolerance. Never require all unseen probes to be absent.

Race creators with matching and incompatible settings and synchronize multiple writers on shared chunks. Kill processes before and after publication, corrupt headers and truncate payloads. Force eviction, client disconnects and backend outages. Require explicit failure or unknown and verify recovery from the last committed data. During rebuilds keep writing and verify cutover retains acknowledged changes without exposing partial state. Exercise tenant isolation, prior format fixtures, incompatible migrations and rollback. Test native clients separately.

## Disposable Laravel consumers

From the repository root with Composer available, run the following in order. Use a clean checkout for fresh resolutions. Consumers in .build are disposable and link back to this package.

```sh
php tests/Laravel/prepare.php standalone
composer --working-dir=.build/consumer-standalone install --no-dev --no-interaction
php -n tests/Laravel/standalone.php
php tests/Laravel/prepare.php 12
composer --working-dir=.build/consumer-12 install --no-dev --no-interaction
composer test:laravel -- 12
composer analyse:laravel
```

Repeat preparation, installation and `php tests/Laravel/run.php 12` with 10, 11 or 13 substituted for 12 on a [compatible runtime](../architecture/compatibility.md). The analysis script uses 12. For another major use `php vendor/bin/phpstan analyse -c phpstan.laravel.neon -a .build/consumer-13/vendor/autoload.php --no-progress` after installing that consumer. The runner exercises real Artisan discovery, publishing, cache builds and fresh boots. Do not point it at a production application.

## BLOOM-006

Run composer check, then python tests/reference_file.py and python tests/file_process.py. Pass a PHP executable as the last argument to select a runtime. Python 3.13 launches independent PHP workers with bounded file barriers, kills selected workers and removes only its disposable directory. tests/File/worker.php intercepts unqualified file functions in its own test process. Production has no fault toggles. Run the Laravel consumer commands above for cached A/B/C persistence as well as prior coverage.

For diagnostic accuracy run the following in sequence. Replace run123 with one fresh shared label each time. Files go under .build/accuracy. Leave time for 2.4 million file-backed probes across three runs.

```sh
php -n tests/Diagnostics/file_accuracy.php creator run123
php -n tests/Diagnostics/file_accuracy.php opened run123
php -n tests/Diagnostics/file_accuracy.php rebuilt run123
php -n -d memory_limit=32M -d disable_functions=exec,system,passthru,shell_exec,proc_open,popen tests/Diagnostics/file_cost.php
```

The cost script counts bytes requested via fread and fwrite. Lock100 includes open, validation, locking and close. File sizes exclude allocation rounding. Tests use dedicated random scopes in .build. Retire disposable scopes only when test processes have stopped.

## BLOOM-006-R1

Run python tests/reference_pages.py and python tests/file_process.py from the project root. The latter runs independent processes with real kills at test-only barriers plus separate fault returns and exceptions. Never use optimized Python mode because assertions check observed results. Reopen checks compare every selected byte against the direct filter. Run php -n -d memory_limit=16M tests/File/memory.php and repeat with 32M, 64M and -1. Each invocation creates an isolated scope and deletes its filter.

After preparing the Laravel 12 consumer, run php tests/File/cost.php while that disposable application is idle. Five trials use fresh scopes. The facade trial reuses the resolved manager, scoped drops scoped bindings before measurement. recover leaves a truncated pending file before reopening. Counters cover only the PHP file driver. Full scans count complete payload equivalents in pages. Reproduce baseline using this diagnostic with the previous BLOOM-006 source and matching consumer. The baseline verify row uses the old full open.
