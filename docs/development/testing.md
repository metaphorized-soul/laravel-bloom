# Verification

For Docker Desktop with Ubuntu under WSL2 or native Linux, see the [disposable integration runner](../../tools/integration/README.md). Use `bash tools/integration/run.sh --full` for the upstream matrix and `--full-accuracy` separately for the extended study.

Use composer validate --strict, composer test (or composer test:unit), composer analyse and composer format:check. composer check runs the read-only suite. composer format applies Pint. Check installed PHP extensions with composer check-platform-reqs. CI resolves dependencies on Linux PHP 8.2–8.5 and Windows 8.4. Run GitHub Actions separately from local checks.

composer check also runs php -n tests/standalone.php with a source-only autoloader. It exercises sizing, encoding, indexing and real standalone membership without Composer dependencies. PHPUnit reads [frozen vectors](../reference/mathematics.md#compatibility-and-membership-diagnostics) directly, including in CI. Python is optional for independent review.

Run php -n tests/Diagnostics/study.php baseline, study or bench separately for hash profile comparisons. The full study runs 400 trials with 20,000 probes each and may take several minutes. Keep these diagnostics outside CI. See [fixture verification](../reference/mathematics.md#compatibility-and-membership-diagnostics) for independent checks.

## Bitmap accuracy and performance

Run php -n tests/Diagnostics/accuracy.php to recheck all inserted values and 200000 disjoint probes per capacity against the four frozen counts. Run php -n tests/Diagnostics/packed.php for three-trial medians. Columns are capacity, bits, expected bytes, actual bytes, build ms, live byte delta, insertion peak delta, inserts/s, present/s, unseen/s, batch inserts/s, 10000 sets in ms, checked count read in ns and snapshot copy bytes. The final line times 100 long strings.

In the optional Python xxhash environment run python tests/reference_binary.py to check binary-v1.json. Its --write flag regenerates only the new binary vectors. Python combines the subset sampling model with integer masks, big-endian output and exact combinations. PHPUnit directly checks these fixtures on every CI runtime.

## Memory store contracts

composer test:contract runs the shared FilterStoreContract through MemoryStoreContractTest. Implement store() with a fresh isolated scope when adding a driver. Test optional lifecycle capabilities separately. composer test and composer check include both Contract and Unit suites. The standalone smoke check opens a named filter without vendor autoloading.

Run php -n tests/Diagnostics/memory_accuracy.php for the creator, opened and rebuilt paths alongside accuracy.php. Run php -n tests/Diagnostics/memory_store.php for five-trial medians. Columns are capacity, payload, direct and store create ms, live deltas, 1000 open and compatible resolution times in ms, retained handle bytes, clear and rebuild ms, reserved and incremental peak bytes, delete ms, then direct and handle rates for add, positive, negative and duplicate batch operations. It inspects private payloads by reflection only for weak-reference reclamation checks.

## Driver failure scenarios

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

Repeat preparation, installation and `php tests/Laravel/run.php 12` with 13 substituted for 12 on a [compatible runtime](../reference/extensions.md#compatibility-plan). Use the isolated integration runner for the frozen Laravel 10 and 11 graphs with known advisories. The analysis script uses 12. For another major use `php vendor/bin/phpstan analyse -c phpstan.laravel.neon -a .build/consumer-13/vendor/autoload.php --no-progress` after installing that consumer. The runner exercises real Artisan discovery, publishing, cache builds and fresh boots. Do not point it at a production application.

## Filesystem integrity and concurrency

Run composer check, then python tests/reference_file.py and python tests/file_process.py. Pass a PHP executable as the last argument to select a runtime. Python 3.13 launches independent PHP workers with bounded file barriers, kills selected workers and removes only its disposable directory. tests/File/worker.php intercepts unqualified file functions in its own test process. Production has no fault toggles. Run the Laravel consumer commands above for cached A/B/C persistence as well as prior coverage.

For diagnostic accuracy run the following in sequence. Replace run123 with one fresh shared label each time. Files go under .build/accuracy. Leave time for 2.4 million file-backed probes across three runs.

```sh
php -n tests/Diagnostics/file_accuracy.php creator run123
php -n tests/Diagnostics/file_accuracy.php opened run123
php -n tests/Diagnostics/file_accuracy.php rebuilt run123
php -n -d memory_limit=32M -d disable_functions=exec,system,passthru,shell_exec,proc_open,popen tests/Diagnostics/file_cost.php
```

The cost script counts bytes requested via fread and fwrite. Lock100 includes open, validation, locking and close. File sizes exclude allocation rounding. Tests use dedicated random scopes in .build. Retire disposable scopes only when test processes have stopped.

## File publication and recovery costs

Run python tests/reference_pages.py and python tests/file_process.py from the project root. The latter runs independent processes with real kills at test-only barriers plus separate fault returns and exceptions. Never use optimized Python mode because assertions check observed results. Reopen checks compare every selected byte against the direct filter. Run php -n -d memory_limit=16M tests/File/memory.php and repeat with 32M, 64M and -1. Each invocation creates an isolated scope and deletes its filter.

After preparing the Laravel 12 consumer, run php tests/File/cost.php while that disposable application is idle. Five trials use fresh scopes. The facade trial reuses the resolved manager, scoped drops scoped bindings before measurement. recover leaves a truncated pending file before reopening. Counters cover only the PHP file driver. Full scans count complete payload equivalents in pages. Reproduce baseline using this diagnostic with the original filesystem implementation and matching consumer. The baseline verify row uses the old full open.

## Database integration

Run composer test with pdo_sqlite. From the repository root use the following commands with PHP CLI and Python 3. The process suite requires child processes and the reference requires Python xxhash. Use a fresh alphanumeric label in place of run123 for each three-stage comparison.

```sh
php tests/Database/engine.php
python tests/database_process.py
php tests/Database/accuracy.php creator run123
php tests/Database/accuracy.php opened run123
php tests/Database/accuracy.php rebuilt run123
python tests/Database/reference.py run123
php tests/Database/cost.php
```

The first two use real SQLite files by default. To test a server set BLOOM_TEST_DSN, BLOOM_TEST_USER and BLOOM_TEST_PASSWORD only for those two commands. Use an isolated empty disposable database exclusively. Tests create random table prefixes and intentionally alter test storage engines on MySQL and MariaDB. Destroy the disposable instance afterwards. See the [integration runner](../../tools/integration/README.md) for service setup. Do not use production credentials.

The process harness uses test-only PDO instrumentation, file barriers, timeouts, independent readers and writers, real process kills, and explicit exceptions before and after commit. The benchmark records five samples per operation and 25 per lookup path. SQL and BLOB counters refer only to database statements. A zero in another driver’s SQL column says nothing about physical I/O. Diagnostic databases and filesystem images remain in ignored .build for review. See the [installation guide](../reference/database.md#transactional-database-storage) and the existing Laravel consumer commands above.

## SQLite encoding compatibility

Run these from the project root. The first command uses Python 3.10+ and its standard library alone. It checks the original and corrected projections against vectors.json without requiring a database server or any previous run. The PHP scripts require Composer autoload and pdo_sqlite.

```sh
python tests/Database/encoding.py
php tests/Database/encoding.php
php -d memory_limit=12M tests/Database/bounded.php UTF-8
php -d memory_limit=12M tests/Database/bounded.php UTF-16le
php -d memory_limit=12M tests/Database/bounded.php UTF-16be
```

The PHP encoding test creates files under .build, checks the persisted encoding, imports unmodified database-v1 vectors, reopens them and compares mutations and multi-page images to StandardBloomFilter. The operation samples count SQL statements excluding transaction control and count logical pages. Timings from a single run are diagnostic.

## Database resource limits and recovery

Use php -d memory_limit=12M tests/Database/bounded.php for the SQLite malformed-value subprocess. Run python tests/Database/reference.py with Python xxhash to verify vectors.json without a PHP run. Add a run label to check the original full accuracy images too. The engine command includes retries.php. Process tests include four synchronized writers on one name, different names and separate prefixes. The cost command uses the same disposable DSN environment as the server tests when set. Unset those variables for memory, file and SQLite comparisons.

On a machine with Docker and pdo_pgsql, use this isolated PostgreSQL example from the repository root in Bash. Use a fresh shell and wait for readiness before running tests.

```bash
set -eu
export BLOOM_TEST_USER=bloom_ci BLOOM_TEST_PASSWORD="$(openssl rand -hex 24)"
export BLOOM_TEST_DSN='pgsql:host=127.0.0.1;port=55432;dbname=bloom_ci'
id=$(docker run -d --rm -p 127.0.0.1:55432:5432 -e POSTGRES_USER=bloom_ci -e POSTGRES_DB=bloom_ci -e POSTGRES_PASSWORD="$BLOOM_TEST_PASSWORD" postgres:16)
trap 'docker stop "$id"' EXIT
for i in {1..60}; do
  docker exec "$id" pg_isready -h 127.0.0.1 -U bloom_ci -d bloom_ci && break
  sleep 1
done
php tests/Database/engine.php
python3 -u tests/database_process.py
php tests/Database/cost.php
```

With the Laravel 12 consumer installed and its config cache cleared, php tests/Laravel/provision.php exercises a private SQLite migration batch. php tests/Laravel/server.php requires an isolated server DSN, its PDO extension and pdo_sqlite. The MySQL test terminates only its own disposable connection. No production connection is suitable.

## Standard Redis integration

Use an empty disposable loopback primary only. The failure suite creates a temporary ACL user and disconnects a test client. Supply BLOOM_REDIS_PORT and optionally BLOOM_REDIS_TEST_PASSWORD. Use PHP with a tested PhpRedis build and pdo_sqlite, and Python with xxhash. The Predis 2.3 fixture has known advisories. Install it only for isolated compatibility tests with synthetic data. For example in Bash with a private server listening on 6380 run

```sh
mkdir -p .build/redis8
cp tools/integration/predis/composer.{json,lock} .build/redis8/
composer --working-dir=.build/redis8 install --no-dev --no-interaction --no-plugins --no-scripts
python tools/integration/audit.py .build/redis8 predis
export BLOOM_REDIS_AUTOLOAD="$PWD/.build/redis8/vendor/autoload.php"
export BLOOM_REDIS_PORT=6380
php tests/Redis/engine.php
php tests/Redis/failures.php
php tests/Redis/catalogue.php
php tests/Redis/expiration.php
php tests/Redis/resources.php
php vendor/bin/phpunit tests/Redis/RedisStoreContractTest.php
BLOOM_REDIS_CLIENT=phpredis php vendor/bin/phpunit tests/Redis/RedisStoreContractTest.php
python -u tests/Redis/process.py
php tests/Redis/accuracy.php
python tests/Redis/reference.py
php tests/Redis/cost.php
php -d memory_limit=10M tests/Redis/limits.php
php tests/Redis/laravel.php 12 predis
php tests/Redis/laravel.php 12 phpredis
```

Prepare the corresponding Laravel consumer first for the last two commands. Substitute 10, 11 or 13 for the other consumers. Run tests/Redis/eviction.php only on a separate empty private server configured with 32 MiB maxmemory and volatile-ttl, with BLOOM_REDIS_EVICTION_TEST=private. It deliberately creates memory pressure. Never run these tests on a shared endpoint. See the [Linux runner](../../tools/integration/README.md) for service isolation.

## Native RedisBloom

Use the same isolated loopback client setup as the standard Redis tests. Use php tests/RedisBloom/absence.php only on a server without Bloom commands. For positive integration use a separate empty disposable native server. The fault harness deliberately leaves partial state. Discard the private server afterwards. Never point it at application data.

```sh
php tests/RedisBloom/preflight.php
php tests/RedisBloom/engine.php
for suite in responses ownership damage scaling leases fencing; do php "tests/RedisBloom/$suite.php"; done
python3 tests/RedisBloom/reference_regression.py
php vendor/bin/phpunit tests/RedisBloom/RedisBloomStoreContractTest.php
BLOOM_REDIS_CLIENT=phpredis php vendor/bin/phpunit tests/RedisBloom/RedisBloomStoreContractTest.php
php tests/RedisBloom/faults.php
python -u tests/Redis/process.py --native
php tests/Redis/laravel.php 12 predis redisbloom
php tests/Redis/laravel.php 12 phpredis redisbloom
php tests/RedisBloom/accuracy.php
php tests/RedisBloom/cost.php
```

Prepare the matching disposable Laravel consumers first. The integration matrix pairs PHP 8.2–8.5 with Laravel 10–13. The preflight records sanitized INFO and runs actual commands, including binary membership, fixed saturation and expansion. The process harness separates Predis faults from native-extension and mixed concurrency. For the much longer two-seed study use php tests/RedisBloom/accuracy.php --full. The maximum load exceeds three million submissions. Run on dedicated infrastructure. Use php tests/RedisBloom/cost.php --portable to measure just the comparison drivers. Measure command counters only without competing traffic.

### Disposable Linux run

From a clean checkout on a Linux Docker host with PHP 8.4 CLI, PhpRedis 6.2, PDO SQLite, the Composer platform requirements, Composer 2, Python 3, OpenSSL and GNU timeout, run the following. The script installs development dependencies locally, prepares a disposable Laravel consumer and removes only the containers it starts. Docker is optional for package users. Set LARAVEL_MAJOR to choose another compatible consumer.

```sh
bash tests/RedisBloom/run.sh
# Extended study on dedicated hardware
bash tests/RedisBloom/run.sh --full
```

The runner uses random loopback ports and temporary authentication. Keep it on disposable infrastructure. The ownership suite temporarily creates one scope-limited ACL user. The eviction suite requires a fresh 32 MiB volatile-ttl instance and explicit private opt-in. The normal server runs with persistence disabled. Discard all test data after the run. For additional RESP3 diagnostics install redis==6.4.0 in a Python virtual environment and run tests/RedisBloom/protocol.py against the private positive service with the same environment. Use the integration runner’s `--full-accuracy` option for the extended study. The PHP package requires neither Python nor Docker.

### Accuracy interpretation

The default study has 108 rows, one fixed seed and 100,000 disjoint probes per row. Extended mode uses two seeds, five capacities through one million and 500,000 probes on each of 360 rows. Both feed the same mixed integers, strings and binary values to native and portable filters. Load is cumulative. Probe sets repeat across loads so rows are dependent. The portable comparison above capacity is a stress result.

Report two-sided Wilson score limits with z = 4.5. Under a normal approximation, the two-sided tail is about 0.0000068 per row and the union bound across 360 rows is about 0.00245. Small expected counts, deterministic inputs and dependent hashes limit calibration. Treat these as regression diagnostics. Zero observed positives retains a positive upper limit. Neither study validates a 1e-9 rate.

For a fixed filter the diagnostic budget B is the requested target. For k scalable subfilters use target × (1 − 2⁻ᵏ), assuming successive half budgets. Warn when the lower bound exceeds B. Fail when it exceeds min(0.25, (2 + 2 × min(submitted / initial, 1)) × B + 0.12 × k / initial). This intentionally broad engineering tolerance grows with occupancy and allows extra variation from small rounded allocations. It is a prespecified heuristic for these three study probabilities. Any retained miss, positive on empty or entirely positive row fails regardless of interval. The CSV records the verdict before a hard failure stops the process. Independent quadratic roots in reference_regression.py check the interval fixtures.
