<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Contracts;

use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;

interface RebuildFilter
{
    /** Publish only a complete replacement generation.
     * @param  iterable<mixed>  $values
     *
     * @throws FilterNotFound
     * @throws StorageFailure
     */
    public function rebuild(FilterName $name, iterable $values): void;
}
