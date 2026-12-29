<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\ValueObjects;

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;

final readonly class FilterOptions
{
    public int $capacity;

    public float $errorRate;

    /** @param array<array-key,mixed> $options */
    public function __construct(array $options = [])
    {
        if (array_diff_key($options, ['capacity' => true, 'error_rate' => true]) !== []) {
            throw new InvalidConfiguration('Only capacity and error_rate are accepted.');
        }
        ['capacity' => $capacity,'error_rate' => $rate] = $options + ['capacity' => 100000, 'error_rate' => 0.001];
        if (! is_int($capacity) || $capacity < 1) {
            throw new InvalidConfiguration('Capacity must be a positive PHP integer.');
        }
        if (! is_float($rate) || ! is_finite($rate) || $rate <= 0 || $rate >= 1) {
            throw new InvalidConfiguration('Use a finite floating-point error_rate strictly between zero and one.');
        }
        $this->capacity = $capacity;
        $this->errorRate = $rate;
    }
}
