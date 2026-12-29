# Laravel Bloom

`sunnynath/laravel-bloom` is Sunny Nath’s unpublished PHP library for probabilistic membership checks. BLOOM-003 provides an instance-local [standard Bloom filter](docs/architecture/standard-bloom-filter.md) backed by a [packed bitset](docs/architecture/bitset.md). Named stores, persistence, Redis and Laravel integration are planned.

## Run locally

Use Composer 2 and 64-bit PHP 8.2–8.5 with built-in xxh64. From the source directory run `composer install` and `composer check`. Save this example in the project root or run it from there.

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

Each create call starts empty, even with the same name. Use the filter to screen expensive lookups or flag possible duplicates for verification. A positive can be false. A negative applies only to an intact, correctly populated filter. Keep authoritative checks for business decisions. See [correctness](docs/architecture/correctness.md).

The standalone engine accepts integers and binary strings. Portable targets start at 1e-9 and must be below 1, subject to [sizing limits](docs/architecture/sizing.md) and an 8 MiB default payload budget. Capacity is a sizing input. Extra writes continue and can increase the [conditional error rate](docs/architecture/occupancy.md).

See [architecture](docs/architecture/overview.md), [API](docs/architecture/public-api.md), [testing](docs/development/testing.md), [contributing](CONTRIBUTING.md), [roadmap](docs/development/roadmap.md) and [MIT licence](LICENSE).
