# Laravel Bloom

**Know when a lookup can be skipped.** Use the same PHP library in a command-line import, a Laravel request or a queue worker.

[![Latest stable version](https://img.shields.io/packagist/v/sunnynath/laravel-bloom?style=flat-square)](https://packagist.org/packages/sunnynath/laravel-bloom)
[![Core CI](https://github.com/metaphorized-soul/laravel-bloom/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/metaphorized-soul/laravel-bloom/actions/workflows/ci.yml)
[![PHP tested 8.2 through 8.5](https://img.shields.io/badge/PHP-8.2%E2%80%938.5-5966A8?style=flat-square&logo=php&logoColor=white)](docs/installation.md)
[![Laravel compatibility tested 10 through 13](https://img.shields.io/badge/Laravel-tested%2010%E2%80%9313-D63B30?style=flat-square&logo=laravel&logoColor=white)](docs/laravel.md)
[![Core runtime dependencies PHP only](https://img.shields.io/badge/Core-PHP%20only-087F73?style=flat-square)](composer.json)
[![License MIT](https://img.shields.io/badge/License-MIT-334155?style=flat-square)](LICENSE)

[Quick start](#quick-start) · [Laravel](#laravel) · [Choose a filter](#choose-a-filter) · [Storage](#storage) · [Documentation](docs/README.md)

Suppose a product catalogue has **one million SKUs**. At a target false-positive rate of **0.1%**, the portable standard filter uses **1,797,206 bytes** for its bitmap, about **1.71 MiB**. It stores no product records. When a lookup says “possibly present”, ask the catalogue for the record.

[Plan capacity and storage](docs/capacity-planning.md) · [Understand false positives](docs/false-positives.md)

## Installation

Install the [stable release](https://packagist.org/packages/sunnynath/laravel-bloom) with Composer.

```sh
composer require "sunnynath/laravel-bloom:^1.0"
```

To work from source, follow the [local installation guide](docs/installation.md#local-checkout). Portable filters use 64-bit PHP with xxh64. PHP 8.2–8.5 have been tested. Memory and file storage work without Laravel, PDO or Redis.

## Quick start

Save this as `example.php` next to your project's `vendor` directory and run `php example.php`.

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

**Trust a negative result only when the filter is complete, current and intact.** During an incomplete rebuild, after a storage failure or whenever freshness is uncertain, query the authoritative store directly. Keep unique constraints and authorization checks there.

## Laravel

The default memory store lives for one application scope. Run this example inside a booted application.

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$articles = Bloom::getOrCreate('articles');
$articles->add('post-12');
$possible = $articles->mightContain('post-12');
```

For lookups across requests, provision a persistent filter once and open it on later requests. Changing the driver does not migrate the data. Switching stores, clearing or rebuilding requires a fresh handle.

```sh
php artisan list bloom
php artisan vendor:publish --tag=bloom-config
```

Publishing settings is optional. Use a security-maintained Laravel version for new deployments. Laravel 10 and 11 are historical compatibility targets.

[Laravel setup](docs/laravel.md) · [Configuration](docs/configuration.md) · [Artisan commands](docs/artisan.md)

## Choose a filter

| If you need to… | Start with | What to watch |
|---|---|---|
| Check a known number of distinct keys | [Standard](docs/standard-bloom.md) | Exceeding capacity increases false positives. |
| Grow beyond the first allocation | [Scalable](docs/scalable-bloom.md) | Each new layer adds lookup work. |
| Track repeated insertions and remove one occurrence | [Counting](docs/counting-bloom.md) | Choose 4-, 8- or 16-bit counters. Verify the occurrence independently before removal. |
| Let Redis manage fixed or expanding filters | [Native RedisBloom](docs/reference/redisbloom.md) | Native storage has its own format. Small filters can exceed the requested rate. Counting removal is unavailable. |

## Storage

| Environment | Driver | Deployment notes |
|---|---|---|
| One request, command or job | Memory | Keep the same store instance for the lifetime of the data. |
| Shared hosting or one local machine | Filesystem or SQLite | Use private writable storage. Files require reliable locking and atomic replacement. |
| Applications sharing a transactional database | MySQL, MariaDB or PostgreSQL | Use a dedicated connection and transactional tables. |
| Dedicated Redis primary | Ordinary Redis | Portable images have a 2 MiB ceiling. Prevent expiry and eviction. |
| Redis with native Bloom commands | RedisBloom | Check server capabilities before provisioning. |

For new Redis deployments, use a maintained, compatible **PhpRedis** build on a dedicated nonpersistent connection. Predis 2.x is a historical compatibility option with known advisories. Predis 3.x is unsupported.

[Compare drivers](docs/driver-selection.md) · [Shared hosting](docs/shared-hosting.md) · [Production deployment](docs/production.md)

## Counting safely

A positive lookup cannot authorize removal. Two different values can share counter positions. Call `removeKnownPresent()` only after an independent record establishes an outstanding insertion of that exact typed value in the current generation.

For recoverable writes, persist the complete token from `operationId()` before dispatch. Retry with the same token, value and operation using `addOnce()` or `removeKnownPresentOnce()`. Persistent counting filters retain the last **32 committed mutations**. If the outcome is uncertain and the receipt has expired, reconcile against the authoritative record before submitting another mutation.

[Counting examples](docs/counting-bloom.md) · [Recovery](docs/recovery.md) · [Troubleshooting](docs/troubleshooting.md)

## Contributing

From a source checkout, run `composer install`, `composer test` and `composer check`. The core PHPUnit suite runs on PHP. Optional Python tools provide independent mathematical checks and coordinate multi-process tests. Package consumers do not need Python.

[Contributing](CONTRIBUTING.md) · [Security reporting](SECURITY.md) · [Changelog](CHANGELOG.md) · [MIT license](LICENSE)
