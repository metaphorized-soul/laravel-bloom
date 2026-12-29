<?php

declare(strict_types=1);

return [
    // Select a configured store by name, not an implementation class.
    'default' => env('BLOOM_DRIVER', 'memory'),
    'drivers' => [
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
