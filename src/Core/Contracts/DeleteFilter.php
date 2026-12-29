<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Contracts;

use SunnyNath\Bloom\Core\ValueObjects\FilterName;

interface DeleteFilter
{
    public function delete(FilterName $name): void;
}
