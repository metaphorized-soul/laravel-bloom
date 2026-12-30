# Disposable Linux integration

Run from the package root in a trusted checkout. Windows needs Docker Desktop in Linux container mode with the WSL 2 engine and **Settings → Resources → WSL Integration → Ubuntu-24.04** enabled. Apply and restart Docker Desktop if prompted. Verify with `wsl.exe -d Ubuntu-24.04 --exec docker version` and `wsl.exe -d Ubuntu-24.04 --exec docker compose version`. Set `$env:BLOOM_WSL_DISTRO = 'Ubuntu-24.04'` to select an installed distribution by name. The launcher accepts 1–64 ASCII alphanumerics, dots, underscores and hyphens beginning with an alphanumeric. Omit the variable for Ubuntu-24.04. No second daemon is needed.

Linux needs Bash, Git, GNU tar, Python 3, OpenSSL and Docker with Compose v2 or newer supporting --wait. Use a local daemon. Allow network access to Docker Hub, Debian, PECL, Composer and GitHub. The tested Docker VM had 16 logical CPUs and about 7.4 GiB. Each service is limited to two CPUs and 1 GiB. The harness is optional development tooling.

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File tools/integration/run.ps1 --full
```

```bash
cd /mnt/c/wamp64/www/bloom
bash tools/integration/run.sh --full
```

Choose one option. The default is --full. Failed tests stop the run. Run logs go to .build/integration/RUN_ID/run.log. Inspect the final exit code and all three ownership counts. Logs replace the two generated secrets. Keep raw logs private and review them before sharing.

| Option | Coverage |
|---|---|
| --smoke | PHP 8.4 standalone and PHPUnit |
| --core | Composer validation, platform, tests, PHPStan, formatting, aggregate check, mathematical and binary Python references on PHP 8.4, 8.2, 8.3 and 8.5 |
| --filesystem | Native Linux layer, reference snapshots, paths, 16 MiB memory check and process faults on PHP 8.4 |
| --database | SQLite encodings, 12 MiB bounds, engine and process tests on SQLite, PostgreSQL, MySQL and MariaDB |
| --redis | Redis 7.2.7 capability refusal, bitmap contracts, integrity, accuracy, limits and workers on 7.2.7 and 8.2.3, plus separate bitmap eviction |
| --redisbloom | Dedicated native eviction, required preflight, engine, responses, boundaries, ownership, damage, scaling, leases, fences, both contracts and native workers |
| --eviction | Two fresh 32 MiB volatile-ttl instances in succession. Verify expected Redis run ID, policy, limit, empty state and counters |
| --laravel | Standalone consumer, Laravel matrix, SQL integration, provision and Laravel PHPStan. Both Redis clients and drivers on Laravel 11–13 with PHP 8.4 and Laravel 10 with PHP 8.2 |
| --laravel10 | Just the PHP 8.2 Laravel 10 Redis client and driver combinations |
| --accuracy | Native preflight, ordinary study, then three-seed direct versus package comparison |
| --full-accuracy | Native preflight and extended two-seed study with 180 million probes. Reserve a dedicated long-running session |
| --benchmark | Memory, file, SQLite, server SQL, bitmap and native costs using the same capacities and logical operations |
| --full | Core, filesystem, database, Laravel, Redis, native, benchmarks and ordinary plus focused accuracy, sharing services where appropriate |
| --test-failure | Deliberate exit 41 after staging. Exercises cleanup without installing dependencies |
| --cleanup ID | Check ownership and remove just the abandoned run identified by 20 lowercase hexadecimal characters |

Laravel combinations follow the existing CI exclusions. PHP 8.2 runs 10–12, 8.3 runs 10–13, 8.4 runs 11–13 and 8.5 runs 12–13. No package constraints are changed. Predis 2.3 and legacy Laravel 10/11 use frozen test dependency metadata because fresh resolution is blocked by Composer security advisories. Composer audit reports these separately. Use exclusively for compatibility checks with private synthetic input. Never deploy these fixtures. No global Composer policies are changed.

## Isolation

The script reads tracked and visible untracked source from the working tree. Only selected source roots and file types enter /work through tar. No checkout bind mount, Windows vendor, project .env, prior .build data, Docker socket or privileged container is used. Review untracked source before running. Keep credentials out of source files. Docker builds use a separate context that ignores all files except the build definition. Images are digest-pinned. Debian packages and current Composer resolutions may change. Refresh pins deliberately and check all four PHP builds.

SQL services use an internal network, tmpfs and generated application credentials. PostgreSQL application access uses a login role owning its test database. Redis shares the PHP network namespace and binds only its loopback, retaining all existing test host safeguards. No ports are published. The PHP container also has a network for dependency downloads. The only named volume is a per-run Composer cache shared between PHP versions. All run resources have the Compose project and org.sunnynath.bloom.run labels. The reusable PHP image has a separate integration label. Base images and the four test images remain cached.

## Cleanup and recovery

Success, normal failure, INT and TERM use project-scoped teardown. A machine crash, force kill or daemon interruption can prevent it. Do not change orchestration files mid-run. Confirm a run is no longer active before cleanup. Discover candidate IDs using the run logs and labels, never just the name prefix.

```bash
docker container ls -a --filter label=org.sunnynath.bloom.run --format '{{.Label "org.sunnynath.bloom.run"}} {{.Status}}'
docker network ls --filter label=org.sunnynath.bloom.run
docker volume ls --filter label=org.sunnynath.bloom.run
bash tools/integration/run.sh --cleanup "$RUN_ID"
```

Cleanup rejects malformed IDs and conflicting owner labels and verifies removal. It never prunes the daemon. If a label conflicts, inspect ownership manually and leave unverified resources untouched. Do not export a resolved Compose configuration or environment dump.

## Interpretation

The focused study uses the ordinary typed dataset, seeds 1–3, initial capacities 50 through 1000 and targets 0.001 and 0.0001. It compares every probe with independent direct commands, checks native counters and retained membership, and runs the existing Wilson evaluator. The three previous warning cases receive one million probes per seed. Other rows have 100000. Reused probes across loads are correlated. Equal direct replies localize the behavior but do not identify a specific hashing or rounding mechanism.

Benchmarks include 102 warm, open and cold observations and three trials for other operations. Dashes indicate insufficient samples for tail estimates. Use the process suites for concurrent timing. Local Linux container timings include virtualization, storage, client and scheduling overhead. They cannot predict production performance.

The Laravel and full suites exercise real Artisan processes in disposable consumers. File and database runs cover every supported pair. Redis client rounds use the framework stages for Laravel 10–13. The full suite also tests audit classification. Run `python3 tools/integration/test_audit.py` independently for the parser.

The fixture audit checks locked dependencies. Only exact package/advisory pairs in legacy.json for the corresponding lock SHA-256 may pass with a warning. Review any new advisory and dependency changes before revising that list. Unexpected findings, malformed output, execution errors and network diagnostics fail closed. Never deploy these legacy fixtures. The extended study starts from the beginning with `bash tools/integration/run.sh --full-accuracy`. Keep its run.log until evidence is collected.
