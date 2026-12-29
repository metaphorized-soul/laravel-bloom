<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Contracts;

use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;

interface DeleteFilter
{
    /** @throws FilterNotFound
     * @throws StorageFailure
     */
    public function delete(FilterName $name): void;
}
