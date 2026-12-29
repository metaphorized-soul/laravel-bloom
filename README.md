# Laravel Bloom

Sunny Nath’s unpublished Composer library `sunnynath/laravel-bloom` targets fast probabilistic membership checks in standalone PHP and Laravel. BLOOM-001 provides contracts, validated immutable options, names, metadata, capability flags and result semantics. BLOOM-002 adds [sizing](docs/architecture/sizing.md), [typed encoding](docs/architecture/value-encoding.md) and [index generation](docs/architecture/hashing.md) on 64-bit PHP with xxh64. R1 pairs `xxh64-floyd-v1` with `subset-bound-v1` for portable targets from 1e-9 inclusive to 1 exclusive, subject to the bit limit. There is no working filter or Laravel provider yet.

Use cases include screening expensive lookups and identifying possible duplicates for verification. Positives can be false positives. A negative applies only to a healthy, populated filter and says nothing about missing updates to your database. Unknown membership throws on boolean conversion. Read the [correctness rules](docs/architecture/correctness.md) before designing a workflow.

## Local development

From this source directory with Composer 2 and PHP 8.2–8.5, run:

```sh
composer install
composer check
```

Standalone code available today:

```php
<?php
declare(strict_types=1);

require 'vendor/autoload.php';

use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

use SunnyNath\Bloom\Core\Algorithms\FilterSizer;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;

$name = new FilterName('users');
$options = new FilterOptions(['capacity' => 100000, 'error_rate' => 0.001]);
$shape = FilterSizer::calculate($options);
$bytes = (new TypedValueEncoder())->encode('demo@example.org');
$positions = (new IndexedHashGenerator())->indexes($bytes, $shape);
```

The [core](docs/architecture/overview.md) separates membership from backend lifecycle. Planned drivers include memory, files, SQL, Redis bitmaps and native RedisBloom. Laravel will add discovery, named filters, configuration and a facade over the same [API](docs/architecture/public-api.md).

See [testing](docs/development/testing.md), [contributing](CONTRIBUTING.md), [roadmap](docs/development/roadmap.md) and the [MIT licence](LICENSE).
