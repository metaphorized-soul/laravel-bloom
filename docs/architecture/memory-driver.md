# Named memory filters

Use StandardBloomFilter::create for a single isolated object. Use MemoryStore when callers need to reopen a named filter or manage its lifecycle. A store owns one in-process isolation scope. Only that store can resolve its registry. FilterName spelling and case are preserved by prefixing internal array keys with a colon so PHP cannot coerce numeric strings. names() returns a zero-based insertion-order snapshot of immutable FilterName objects. Replacement preserves order. Deletion followed by creation appends a new entry.

Run from the project root after composer install.

```php
<?php
declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;
use SunnyNath\Bloom\Drivers\Memory\MemoryStoreOptions;

require 'vendor/autoload.php';

$limits = new MemoryStoreOptions(
    maxFilterBytes: 2_097_152,
    maxStoreBytes: 8_388_608,
    maxFilters: 32,
);
$a = new MemoryStore($limits);
$b = new MemoryStore($limits);
$name = new FilterName('users');
$options = new FilterOptions(['capacity' => 1000]);
$writer = $a->create($name, $options);
$writer->add(42);
$reader = $a->open($name);
var_dump($reader->mightContain(42)); // true
var_dump($a->getOrCreate($name, $options)->mightContain(42)); // true
var_dump($b->getOrCreate($name, $options)->mightContain(42)); // false
var_dump($a->exists($name)); // true
foreach ($a->names() as $registered) {
    echo $registered->value, PHP_EOL;
}

$a->clear($name);
try {
    $reader->check(42);
} catch (StaleFilterHandle $error) {
    $reader = $a->open($name);
}
var_dump($reader->mightContain(42)); // false
$source = static function (): Generator {
    yield 7;
    yield 8;
};
$a->rebuild($name, $source());
var_dump($a->open($name)->mightContain(8)); // true
$a->delete($name);
var_dump($a->exists($name)); // false
```

info() advertises Clear, Delete and Rebuild on the store. Only [counting handles](counting.md) support Remove through removeKnownPresent. statistics() returns immutable portable dimensions, occupancy, conditional probability and compatibility identifiers. Memory handles expose no binary snapshot or mutable engine. Direct filters keep their original capabilities.

## Lifetime

Keep a strong reference to the store. Handles hold weak references to both owner and generation. Cloning is disabled and PHP serialization and restoration throw UnsupportedCapability. Dropping the owner makes subsequent handle access stale. Previously returned metadata and statistics remain historical snapshots.

In PHP-FPM assume request scope. CLI state lasts only while the process and owner live. Separate OS processes, queue workers, restarts and deployments do not share or recover these bytes. In Octane or queue workers, construct a store per tenant and request or job. Reuse one deliberately only within the same trusted scope, bound its lifetime and release references on job completion. Avoid global caches of tenant stores. Durable coordination requires a future shared backend.
