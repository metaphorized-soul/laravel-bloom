<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Algorithms;

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;

final class ScalableFilterSizer
{
    public static function layer(ScalableFilterOptions $options, mixed $index): FilterDimensions
    {
        if (! is_int($index) || $index < 0 || $index >= $options->maxLayers) {
            throw new InvalidConfiguration('Layer index outside configured range.');
        }
        $n = $options->initial->capacity;
        $target = $options->initial->errorRate;
        $p = $target * (1 - $options->tighteningRatio);
        $sum = $p;
        for ($i = 0; $i < $index; $i++) {
            if ($n > intdiv(FilterDimensions::MAX_BITS, $options->growthFactor)) {
                throw new InvalidConfiguration('Scalable capacity exceeds portable limit.');
            }
            $n *= $options->growthFactor;
            $p *= $options->tighteningRatio;
            if ($p < FilterDimensions::MIN_RATE || $sum + $p <= $sum || $sum + $p > $target) {
                throw new InvalidConfiguration('Layer probability cannot be represented within the budget.');
            }
            $sum += $p;
        }

        return FilterSizer::calculate(new FilterOptions(['capacity' => $n, 'error_rate' => $p]));
    }
}
