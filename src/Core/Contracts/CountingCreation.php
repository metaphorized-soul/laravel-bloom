<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Contracts;

use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;

interface CountingCreation
{
    public function createCounting(FilterName $name, CountingFilterOptions $options = new CountingFilterOptions): CountingFilter;
}
