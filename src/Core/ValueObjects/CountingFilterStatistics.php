<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\ValueObjects;

final readonly class CountingFilterStatistics
{
    public int $zero;

    public int $occurrences;

    public float $occupancy;

    public float $conditionalErrorRate;

    public function __construct(public CountingFilterOptions $options, public int $nonzero, public int $sum, public int $saturated, public int $maximumObserved)
    {
        $d = $options->dimensions;
        $this->zero = $d->bitCount - $nonzero;
        $this->occurrences = intdiv($sum, $d->hashCount);
        $positions = new FilterStatistics($d, $nonzero, 'typed-v1');
        $this->occupancy = $positions->occupancy;
        $this->conditionalErrorRate = $positions->conditionalErrorRate;
    }
}
