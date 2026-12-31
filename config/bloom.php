<?php

declare(strict_types=1);

return [
    // Select a configured store by name, not an implementation class.
    'default' => env('BLOOM_DRIVER', 'memory'),
    'drivers' => [
        // Native error_rate is a sizing target. Measure small filters against your own negative queries.
        'redisbloom' => [
            'driver' => 'redisbloom',
            'connection' => 'bloom_primary',
            'namespace' => 'default',
            'prefix' => 'bloom_native',
            'scaling' => true,
            'expansion' => null,
            'max_capacity' => 1000000,
            'max_filters' => 128,
            'batch_size' => 128,
        ],
        'redis' => [
            'driver' => 'redis',
            'connection' => 'default',
            'namespace' => 'default',
            'prefix' => 'bloom',
            'max_filter_bytes' => 2097152,
            'max_filters' => 128,
            'batch_size' => 128,
        ],
        'database' => [
            'driver' => 'database',
            'connection' => null,
            'namespace' => 'default',
            'table_prefix' => 'bloom_',
            'max_filter_bytes' => 8388608,
            'max_filters' => 1024,
            'batch_size' => 512,
            'transaction_attempts' => 3,
        ],
        'file' => [
            'driver' => 'file',
            'path' => storage_path('app/private/bloom'),
            'namespace' => 'default',
            'tenant' => null,
            'max_filter_bytes' => 8388608,
            'lock_timeout_ms' => 5000,
            'batch_size' => 1024,
            'max_filters' => 1024,
        ],
        'memory' => [
            'driver' => 'memory',
            'max_filter_bytes' => 8388608,
            'max_store_bytes' => 33554432,
            'max_filters' => 1024,
        ],
    ],
    'defaults' => ['capacity' => 100000, 'error_rate' => 0.001],
    // Declarations supply options only. Create and populate filters explicitly.
    'filters' => [],
];
