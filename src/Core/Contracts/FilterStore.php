<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Contracts;

use SunnyNath\Bloom\Core\Exceptions\FilterAlreadyExists;
use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\IncompatibleConfiguration;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

/** A single backend and isolation scope. All operations may throw StorageFailure. */
interface FilterStore
{
    /** @throws FilterAlreadyExists
     * @throws StorageFailure */
    public function create(FilterName $name, FilterOptions $options = new FilterOptions): Filter;

    /** @throws FilterNotFound
     * @throws StorageFailure */
    public function open(FilterName $name): Filter;

    /** Atomically create or open a compatible filter.
     * @throws IncompatibleConfiguration
     * @throws StorageFailure
     */
    public function getOrCreate(FilterName $name, FilterOptions $options = new FilterOptions): Filter;
}
