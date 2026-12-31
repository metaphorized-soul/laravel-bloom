# Laravel Bloom

Laravel Bloom is a PHP library for checking whether a key might be in a set. Use it to avoid unnecessary database lookups during imports, in Laravel requests or in queue workers.

[![Latest stable version](https://img.shields.io/packagist/v/sunnynath/laravel-bloom?style=flat-square)](https://packagist.org/packages/sunnynath/laravel-bloom)
[![Core CI](https://github.com/metaphorized-soul/laravel-bloom/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/metaphorized-soul/laravel-bloom/actions/workflows/ci.yml)
[![PHP tested 8.2 through 8.5](https://img.shields.io/badge/PHP-8.2%E2%80%938.5-777BB4?style=flat-square&logo=php&logoColor=white)](docs/installation.md)
[![Laravel tested 10 through 13](https://img.shields.io/badge/Laravel-tested%2010%E2%80%9313-FF2D20?style=flat-square&logo=laravel&logoColor=white)](docs/laravel.md)
[![Core runtime dependencies PHP only](https://img.shields.io/badge/Core-PHP%20only-087F75?style=flat-square)](composer.json)
[![MIT license](https://img.shields.io/badge/License-MIT-334155?style=flat-square)](LICENSE)

[Install](#installation) · [Laravel](#laravel) · [Configuration](#configuration) · [Usage](#basic-usage) · [Artisan](#artisan-commands) · [Storage](#storage-drivers) · [Filters](#filter-types) · [PHP](#standalone-php) · [API](#public-api) · [Documentation](#documentation)

## What is a Bloom filter?

A Bloom filter is a compact index that answers membership questions. It stores no product records and cannot list the keys you inserted.

Suppose a supplier sends a million SKUs, mostly new. If you have indexed every SKU in the current catalogue, you can skip a database query for each definite miss.

| Result from `mightContain($sku)` | Meaning | Next step |
| --- | --- | --- |
| `false` | Absent from this filter | Skip the lookup only if coverage is complete and current. |
| `true` | Possibly present | Query the database to confirm. |

A positive for a key you never added is a [false positive](docs/false-positives.md). If coverage is uncertain or the filter fails, query the database. Keep your unique constraints.

## Features

- Named filters with individual capacity and error targets
- Single and batch operations for strings and integers
- Standard, scalable and counting filters on portable stores
- Optional native RedisBloom with fixed capacity or server-managed expansion
- Laravel package discovery, scoped manager, facade and eight Artisan commands

## Installation

```bash
composer require sunnynath/laravel-bloom
```

Use PHP 8.2 or later in the 8.x series. Portable filters require 64-bit PHP and `xxh64`. Memory and file storage need no database or Redis. See [requirements by driver](docs/installation.md).

Laravel is optional. The badge covers tested versions 10–13. Versions 10 and 11 are legacy compatibility targets. Use a security-maintained release for new projects.

## Laravel

### Quick start in Laravel

Laravel discovers the service provider automatically. With discovery disabled, register `SunnyNath\Bloom\Laravel\Providers\BloomServiceProvider` in your application.

Try this in a controller or job with the default configuration.

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$articles = Bloom::getOrCreate('articles');
$articles->add('post-12');
$possible = $articles->mightContain('post-12'); // true
```

The default memory store lives in one application scope. A new request, worker scope or CLI process cannot rely on those entries. Select a persistent store before sharing data. You can also inject `SunnyNath\Bloom\Laravel\BloomManager` instead of using the facade.

## Configuration

The package works without publishing configuration. To customize it, copy the [shipped settings](config/bloom.php) to your application's `config/bloom.php`.

```bash
php artisan vendor:publish --tag=bloom-config
```

The only package environment variable is `BLOOM_DRIVER`. It selects a configured store by name and defaults to `memory`. To persist filters locally, set this in `.env`.

```dotenv
BLOOM_DRIVER=file
```

The file store uses `storage/app/private/bloom`. Keep it private and writable by both the web and CLI users. Rebuild cached configuration with `php artisan config:cache` and restart long-running workers after changes.

| Key | Default | Purpose |
| --- | --- | --- |
| `default` | `env('BLOOM_DRIVER', 'memory')` | Store for names without a route |
| `drivers` | `memory`, `file`, `database`, `redis`, `redisbloom` | Named stores and their settings |
| `defaults.capacity` | `100000` | Expected distinct keys |
| `defaults.error_rate` | `0.001` | Target false-positive probability |
| `filters` | `[]` | Per-name routing and sizing |

For example, replace the `filters` entry in the published array to route only catalogue SKUs to disk.

```php
'filters' => [
    'catalogue' => ['driver' => 'file', 'capacity' => 250000, 'error_rate' => 0.001],
],
```

Declarations do not create or populate filters. An explicit store overrides the route. Sizing options passed at creation override the declaration, then global defaults apply. A custom `drivers` array replaces the whole map. See [configuration defaults](docs/configuration.md).

## Basic usage

Use a fresh name for creation. The next two examples run in the same scope.

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$store = Bloom::driver('memory');
$store->create('products', ['capacity' => 10000, 'error_rate' => 0.01]);
$products = $store->open('products');
$products->add('SKU-42');
$possible = $products->mightContain('SKU-42');
$info = $products->info();
$capacity = $info->options->capacity;
```

`create()` rejects a duplicate name. `open()` fails if the name is missing. Use `getOrCreate()` when creating an empty filter is safe and the requested options match any existing filter. For a populated index, use `open()` so a missing index is visible.

### Batch operations

```php
$skus = ['SKU-12', 'SKU-34'];
$writes = $products->addMany($skus);
$matches = $products->mightContainMany($skus); // [true, true]
$results = $products->checkMany($skus);
```

Results follow input order. Batches are not atomic. Earlier writes may remain after an error. Keep key types consistent across writers and readers. Integer `42` and string `'42'` are distinct.

## Looking up catalogue SKUs

For a batch import, build a private index once from a **sealed, immutable catalogue revision**. This Laravel example assumes a primary database with a unique key on `(revision, sku)` and exact, case-sensitive SKU comparisons. Pass the same canonical strings used by the database.

```php
use Illuminate\Support\Facades\DB;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$catalogue = DB::table('products')->useWritePdo()->where('revision', 17);
$ready = null;

try {
    $index = Bloom::driver('memory')->create('import-17');
    foreach ((clone $catalogue)->select('sku')->cursor() as $row) {
        if ($index->add($row->sku) === Insertion::Unknown) {
            throw new RuntimeException('Incomplete SKU index');
        }
    }
    $ready = $index;
} catch (Throwable $error) {
    report($error);
}

$lookup = static function (string $sku) use ($ready, $catalogue) {
    try {
        if ($ready !== null && !$ready->mightContain($sku)) {
            return null;
        }
    } catch (Throwable $error) {
        report($error);
    }

    return (clone $catalogue)->where('sku', $sku)->first();
};

$product = $lookup('SKU-42');
```

A failed build leaves the database in charge. Discard the closure when switching revisions. For a mutable catalogue, query the database directly until you can prove coverage through the read's snapshot. Build separately, replay concurrent changes and validate before switching readers. Bypass the filter during lag, rebuilds or outages.

## Artisan commands

Run `php artisan list bloom` to see the installed commands. Each invocation starts a new process, so use persistent storage for a sequence of commands.

| Command | Purpose |
| --- | --- |
| `bloom:doctor` | Check store readiness. This cannot prove catalogue freshness. |
| `bloom:create NAME` | Create a standard filter by default. |
| `bloom:add NAME VALUE` | Insert a typed value. |
| `bloom:check NAME VALUE` | Test membership. |
| `bloom:info NAME` | Show metadata. Use `--layers` for scalable statistics. |
| `bloom:list` | List names in one store. |
| `bloom:clear NAME` | Empty the filter and retain its name. |
| `bloom:delete NAME` | Delete the named filter. |

In a disposable Laravel app, reserve the unused name `skudemo`. Run each line separately and stop if creation fails. The example leaves the demo filter on disk.

```sh
php artisan bloom:doctor --driver=file --json
php artisan bloom:create skudemo --driver=file --capacity=1000 --error-rate=0.001
php artisan bloom:add skudemo SKU-42 --type=string --driver=file
php artisan bloom:check skudemo SKU-42 --type=string --driver=file --json
php artisan bloom:info skudemo --driver=file
php artisan bloom:list --driver=file
```

Expect `PossiblyPresent` in `data.result`. Add and check default to strings. Use `--type=int` on both sides for integers or supply the value via `--stdin` (up to 1 MiB, verbatim). Portable creation accepts either `--scalable` or `--counter-bits=4`, `8` or `16`.

All eight commands accept `--driver` and `--json`. JSON suppresses prompts and includes `success`, `data`, `warnings` and `error`. Exit codes are `0` for success including possible membership, `1` for failure or refusal, `2` for invalid input or configuration and `3` for definite absence.

**Data loss warning.** Clear and delete discard all entries. Confirm the store, name and generation interactively. Noninteractive calls refuse without `--force`, which bypasses confirmation. See the [Artisan reference](docs/artisan.md) before automating either command.

## Storage drivers

| Store | Standard | Scalable | Counting | Typical deployment |
| --- | --- | --- | --- | --- |
| Memory | Yes | Yes | Yes | One import or request |
| File | Yes | Yes | Yes | Shared hosting or a single VPS with reliable local locks and atomic rename |
| SQLite | Yes | Yes | Yes | One host with a persistent local database file |
| MySQL / MariaDB | Yes | Yes | Yes | Shared InnoDB primary for multiple application instances |
| PostgreSQL | Yes | Yes | Yes | Transactional primary shared across containers or servers |
| Redis bitmaps | Yes | Yes | Yes | Dedicated primary, portable images up to 2 MiB |
| Native RedisBloom | Native fixed | Native expansion | No | Redis servers with Bloom commands enabled |

For containers with ephemeral disks, use a shared service. On a dedicated server, a private local file works if all readers and writers share the same locks. See the [driver matrix](docs/driver-selection.md) and [shared hosting guide](docs/shared-hosting.md).

For SQL, set `drivers.database.connection` to a dedicated Laravel primary connection with the appropriate PDO extension. Publish with `php artisan vendor:publish --tag=bloom-migrations`, review the forward-only migration and run `php artisan migrate` during deployment. See [database storage](docs/reference/database.md).

For both Redis drivers, configure a dedicated nonpersistent connection to a standalone primary without eviction, key expiry, automatic prefixes or codecs. Use a maintained, tested PhpRedis build. Predis 2.x has known advisories and is retained for historical compatibility only. Predis 3.x is unsupported. Review [Redis requirements](docs/reference/redis.md).

## Filter types

- **[Standard](docs/standard-bloom.md)** uses a fixed bitmap. Choose `create()` for predictable volumes.
- **[Scalable](docs/scalable-bloom.md)** adds layers as the set grows. Budget for additional memory and lookups across layers.
- **[Counting](docs/counting-bloom.md)** uses 4-, 8- or 16-bit counters. Choose it when you can independently track outstanding insertions.

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$memory = Bloom::driver('memory');
$events = $memory->createScalable('events', ['capacity' => 1000]);
$events->add('event-1');

$tags = $memory->createCounting('tags', ['counter_bits' => 8]);
$tags->add('php');
$tags->removeKnownPresent('php');
```

Here the fresh, private filter has one known insertion. In shared use, authorize removal only from an independent record of an outstanding insertion of the exact typed value in the current generation. A positive check is insufficient. Removing a false positive can hide other keys.

### Native RedisBloom

Configure `drivers.redisbloom.connection` (default `bloom_primary`) and select `Bloom::driver('redisbloom')`. Use `create()` for both modes. The default `scaling` is `true` with effective expansion 2. For fixed capacity set `scaling` to `false` and leave `expansion` null.

Native filters use a separate format and support neither portable layers nor individual removal. A full fixed filter can reject later items in a batch. Small filters can exceed the target error rate. Measure with representative absent keys. See [native commands and permissions](docs/reference/redisbloom.md).

## Standalone PHP

### Quick start

Save this as `example.php` beside your project's `vendor` directory and run `php example.php`.

```php
<?php
require __DIR__.'/vendor/autoload.php';

use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;

$store = new MemoryStore;
$filter = $store->create(new FilterName('articles'));
$filter->addMany(['post-12', 'post-34']);

if ($filter->mightContain('post-12')) {
    echo "Check the article database.\n";
}
```

The script prints `Check the article database.` See [standalone examples](docs/standalone-php.md) for persistent stores.

## Public API

| Surface | Methods | Result or constraint |
| --- | --- | --- |
| Laravel manager / facade | `driver()`, `defaultStore()` | Select a configured store. |
| Manager or selected store | `create()`, `open()`, `filter()`, `getOrCreate()` | Return a filter. `filter()` aliases `open()`. |
| Portable creation | `createScalable()`, `createCounting()` | Create a layered or counting filter. |
| Discovery and lifecycle | `exists()`, `names()`, `clear()`, `delete()`, `rebuild()` | Capability-dependent. `names()` lists one store. |
| Filter | `add()`, `addMany()` | Insertion result or ordered list. A change cannot prove uniqueness. |
| Membership | `check()`, `checkMany()` | `DefinitelyAbsent`, `PossiblyPresent` or `Unknown` per key. |
| Boolean membership | `mightContain()`, `mightContainMany()` | Boolean or list. Unknown membership throws. |
| Metadata | `info()` | Name, options and capabilities. |
| Counting | `removeKnownPresent()`, `countingStatistics()` | Authorized removal and counter statistics. |
| Persistent counting | `operationId()`, `addOnce()`, `removeKnownPresentOnce()`, `persistence()` | Retry tokens and persistence metadata. |

Laravel accepts string names and option arrays. Core stores take `FilterName` and typed options. See [Laravel integration](docs/laravel.md) and [contracts](docs/reference/extensions.md).

## Capacity and false positives

For **one million distinct keys** at a **0.1% target false-positive rate**, a portable standard bitmap uses about **1.71 MiB** before runtime and storage overhead. [Plan capacity and memory](docs/capacity-planning.md). Exceeding the planned capacity of a standard filter raises the false-positive rate. Compare the cost of a filter check with the lookup it saves using your actual mix of hits and misses.

## Production considerations

- Keep the authoritative database available for positive, unknown and failed checks.
- Switching drivers, connections or namespaces does not transfer data. Migrate or rebuild and validate coverage before switching traffic.
- A generation change invalidates existing handles. Reopen after a clear, replacement or rebuild and verify coverage before trusting negatives.
- Before a persistent counting write, save the token from `operationId()`, generation, typed value and operation. Retry `addOnce()` or `removeKnownPresentOnce()` with the same token and value. Only the last 32 committed mutations retain receipts. If the receipt has expired, reconcile with the source of truth before submitting another write.

## Documentation

[All guides](docs/README.md) · [Deployment](docs/production.md) · [Recovery](docs/recovery.md) · [Troubleshooting](docs/troubleshooting.md) · [Changelog](CHANGELOG.md) · [Releases](https://github.com/metaphorized-soul/laravel-bloom/releases)

## Testing and contributing

From a source checkout, install development dependencies and run the tests.

```bash
composer install
composer test
```

Run `composer check` for validation, standalone checks, tests, static analysis and formatting checks. Read the [contributing guide](CONTRIBUTING.md) before opening a pull request.

## Security

Report suspected vulnerabilities privately using the [security policy](SECURITY.md).

## License

Laravel Bloom is maintained by Sunny Nath and distributed under the [MIT license](LICENSE).
