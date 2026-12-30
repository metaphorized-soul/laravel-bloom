<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Contracts;

use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;

interface ScalableCreation
{
    public function createScalable(FilterName $name, ScalableFilterOptions $options = new ScalableFilterOptions): Filter;
}
