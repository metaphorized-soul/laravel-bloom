# Laravel Bloom documentation

## Getting started

[Install with Composer](installation.md) and [check your first key](quick-start.md). For scripts and imports, see [standalone PHP](standalone-php.md). Before upgrading, review [API and format compatibility](upgrading.md).

## Laravel integration

- [Register the provider and use the facade](laravel.md)
- [Configure stores and named filters](configuration.md)
- [Manage filters with Artisan](artisan.md)

## Filters and storage

Compare [filter types](filter-types.md) and [storage drivers](driver-selection.md) before choosing a backend.

- [Standard](standard-bloom.md) for a known capacity
- [Scalable](scalable-bloom.md) for a growing set
- [Counting](counting-bloom.md) for independently authorized removal
- [Native RedisBloom](reference/redisbloom.md) for server-managed filters

## Capacity and accuracy

[Interpret membership results](false-positives.md), [estimate memory](capacity-planning.md) and [measure lookup costs](performance.md). For native filters, review [observed small-filter accuracy](reference/redisbloom.md#observed-small-filter-accuracy).

## Deployment

- [Choose storage for your environment](deployment/environments.md)
- [Install on shared hosting](shared-hosting.md) and [check private file storage](deployment/shared-hosting.md)
- [Plan a production rollout](production.md) and [check retries and lock contention](deployment/production-checks.md)

## Troubleshooting and recovery

[Diagnose errors](troubleshooting.md) and [restore or rebuild safely](recovery.md). If coverage is uncertain, query the authoritative source even for negative results.

## Technical reference

- [Contracts and driver extensions](reference/extensions.md)
- [Sizing, encoding, hashing and probability](reference/mathematics.md)
- [Portable formats, generations and retry receipts](reference/storage-formats.md)
- [Filesystem publication](reference/filesystem.md) and [database transactions](reference/database.md)
- [Redis bitmaps](reference/redis.md) and [native RedisBloom](reference/redisbloom.md)
- [Laravel scopes, configuration and commands](reference/laravel.md)

## Contributing

See the [contribution guide](../CONTRIBUTING.md) for development requirements and the [security policy](../SECURITY.md) for private reporting.
