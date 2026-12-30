<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Laravel;

use SunnyNath\Bloom\Core\Contracts\ClearFilter;
use SunnyNath\Bloom\Core\Contracts\CountingCreation;
use SunnyNath\Bloom\Core\Contracts\CountingFilter;
use SunnyNath\Bloom\Core\Contracts\DeleteFilter;
use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Core\Contracts\FilterDiscovery;
use SunnyNath\Bloom\Core\Contracts\FilterStore;
use SunnyNath\Bloom\Core\Contracts\RebuildFilter;
use SunnyNath\Bloom\Core\Contracts\ScalableCreation;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedCapability;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;

final readonly class BloomStore
{
    public function __construct(private FilterStore $store, private Configuration $config) {}

    public function store(): FilterStore
    {
        return $this->store;
    }

    /** @param array<array-key,mixed> $options */
    public function createCounting(mixed $name, array $options = []): CountingFilter
    {
        if (! $this->store instanceof CountingCreation) {
            throw new UnsupportedCapability('Counting creation is unavailable on this store.');
        }
        $n = new FilterName($name);
        $defaults = $this->config->options($n, []);

        return $this->store->createCounting($n, new CountingFilterOptions($options + ['capacity' => $defaults->capacity, 'error_rate' => $defaults->errorRate]));
    }

    /** @param array<array-key,mixed> $options */
    public function createScalable(mixed $name, array $options = []): Filter
    {
        if (! $this->store instanceof ScalableCreation) {
            throw new UnsupportedCapability('Portable scalable creation is unavailable on this store.');
        }
        $n = new FilterName($name);
        $defaults = $this->config->options($n, []);

        return $this->store->createScalable($n, new ScalableFilterOptions($options + ['capacity' => $defaults->capacity, 'error_rate' => $defaults->errorRate]));
    }

    /** @param array<array-key,mixed> $options */
    public function create(mixed $name, array $options = []): Filter
    {
        $n = new FilterName($name);

        return $this->store->create($n, $this->config->options($n, $options));
    }

    /** @param array<array-key,mixed> $options */
    public function getOrCreate(mixed $name, array $options = []): Filter
    {
        $n = new FilterName($name);

        return $this->store->getOrCreate($n, $this->config->options($n, $options));
    }

    public function open(mixed $name): Filter
    {
        return $this->store->open(new FilterName($name));
    }

    public function filter(mixed $name): Filter
    {
        return $this->open($name);
    }

    private function discovery(): FilterDiscovery
    {
        if (! $this->store instanceof FilterDiscovery) {
            throw new UnsupportedCapability('Store does not support discovery.');
        }

        return $this->store;
    }

    public function exists(mixed $name): bool
    {
        return $this->discovery()->exists(new FilterName($name));
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map(static fn (FilterName $n): string => $n->value, $this->discovery()->names());
    }

    public function clear(mixed $name): void
    {
        if (! $this->store instanceof ClearFilter) {
            throw new UnsupportedCapability('Store does not support clear.');
        }
        $this->store->clear(new FilterName($name));
    }

    public function delete(mixed $name): void
    {
        if (! $this->store instanceof DeleteFilter) {
            throw new UnsupportedCapability('Store does not support delete.');
        }
        $this->store->delete(new FilterName($name));
    }

    /** @param iterable<mixed> $values */
    public function rebuild(mixed $name, iterable $values): void
    {
        if (! $this->store instanceof RebuildFilter) {
            throw new UnsupportedCapability('Store does not support rebuild.');
        }
        $this->store->rebuild(new FilterName($name), $values);
    }
}
