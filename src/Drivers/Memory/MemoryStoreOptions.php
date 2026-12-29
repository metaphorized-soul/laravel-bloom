<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Memory;

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Storage\BinaryBitSet;

final readonly class MemoryStoreOptions
{
    public int $maxFilterBytes;

    public int $maxStoreBytes;

    public int $maxFilters;

    public function __construct(mixed $maxFilterBytes = BinaryBitSet::DEFAULT_MAX_BYTES, mixed $maxStoreBytes = 33_554_432, mixed $maxFilters = 1024)
    {
        $this->maxFilterBytes = self::limit($maxFilterBytes);
        $this->maxStoreBytes = self::limit($maxStoreBytes);
        $this->maxFilters = self::limit($maxFilters);
    }

    private static function limit(mixed $value): int
    {
        if (! is_int($value) || $value < 1) {
            throw new InvalidConfiguration('Memory store limits must be positive integers.');
        }

        return $value;
    }
}
