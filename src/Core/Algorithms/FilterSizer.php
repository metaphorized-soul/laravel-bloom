<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Algorithms;

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

final class FilterSizer
{
    public static function calculate(FilterOptions $options): FilterDimensions
    {
        FilterDimensions::validateOptions($options);
        $logP = log($options->errorRate);
        if ($options->capacity === 1) {
            // The central binomial coefficient maximizes the number of masks.
            for ($m = 2; $m <= 2 * FilterDimensions::MAX_HASHES; $m++) {
                $k = intdiv($m, 2);
                if (FilterDimensions::logSingle($m, $k) <= $logP + 1e-12) {
                    return new FilterDimensions($options, $m, $k);
                }
            }
            throw new InvalidConfiguration('Single-item target exceeds the mask budget.');
        }
        $best = null;
        for ($k = 1; $k <= FilterDimensions::MAX_HASHES; $k++) {
            $x = $logP / $k;
            $logEmpty = $x < -M_LN2 ? log1p(-exp($x)) : log(-expm1($x));
            $required = ceil($k / -expm1($logEmpty / $options->capacity));
            if (! is_finite($required) || $required > FilterDimensions::MAX_BITS) {
                continue;
            }
            $bits = max($k + 1, (int) $required);
            if ($best === null || $bits < $best->bitCount) {
                $best = new FilterDimensions($options, $bits, $k);
            }
        }

        return $best ?? throw new InvalidConfiguration('Required bit count exceeds the portable limit. Reduce capacity or increase error_rate.');
    }
}
