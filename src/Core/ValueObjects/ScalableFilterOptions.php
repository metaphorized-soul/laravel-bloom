<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\ValueObjects;

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;

final readonly class ScalableFilterOptions
{
    public FilterOptions $initial;

    public int $growthFactor;

    public float $tighteningRatio;

    public int $maxLayers;

    public int $maxBytes;

    public int $maxLayerBytes;

    /** @param array<array-key,mixed> $options */
    public function __construct(array $options = [])
    {
        $defaults = ['growth_factor' => 2, 'tightening_ratio' => 0.5, 'max_layers' => 32, 'max_bytes' => 8388608, 'max_layer_bytes' => 8388608];
        $this->initial = new FilterOptions(array_diff_key($options, $defaults));
        $s = $options + $defaults;
        foreach (['growth_factor', 'max_layers', 'max_bytes', 'max_layer_bytes'] as $key) {
            if (! is_int($s[$key]) || $s[$key] < 1) {
                throw new InvalidConfiguration('Scalable integer parameters must be positive integers.');
            }
        }
        $r = $s['tightening_ratio'];
        if (! is_float($r) || ! is_finite($r) || $r <= 0 || $r >= 1 || $s['growth_factor'] < 2 || $s['max_layers'] > 64) {
            throw new InvalidConfiguration('Require 0 < tightening_ratio < 1, growth_factor >= 2 and 1–64 layers.');
        }
        $this->growthFactor = $s['growth_factor'];
        $this->tighteningRatio = $r;
        $this->maxLayers = $s['max_layers'];
        $this->maxBytes = $s['max_bytes'];
        $this->maxLayerBytes = $s['max_layer_bytes'];
        FilterDimensions::validateOptions(new FilterOptions(['capacity' => $this->initial->capacity, 'error_rate' => $this->initial->errorRate * (1 - $r)]));
    }
}
