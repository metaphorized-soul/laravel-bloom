<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\ValueObjects;

final readonly class ScalableFilterStatistics
{
    public bool $saturated;

    public bool $rolloverRequired;

    public ?bool $canExpand;

    public ?int $remainingReservedLayers;

    public ?FilterDimensions $nextLayer;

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
    public function __construct(public ScalableFilterOptions $options, public array $layers, public array $changes, public ?ScalableReservation $reservation = null)
    {
        $saturated = false;
        $capacity = $bytes = $bits = $occupied = 0;
        $allocated = $rate = $design = 0.0;
        foreach ($layers as $layer) {
            $d = $layer->dimensions;
            $saturated = $saturated || $layer->occupiedBitCount === $d->bitCount;
            $capacity += $d->options->capacity;
            $bytes += $d->byteCount;
            $bits += $d->bitCount;
            $occupied += $layer->occupiedBitCount;
            $allocated += $d->options->errorRate;
            $rate += $layer->conditionalErrorRate;
            $design += $d->estimatedErrorRate;
        }
        $this->saturated = $saturated;
        $this->capacity = $capacity;
        $this->bytes = $bytes;
        $this->bits = $bits;
        $this->occupied = $occupied;
        $this->activeLayer = count($layers) - 1;
        $this->rolloverRequired = $changes[$this->activeLayer] === $layers[$this->activeLayer]->dimensions->options->capacity;
        $this->remainingReservedLayers = $reservation === null ? null : $reservation->layerCount - count($layers);
        $this->nextLayer = $reservation->layers[count($layers)] ?? null;
        $this->canExpand = $reservation === null ? null : (! $saturated && $this->nextLayer !== null);
        $this->remainingBytes = $options->maxBytes - $bytes;
        $this->occupancy = $occupied / $bits;
        $this->allocatedRate = $allocated;
        $this->estimatedRate = min(1.0, $rate);
        $this->estimatedAtCapacity = min(1.0, $design);
    }
}
