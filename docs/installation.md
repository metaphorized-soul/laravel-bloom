# Installation

Use Composer 2 and PHP 8.2 or later in the PHP 8 series. The tested range is 8.2–8.5. Use 64-bit PHP and xxh64 for all portable filters. Standalone PHP needs no Laravel provider, framework helpers or Node build. Install PDO and its matching extension only for SQL, or a supported Redis client for Redis.

After publication use `composer require sunnynath/laravel-bloom`. Before publication use a local copy of the source in a sibling directory called `laravel-bloom`. From a fresh consumer project with composer.json run

```sh
composer config repositories.bloom path ../laravel-bloom
composer require "sunnynath/laravel-bloom:@dev"
composer check-platform-reqs
```

For an isolated ZIP install use the source repository's `tools/release/consumer.py` with the Composer archive. It assigns a local development version only to the consumer repository. Do not carry that override into production.

Continue to [quick start](quick-start.md) or [Laravel](laravel.md).
