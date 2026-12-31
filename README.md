# sunnynath/laravel-bloom

Skip unnecessary lookups when a value is definitely absent. This PHP library provides standard, scalable and counting Bloom filters with optional Laravel integration. Use memory, local files, SQL or Redis for portable filters, or opt into native RedisBloom.

## Installation

The initial stable release is in preparation. After publication, install with

```sh
composer require sunnynath/laravel-bloom
```

For the candidate, follow the [local installation guide](docs/installation.md). Use 64-bit PHP 8.2–8.5 with built-in xxh64 for portable filters. Laravel 10–13 is optional. Memory and file storage need neither PDO nor Redis.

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

**A positive is a reason to check the source of truth.** Trust a negative only for an intact generation populated through the required checkpoint. Missing data, corruption, an incomplete rebuild or an incorrect removal can invalidate that assumption. On errors consult the authoritative source. See [membership safety](docs/false-positives.md).

## Laravel

In a bootstrapped application, the provider registers the manager and facade. The default memory store lasts for the application scope.

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$articles = Bloom::getOrCreate('articles');
$articles->add('post-12');
$possible = $articles->mightContain('post-12');
```

Publish settings with `php artisan vendor:publish --tag=bloom-config` when you need custom connections or limits. Choose a persistent store before working across requests. `php artisan list bloom` shows the available [commands](docs/artisan.md). See [Laravel setup](docs/laravel.md) and [configuration](docs/configuration.md).

## Choose a filter

Filter | When to use it | Trade-off
---|---|---
[Standard](docs/standard-bloom.md) | Known distinct count | Compact fixed bitmap. Excess inserts raise the false-positive rate.
[Scalable](docs/scalable-bloom.md) | Uncertain growth | Adds layers within configured limits. Each layer adds lookup work.
[Counting](docs/counting-bloom.md) | Independently tracked occurrences | 4, 8 or 16 bits per position. Only remove an authorized outstanding occurrence.
[Native RedisBloom](docs/architecture/redisbloom.md) | Server-managed fixed or expanding filters | Separate format. No counting removal. Small filters can exceed the configured rate.

## Choose storage

Start with [standalone PHP](docs/standalone-php.md) for a local process. On [shared hosting](docs/shared-hosting.md), use private local files or SQLite. For concurrent requests, background workers, containers or cloud deployments, compare MySQL, MariaDB, PostgreSQL and dedicated Redis in the [driver matrix](docs/driver-selection.md). Ordinary Redis has a 2 MiB portable image ceiling. Check [capacity and memory](docs/capacity-planning.md) before allocating.

Clear, replacement and rebuild invalidate existing handles. Reopen explicitly. Changing a driver does not migrate data. Persistent counting retries need the original operation token and authoritative generation. The 32-operation window is finite. Never authorize removal from a positive lookup. See [recovery](docs/recovery.md) and [production deployment](docs/production.md).

## Project

Browse the [documentation](docs/README.md), [compatibility policy](docs/upgrading.md) and [changelog](CHANGELOG.md). For a source checkout, run `composer install` and `composer check`. See [contributing](CONTRIBUTING.md) and [private security reporting](SECURITY.md).

Released under the [MIT license](LICENSE).
