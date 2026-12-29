<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Contracts;

use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;

interface ClearFilter
{
    /** @throws FilterNotFound
     * @throws StorageFailure
     */
    public function clear(FilterName $name): void;
}
