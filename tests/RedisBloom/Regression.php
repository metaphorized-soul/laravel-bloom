<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\RedisBloom;

final class Regression
{
    /** @return array{float,float,float,string} */
    public static function evaluate(int $capacity, float $target, int $submitted, int $filters, bool $scaling, int $n, int $hits, int $fn): array
    {
        if ($capacity < 1 || ! is_finite($target) || $target <= 0 || $target >= 1 || $n < 1 || $hits < 0 || $hits > $n || $fn < 0 || $submitted < 0 || $fn > $submitted || $filters < 1 || (! $scaling && $filters !== 1) || $filters > $submitted + 1) {
            throw new \InvalidArgumentException('Invalid study row');
        }
        $z = 4.5;
        $p = $hits / $n;
        $mid = $p + $z * $z / (2 * $n);
        $width = $z * sqrt(($p * (1 - $p) + $z * $z / (4 * $n)) / $n);
        $den = 1 + $z * $z / $n;

        $low = max(0., ($mid - $width) / $den);
        $high = min(1., ($mid + $width) / $den);
        // Diagnostic envelope, not a probability guarantee for the native implementation.
        $budget = $scaling ? $target * (1 - 0.5 ** $filters) : $target;
        $load = min(1., $submitted / $capacity);
        $hard = min(0.25, (2 + 2 * $load) * $budget + 0.12 * $filters / $capacity);
        $failed = $fn > 0 || ($submitted === 0 && $hits > 0) || $hits === $n || $low > $hard;

        return [$p, $low, $high, $failed ? 'FAIL' : ($low > $budget ? 'WARN' : 'PASS')];
    }
}
