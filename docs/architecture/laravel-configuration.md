# Configuration

Defaults work unpublished. Run `php artisan vendor:publish --tag=bloom-config` to copy config/bloom.php. Existing files are preserved without --force. After changes rebuild the application cache with `php artisan config:cache` or remove it with `php artisan config:clear`. Keep closures, objects, live resources and secrets out of package settings. Only the shipped configuration file reads BLOOM_DRIVER.

Example application config/bloom.php:

```php
<?php
declare(strict_types=1);

return [
    'default' => 'primary',
    'drivers' => [
        'primary' => ['driver' => 'memory'],
        'secondary' => ['driver' => 'memory', 'max_filters' => 10],
    ],
    'defaults' => ['capacity' => 50000],
    'filters' => [
        'users' => ['driver' => 'primary', 'capacity' => 250000, 'error_rate' => 0.0001],
    ],
];
```

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$primary = Bloom::getOrCreate('users');
$secondary = Bloom::driver('secondary')->getOrCreate('users', ['capacity' => 1000]);
```

The secondary store gets its own filter with capacity 1000 and the declared 0.0001 probability. Explicit store selection wins over the declaration, then the package default. For capacity and error_rate independently, precedence is operation, declaration, global defaults, core defaults. Operation options cannot select a driver. Global defaults are 100000 and 0.001. Driver names select configured stores. Each entry's driver names an implementation.

## Merge and validation

- The provider merges missing top-level keys before caching. A missing or empty defaults map inherits both fields. A supplied drivers map replaces the full list. Empty drivers disables all entries and causes default resolution to fail. No removed entry is recreated. Empty filters declares nothing.
- A nonempty partial drivers.memory entry inherits the shipped memory fields when its implementation is omitted or memory. Empty entries and other configured names require an explicit driver. Each memory store independently defaults to 8388608 max_filter_bytes, 33554432 max_store_bytes and 1024 max_filters. See [budgets](resource-budgets.md).
- A non-array root fails during registration. The scoped manager snapshots config on first resolution and checks sections, defaults, store names, declarations and selected references. Store implementation availability and memory options are checked on first store access. Unused custom factories never run during boot. Cached boot uses the already merged values.
- Names are case-sensitive ASCII letters or digits followed by up to 63 letters, digits, underscores or hyphens. Numeric keys are matched directly, preserving the distinction between "0", "1" and "01". No dot paths or trimming. PHP may already have discarded duplicate array keys.
- Budgets and capacity require positive integers. Probability must be a finite float strictly between zero and one. The portable sizing floor of 1e-9 is enforced when constructing the filter. Numeric strings, nulls, unknown built-in keys and unknown stores fail explicitly. Driver options beyond driver belong to the selected implementation. No connection or implementation fallback exists.

## Filesystem

The optional file entry uses storage_path('app/private/bloom') with namespace default and no tenant. BLOOM_DRIVER=file selects it when present. A nonempty partial drivers.file inherits matching shipped defaults. An explicit drivers map still replaces the whole map. Other file-backed names must specify driver, absolute path and namespace. Matching physical scopes share state. See [limits and configuration](filesystem-driver.md). The file, database, redis and memory implementation names are reserved. See [Redis connection settings](redis.md) for client requirements.

See [database settings and provisioning](database.md) before selecting BLOOM_DRIVER=database.
