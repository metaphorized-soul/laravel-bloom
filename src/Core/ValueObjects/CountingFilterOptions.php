<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\ValueObjects;

use SunnyNath\Bloom\Core\Algorithms\FilterSizer;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\MemoryLimitExceeded;
use SunnyNath\Bloom\Core\Storage\BinaryBitSet;

final readonly class CountingFilterOptions
{
    public FilterDimensions $dimensions;

    public int $counterBits;

    public int $maximum;

    public int $maxBytes;

    public int $byteCount;

    /** @param array<array-key,mixed> $options */
    public function __construct(array $options = [])
    {
        ['counter_bits' => $width,'max_bytes' => $limit] = $options + ['counter_bits' => 8, 'max_bytes' => BinaryBitSet::DEFAULT_MAX_BYTES];
        unset($options['counter_bits'],$options['max_bytes']);
        if (! in_array($width, [4, 8, 16], true) || ! is_int($limit) || $limit < 1) {
            throw new InvalidConfiguration('Use 4, 8 or 16 counter bits and a positive integer max_bytes.');
        }
        $this->dimensions = FilterSizer::calculate(new FilterOptions($options));
        $this->counterBits = $width;
        $this->maximum = (1 << $width) - 1;
        $this->maxBytes = $limit;
        // Even (2^47 - 1) positions times 65535 fit a signed 64-bit sum.
        $this->byteCount = intdiv($this->dimensions->bitCount * $width + 7, 8);
        if ($this->byteCount > $limit) {
            throw new MemoryLimitExceeded('Packed counters exceed max_bytes.');
        }
    }
}
