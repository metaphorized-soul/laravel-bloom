# Installation

Use Composer 2 and PHP 8.2 or later in the PHP 8 series. The tested range is 8.2–8.5. Use 64-bit PHP and xxh64 for all portable filters. Standalone PHP needs no Laravel provider, framework helpers or Node build. Install PDO and its matching extension only for SQL, or a supported Redis client for Redis.

For new Redis deployments, choose a maintained PhpRedis build tested with your PHP version. The integration suite exercised PhpRedis 6.3.0. Use a [dedicated connection](reference/redis.md). Predis 2.x is a historical compatibility option with known security advisories. Predis 3.x is unsupported.

Use a Laravel version that still receives [upstream security fixes](https://laravel.com/docs/13.x/releases). The Laravel 10 and 11 fixtures verify compatibility only.

## Composer

Install the [stable package](https://packagist.org/packages/sunnynath/laravel-bloom) with Composer. For development, use the [local checkout](#local-checkout).

```sh
composer require "sunnynath/laravel-bloom:^1.0"
```

## Local checkout

Place the source in a sibling directory called `laravel-bloom`. From a fresh consumer project with a `composer.json` file, run

```sh
composer config repositories.bloom path ../laravel-bloom
composer require "sunnynath/laravel-bloom:@dev"
composer check-platform-reqs
```

For an isolated ZIP install use the source repository's `tools/release/consumer.py` with the Composer archive. It assigns a local development version only to the consumer repository. Do not carry that override into production.

Continue to [quick start](quick-start.md) or [Laravel](laravel.md).
