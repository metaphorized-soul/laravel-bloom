# Laravel Bloom

Sunny Nathâ€™s `sunnynath/laravel-bloom` is an unpublished general-purpose PHP Bloom filter package with [optional Laravel integration](docs/architecture/laravel-integration.md). Use a [standalone filter](docs/architecture/standard-bloom-filter.md) or choose interchangeable [memory](docs/architecture/memory-driver.md), [filesystem](docs/architecture/filesystem-driver.md), [transactional database](docs/architecture/database.md) and [standard Redis bitmap](docs/architecture/redis.md) drivers. Memory remains the default. The optional [native RedisBloom driver](docs/architecture/redisbloom.md) uses server-managed filters through `redisbloom`. Standalone Redis 8.2.3 with Bloom 8.2.8 passed direct and scripted integration tests. Verify the exact module, permissions and memory limits before deployment. A fixed filter can accept a batch prefix before throwing NativeCapacityExceeded. See [recovery guidance](docs/architecture/redisbloom.md#native-replies-and-reconciliation).

See the [production checks](docs/deployment/production-checks.md) for shared hosts, Windows file sharing and counting retry limits.

Keep persistent filters synchronised with the authoritative data source. Bloom transactions commit separately from application records. See [deployment and reconciliation](docs/deployment/environments.md).

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

Bloom::getOrCreate('users')->add('john@example.com');
$possible = Bloom::filter('users')->mightContain('john@example.com');
```

Memory membership lasts within one application scope. [Named declarations](docs/architecture/laravel-configuration.md) supply settings only.

## Counting filters

Choose a counting filter when an authoritative source tracks outstanding occurrences and you need individual removal. Keep standard filters for compact add-only membership. Use scalable filters for uncertain growth without removals.

**Never authorize removal with a positive Bloom lookup.** Removing a false positive can erase a real member. Confirm the exact typed occurrence, its current generation and all prior outcomes independently.

```php
use SunnyNath\Bloom\Core\Algorithms\CountingBloomFilter;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;

$options = new CountingFilterOptions(['capacity' => 10000, 'counter_bits' => 8]);
$filter = CountingBloomFilter::create(new FilterName('users'), $options);
$filter->add('alice');
$filter->add('alice');
// This scope owns both successful insertions and has consumed neither.
$filter->removeKnownPresent('alice');
assert($filter->mightContain('alice'));
assert($filter->countingStatistics()->occurrences === 1);
```

In Laravel use `Bloom::driver('memory')->createCounting('users', ['capacity' => 10000])` or `Bloom::createCounting('users')` with a memory route. Memory ends with the store scope. File, database and ordinary Redis support [persistent counting](docs/architecture/counting-persistence.md). Native RedisBloom refuses it. Durable callers must save the complete operation token before dispatch. Rebuild from every outstanding occurrence, including duplicates.

Widths of 4, 8 and 16 bits allow 15, 255 and 65535 contributions per position. At a fixed shape, the packed cost is approximately the width times standard bitmap storage. Overflow and numerical underflow throw before changing the item. See [counting, limits and probability](docs/architecture/counting.md).

## Portable scalable filters

Choose this opt-in engine when the eventual item count is uncertain. It keeps earlier layers and adds a larger, tighter bitmap when needed. Standard creation and native RedisBloom scaling stay separate. Memory, local files, SQL and ordinary Redis support portable scaling. Persistent stores reserve space at creation. See [deployment, sizing and recovery](docs/architecture/scalable-persistence.md).

```php
use SunnyNath\Bloom\Core\Algorithms\ScalableBloomFilter;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;

require 'vendor/autoload.php';
$options = new ScalableFilterOptions(['capacity' => 1000, 'error_rate' => 0.001]);
$filter = ScalableBloomFilter::create(new FilterName('events'), $options);
$filter->addMany(range(1, 2000));
$possible = $filter->mightContain(1);
$stats = $filter->statistics();
```

With Laravel use `Bloom::driver('file')->createScalable('events', ['capacity' => 1000, 'max_layers' => 4])` once. Later requests use `Bloom::driver('file')->open('events')`. See [growth, resource limits and probability estimates](docs/architecture/scalable.md).

See [reservation planning and diagnostics](docs/architecture/scalable-persistence.md#planning-and-diagnostics) before sizing. Logical bytes remaining can be positive after the last reserved layer has been activated.

## Artisan

Laravel discovery registers [eight console commands](docs/architecture/artisan.md). Choose a persistent store for separate processes.

```sh
php artisan bloom:doctor --driver=file
php artisan bloom:create users --driver=file
php artisan bloom:add users 42 --type=int --driver=file
php artisan bloom:check users 42 --type=int --driver=file --json
```

Check exits 3 for definite absence. Handle operational failures separately. See [native accuracy observations](docs/architecture/redisbloom.md#observed-small-filter-accuracy) before deploying small native filters.

## Standard Redis

Use a dedicated primary with scripting enabled. Install PhpRedis or Predis only if you select Redis. After [configuring a dedicated Laravel connection](docs/architecture/redis.md), use the existing facade.

```php
$users = Bloom::driver('redis')->getOrCreate('users');
$users->addMany([1, 2, 3]);
$possible = $users->mightContain(2);
```

A missing scope may indicate data loss. Provision explicitly and reopen populated filters with filter() for normal reads. See [deployment](docs/deployment/environments.md) before using negatives to skip source lookups.

## Run locally

Use Composer 2 and 64-bit PHP 8.2â€“8.5 with built-in xxh64. From the source directory run `composer install` and `composer check`. Save this example in the project root or run it from there.

```php
<?php
declare(strict_types=1);

use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

require 'vendor/autoload.php';

$filter = StandardBloomFilter::create(
    new FilterName('users'),
    new FilterOptions(['capacity' => 100000, 'error_rate' => 0.001]),
);
$filter->add('demo@example.org');
var_dump($filter->mightContain('demo@example.org')); // true
$filter->addMany([1, '1', 'another@example.org']);
echo $filter->statistics()->occupiedBitCount, PHP_EOL;
```

Each direct StandardBloomFilter instance starts empty, even with the same name.

## Share a filter inside one store

```php
<?php
declare(strict_types=1);

use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;

require 'vendor/autoload.php';

$store = new MemoryStore();
$name = new FilterName('users');
$options = new FilterOptions(['capacity' => 100000, 'error_rate' => 0.001]);
$first = $store->create($name, $options);
$first->add('john@example.com');
$second = $store->open($name);
var_dump($second->mightContain('john@example.com')); // true
```

Keep the store alive for as long as you need its handles. Open an existing name to share its current generation. Clear or rebuild replaces the generation and requires reopening. Delete retires it. See [lifecycle](docs/architecture/filter-lifecycle.md) and [resource budgets](docs/architecture/resource-budgets.md).

## Correctness

Use the filter to screen expensive lookups or flag possible duplicates for verification. A positive can be false. A negative applies only to an intact, correctly populated filter. Keep authoritative checks for business decisions. See [correctness](docs/architecture/correctness.md).

The standalone engine accepts integers and binary strings. Portable targets start at 1e-9 and must be below 1, subject to [sizing limits](docs/architecture/sizing.md) and an 8 MiB default payload budget. Capacity is a sizing input. Extra writes continue and can increase the [conditional error rate](docs/architecture/occupancy.md).

See [architecture](docs/architecture/overview.md), [API](docs/architecture/public-api.md), [testing](docs/development/testing.md), [contributing](CONTRIBUTING.md), [roadmap](docs/development/roadmap.md) and [MIT licence](LICENSE).

### Native accuracy

RedisBloom uses the requested error rate for sizing. Small native filters can substantially exceed that rate. Compare [observed native rates](docs/architecture/redisbloom.md#observed-native-rates) before choosing a backend. For a strict false-positive budget benchmark the portable alternatives too. Confirm positives against authoritative data.
