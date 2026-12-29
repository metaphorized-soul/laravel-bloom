<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Contracts;

use SunnyNath\Bloom\Core\ValueObjects\FilterName;

interface FilterDiscovery
{
    public function exists(FilterName $name): bool;

    /** @return list<FilterName> */
    public function names(): array;
}
