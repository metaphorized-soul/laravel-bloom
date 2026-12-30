<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\RedisBloom;

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Redis\RedisStoreOptions;

final readonly class RedisBloomStoreOptions
{
    public string $root;

    public int $growth;

    public int $maxCapacity;

    public int $batchSize;

    public int $maxFilters;

    public function __construct(mixed $namespace = 'default', mixed $prefix = 'bloom_native', mixed $scaling = true, mixed $expansion = null, mixed $maxCapacity = 1000000, mixed $maxFilters = 128, mixed $batchSize = 128)
    {
        $scope = new RedisStoreOptions($namespace, $prefix, maxFilters: $maxFilters, batchSize: $batchSize);
        if (! is_bool($scaling) || (! $scaling && $expansion !== null) || ($expansion !== null && (! is_int($expansion) || $expansion < 1 || $expansion > 8)) || ! is_int($maxCapacity) || $maxCapacity < 1 || $maxCapacity > 10000000) {
            throw new InvalidConfiguration('Invalid native scaling, expansion or capacity limit.');
        }
        $this->root = $scope->key().':redisbloom-v1';
        $this->growth = $scaling ? ($expansion ?? 2) : 0;
        $this->maxCapacity = $maxCapacity;
        $this->batchSize = $scope->batchSize;
        $this->maxFilters = $scope->maxFilters;
    }

    public function validate(FilterOptions $options): void
    {
        if ($options->capacity > $this->maxCapacity || $options->errorRate < 1e-9 || $options->errorRate > 0.5) {
            throw new InvalidConfiguration('Native capacity exceeds limit or error_rate outside [1e-9, 0.5].');
        }
    }
}
