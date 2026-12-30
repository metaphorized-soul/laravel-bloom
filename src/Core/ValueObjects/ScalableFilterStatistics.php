<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\ValueObjects;

final readonly class ScalableFilterStatistics
{
    public int $capacity;

    public int $bytes;

    public int $bits;

    public int $occupied;

    public int $activeLayer;

    public int $remainingBytes;

    public float $occupancy;

    public float $allocatedRate;

    public float $estimatedRate;

    public float $estimatedAtCapacity;

    /** @param non-empty-list<FilterStatistics> $layers
     * @param list<int> $changes */
    public function __construct(public ScalableFilterOptions $options, public array $layers, public array $changes)
    {
        $capacity = $bytes = $bits = $occupied = 0;
        $allocated = $rate = $design = 0.0;
        foreach ($layers as $layer) {
            $d = $layer->dimensions;
            $capacity += $d->options->capacity;
            $bytes += $d->byteCount;
            $bits += $d->bitCount;
            $occupied += $layer->occupiedBitCount;
            $allocated += $d->options->errorRate;
            $rate += $layer->conditionalErrorRate;
            $design += $d->estimatedErrorRate;
        }
        $this->capacity = $capacity;
        $this->bytes = $bytes;
        $this->bits = $bits;
        $this->occupied = $occupied;
        $this->activeLayer = count($layers) - 1;
        $this->remainingBytes = $options->maxBytes - $bytes;
        $this->occupancy = $occupied / $bits;
        $this->allocatedRate = $allocated;
        $this->estimatedRate = min(1.0, $rate);
        $this->estimatedAtCapacity = min(1.0, $design);
    }
}
