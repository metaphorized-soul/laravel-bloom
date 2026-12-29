<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\ValueObjects;

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\Storage\BinaryBitSet;

final readonly class FilterStatistics
{
    public const PROFILE = IndexedHashGenerator::PROFILE;

    public const POLICY = FilterDimensions::POLICY;

    public const BIT_ORDER = BinaryBitSet::ORDER;

    public int $occupiedBitCount;

    public float $occupancy;

    public float $conditionalErrorRate;

    public function __construct(public FilterDimensions $dimensions, mixed $occupiedBitCount, public string $encoderId)
    {
        $m = $dimensions->bitCount;
        $k = $dimensions->hashCount;
        if (! is_int($occupiedBitCount) || $occupiedBitCount < 0 || $occupiedBitCount > $m) {
            throw new InvalidConfiguration('Occupied count must be an integer within the usable bit count.');
        }
        $this->occupiedBitCount = $occupiedBitCount;
        $this->occupancy = $occupiedBitCount / $m;
        $rate = $occupiedBitCount < $k ? 0.0 : 1.0;
        for ($i = 0; $i < $k && $rate > 0; $i++) {
            $rate *= ($occupiedBitCount - $i) / ($m - $i);
        }
        $this->conditionalErrorRate = $rate;
    }
}
