# Laravel Bloom

Laravel Bloom is a Bloom filter library for PHP and Laravel. It helps you skip expensive lookups when a key is definitely absent. You can use it in a command-line script, a web request or a queue worker.

[![Latest stable version](https://img.shields.io/packagist/v/sunnynath/laravel-bloom?style=flat-square)](https://packagist.org/packages/sunnynath/laravel-bloom)
[![Core CI](https://github.com/metaphorized-soul/laravel-bloom/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/metaphorized-soul/laravel-bloom/actions/workflows/ci.yml)
[![PHP tested 8.2 through 8.5](https://img.shields.io/badge/PHP-8.2%E2%80%938.5-777BB4?style=flat-square&logo=php&logoColor=white)](docs/installation.md)
[![Laravel tested 10 through 13](https://img.shields.io/badge/Laravel-tested%2010%E2%80%9313-FF2D20?style=flat-square&logo=laravel&logoColor=white)](docs/laravel.md)
[![Core runtime dependencies PHP only](https://img.shields.io/badge/Core-PHP%20only-087F75?style=flat-square)](composer.json)
[![MIT license](https://img.shields.io/badge/License-MIT-334155?style=flat-square)](LICENSE)

[Installation](#installation) · [Quick start](#quick-start) · [Laravel](#laravel) · [Filters](#choose-a-filter) · [Storage](#choose-storage) · [Documentation](docs/README.md)

## What does a Bloom filter do?

Imagine importing a supplier’s catalogue. Most incoming product codes are new. Instead of querying your database for every code, build a compact filter from the codes you already have.

| Result from `mightContain($code)` | What it means | What to do |
| --- | --- | --- |
| `false` | The code is absent from this filter. | Skip the lookup if the filter covers the current catalogue. |
| `true` | The code may already exist. | Check the database before treating it as a duplicate. |

A filter pays off when misses are frequent and checking the filter costs less than the lookup it saves. Keep your database’s unique constraints in place. If the filter is stale, unavailable or still rebuilding, query the database directly.

## Installation

```bash
composer require sunnynath/laravel-bloom
```

Start with 64-bit PHP 8.2 or later in the 8.x series and `xxh64` support for portable filters. The memory and file drivers work without Laravel, Redis or a database. See the [installation guide](docs/installation.md) for optional extensions.

## Quick start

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

The script prints `Check the article database.` Try changing the lookup to `post-99`. A positive result for an article you never added is a [false positive](docs/false-positives.md).

## Laravel

Use the facade in a Laravel application. This example adds and checks an article in the same application scope.

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$articles = Bloom::getOrCreate('articles');
$articles->add('post-12');
$possible = $articles->mightContain('post-12');
```

The default memory store lasts for one application scope. Choose persistent storage before sharing a filter across requests or workers. When you need custom settings, publish the configuration and list the available commands.

```bash
php artisan vendor:publish --tag=bloom-config
php artisan list bloom
```

[Laravel setup](docs/laravel.md) · [Configuration](docs/configuration.md) · [Artisan commands](docs/artisan.md)

The Laravel badge shows tested versions. Laravel 10 and 11 are legacy compatibility targets. Choose a security-maintained version for new projects.

## Choose a filter

| Filter | Best fit | Planning considerations |
| --- | --- | --- |
| [Standard](docs/standard-bloom.md) | You know roughly how many distinct keys to expect. | The bitmap stays fixed. Exceeding capacity increases false positives. |
| [Scalable](docs/scalable-bloom.md) | Your dataset grows unpredictably. | Additional layers use memory and add lookup work. |
| [Counting](docs/counting-bloom.md) | You track insertions independently and need removal. | Each position uses a 4-, 8- or 16-bit counter. |
| [Native RedisBloom](docs/reference/redisbloom.md) | Redis manages a fixed or expanding filter. | Native filters use a separate format and cannot remove individual keys. Small filters can exceed the target error rate. |

For **one million distinct keys** at a **0.1% target false-positive rate**, a portable standard bitmap uses about **1.71 MiB** before runtime and storage overhead. [Plan capacity and memory](docs/capacity-planning.md).

**Counting safety** — Call `removeKnownPresent()` only when an independent record confirms an outstanding insertion of that exact typed value in the current generation. Removing a false positive can make another key disappear from the filter.

## Choose storage

| Deployment | Suggested starting point |
| --- | --- |
| A single import or short-lived script | Memory |
| [Shared hosting](docs/shared-hosting.md) or a single VPS | Private local files with reliable locking and atomic replacement, or SQLite |
| Multiple application servers or queue workers | MySQL, MariaDB or PostgreSQL with transactional tables and a dedicated connection |
| A dedicated Redis primary without eviction or expiry | Portable Redis bitmaps for images up to 2 MiB, or native RedisBloom where available |

Check the [driver matrix](docs/driver-selection.md) for supported combinations. Switching drivers requires rebuilding or migrating the data. For new Redis deployments, use a maintained, tested PhpRedis build on a dedicated nonpersistent connection. Predis 2.x has known advisories and is covered for historical compatibility only. Predis 3.x is unsupported.

## Running in production

- Keep the filter synchronized with your source of truth. Fall back to that source whenever coverage is uncertain.
- Reopen handles after clearing, replacing or rebuilding a filter.
- Before a persistent counting write, save the token from `operationId()`, generation, typed value and operation. Retry `addOnce()` or `removeKnownPresentOnce()` with the same token and value. Only the last 32 committed mutations retain receipts. If the receipt has expired, reconcile with the source of truth before submitting another write.

[Deployment guide](docs/production.md) · [Recovery](docs/recovery.md) · [Troubleshooting](docs/troubleshooting.md)

## Contributing

From a source checkout, run `composer install`, then `composer test` for the tests or `composer check` for the standard quality checks. Read the [contributing guide](CONTRIBUTING.md) before opening a pull request. Report vulnerabilities through the [private security channel](SECURITY.md).

[Documentation](docs/README.md) · [Changelog](CHANGELOG.md) · [Releases](https://github.com/metaphorized-soul/laravel-bloom/releases)

## License

Laravel Bloom is maintained by Sunny Nath and distributed under the [MIT license](LICENSE).
