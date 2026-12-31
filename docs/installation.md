# Installation

Use Composer 2 and PHP 8.2 or later in the PHP 8 series. The tested range is 8.2–8.5. Use 64-bit PHP and xxh64 for all portable filters. Standalone PHP needs no Laravel provider, framework helpers or Node build. Install PDO and its matching extension only for SQL, or a supported Redis client for Redis.

For new Redis deployments, choose a maintained PhpRedis build tested with your PHP version. The integration suite exercised PhpRedis 6.3.0. Use a [dedicated connection](reference/redis.md). Predis 2.x is a historical compatibility option with known security advisories. Predis 3.x is unsupported.

Choose a Laravel release that receives [upstream security fixes](https://laravel.com/docs/13.x/releases). Laravel 10 and 11 are historical compatibility targets.

## Composer

Install the [stable package](https://packagist.org/packages/sunnynath/laravel-bloom) from your project directory.

```sh
composer require "sunnynath/laravel-bloom:^1.0"
```

Run `composer check-platform-reqs` on the target host to verify installed package requirements. Check the optional extensions for your chosen [storage driver](driver-selection.md) separately.

Continue to [quick start](quick-start.md) or [Laravel](laravel.md).
