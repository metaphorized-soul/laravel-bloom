# Configuration

The [shipped file](../config/bloom.php) is the reference. `BLOOM_DRIVER` selects `default` (memory). `defaults.capacity` is 100000 and `defaults.error_rate` is 0.001. Named `filters` declarations are empty initially. Use positive PHP integers and a floating-point probability strictly between zero and one. Never put secrets or live connections in the package config.

Each entry in `drivers` has a `driver` implementation and these defaults. Byte limits are integers.

Name | Settings
---|---
memory | max_filter_bytes 8388608, max_store_bytes 33554432, max_filters 1024
file | path storage/app/private/bloom, namespace default, tenant null, max_filter_bytes 8388608, lock_timeout_ms 5000, batch_size 1024, max_filters 1024
database | connection null, namespace default, table_prefix bloom_, max_filter_bytes 8388608, max_filters 1024, batch_size 512, transaction_attempts 3
redis | connection default, namespace default, prefix bloom, max_filter_bytes 2097152, batch_size 128, max_filters 128
redisbloom | connection bloom_primary, namespace default, prefix bloom_native, scaling true, expansion null (effective 2), max_capacity 1000000, batch_size 128, max_filters 128

Configure dedicated database and Redis connections in Laravel's database configuration. Add another named entry to target a separate store. Cache configuration after deployment and restart workers when changing routes. See [resolution and precedence](architecture/laravel-configuration.md).
