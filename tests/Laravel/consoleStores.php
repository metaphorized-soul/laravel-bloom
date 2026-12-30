<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Contracts\ConditionalLifecycle;
use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Core\Contracts\FilterStore;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\File\FileStore;

class LegacyConsoleStore implements FilterStore
{
    public function __construct(protected FileStore $store) {}

    public function open(FilterName $name): Filter
    {
        return $this->store->open($name);
    }

    public function create(FilterName $name, FilterOptions $options = new FilterOptions): Filter
    {
        return $this->store->create($name, $options);
    }

    public function getOrCreate(FilterName $name, FilterOptions $options = new FilterOptions): Filter
    {
        return $this->store->getOrCreate($name, $options);
    }
}

final class RacingConsoleStore extends LegacyConsoleStore implements ConditionalLifecycle
{
    private function win(Filter $filter): void
    {
        $name = $filter->info()->name;
        $this->store->clear($name);
        $this->store->open($name)->add('winner');
    }

    public function clearIfCurrent(Filter $filter): void
    {
        $this->win($filter);
        $this->store->clearIfCurrent($filter);
    }

    public function deleteIfCurrent(Filter $filter): void
    {
        $this->win($filter);
        $this->store->deleteIfCurrent($filter);
    }
}
