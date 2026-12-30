<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Memory;

use SunnyNath\Bloom\Core\Algorithms\CountingBloomFilter;
use SunnyNath\Bloom\Core\Algorithms\FilterSizer;
use SunnyNath\Bloom\Core\Algorithms\ScalableBloomFilter;
use SunnyNath\Bloom\Core\Algorithms\ScalableFilterSizer;
use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Contracts\ClearFilter;
use SunnyNath\Bloom\Core\Contracts\ConditionalLifecycle;
use SunnyNath\Bloom\Core\Contracts\CountingCreation;
use SunnyNath\Bloom\Core\Contracts\DeleteFilter;
use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Core\Contracts\FilterDiscovery;
use SunnyNath\Bloom\Core\Contracts\FilterStore;
use SunnyNath\Bloom\Core\Contracts\RebuildFilter;
use SunnyNath\Bloom\Core\Contracts\ScalableCreation;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Exceptions\FilterAlreadyExists;
use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\IncompatibleConfiguration;
use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\Exceptions\MemoryLimitExceeded;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedCapability;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;

final class MemoryStore implements ClearFilter, ConditionalLifecycle, CountingCreation, DeleteFilter, FilterDiscovery, FilterStore, RebuildFilter, ScalableCreation
{
    /** @var array<string,MemoryGeneration> */
    private array $registry = [];

    private int $active = 0;

    private int $reserved = 0;

    public function __construct(public readonly MemoryStoreOptions $limits = new MemoryStoreOptions) {}

    private function __clone() {}

    public function __serialize(): never
    {
        throw new UnsupportedCapability('Memory stores cannot be serialized.');
    }

    /** @param array<array-key,mixed> $data */
    public function __unserialize(array $data): never
    {
        throw new UnsupportedCapability('Memory stores cannot be restored.');
    }

    public function activeBytes(): int
    {
        return $this->active;
    }

    public function reservedBytes(): int
    {
        return $this->reserved;
    }

    public function count(): int
    {
        return count($this->registry);
    }

    public function exists(FilterName $name): bool
    {
        return isset($this->registry[':'.$name->value]);
    }

    /** @return list<FilterName> */
    public function names(): array
    {
        $names = [];
        foreach ($this->registry as $generation) {
            $names[] = $generation->info->name;
        }

        return $names;
    }

    private function resolve(FilterName $name): MemoryGeneration
    {
        return $this->registry[':'.$name->value] ?? throw new FilterNotFound('Filter does not exist in this store.');
    }

    private function reserve(int $bytes): void
    {
        if ($bytes > $this->limits->maxFilterBytes) {
            throw new MemoryLimitExceeded('Filter exceeds maxFilterBytes.');
        }
        if ($bytes > $this->limits->maxStoreBytes - $this->active - $this->reserved) {
            throw new MemoryLimitExceeded('Insufficient maxStoreBytes for active and pending filters.');
        }
        $this->reserved += $bytes;
    }

    public function create(FilterName $name, FilterOptions $options = new FilterOptions): MemoryFilter
    {
        return $this->publish($name, $options);
    }

    public function createScalable(FilterName $name, ScalableFilterOptions $options = new ScalableFilterOptions): MemoryFilter
    {
        return $this->publish($name, $options);
    }

    public function createCounting(FilterName $name, CountingFilterOptions $options = new CountingFilterOptions): CountingMemoryFilter
    {
        $handle = $this->publish($name, $options);
        if (! $handle instanceof CountingMemoryFilter) {
            throw new \LogicException;
        }

        return $handle;
    }

    private function handle(MemoryGeneration $generation): MemoryFilter
    {
        return $generation->engine instanceof CountingBloomFilter ? new CountingMemoryFilter($this, $generation) : new MemoryFilter($this, $generation);
    }

    private function publish(FilterName $name, FilterOptions|ScalableFilterOptions|CountingFilterOptions $options): MemoryFilter
    {
        if ($this->exists($name)) {
            throw new FilterAlreadyExists('Filter already exists. Use open to share it.');
        }
        if ($this->count() >= $this->limits->maxFilters) {
            throw new MemoryLimitExceeded('Store has reached maxFilters.');
        }
        $bytes = $options instanceof CountingFilterOptions ? $options->byteCount : ($options instanceof ScalableFilterOptions ? ScalableFilterSizer::layer($options, 0) : FilterSizer::calculate($options))->byteCount;
        $this->reserve($bytes);
        try {
            $engine = match (true) {
                $options instanceof CountingFilterOptions => CountingBloomFilter::create($name, $options),$options instanceof ScalableFilterOptions => ScalableBloomFilter::create($name, $options),default => StandardBloomFilter::create($name, $options, $this->limits->maxFilterBytes)
            };
            $generation = new MemoryGeneration($engine, $bytes);
            $handle = $this->handle($generation);
            // First-use autoloaders can re-enter this store during construction.
            if ($this->exists($name) || $this->count() >= $this->limits->maxFilters) {
                throw new LifecycleConflict('Registry changed during creation. Resolve the name again.');
            }
            $this->registry[':'.$name->value] = $generation;
            $this->active += $bytes;

            return $handle;
        } finally {
            $this->reserved -= $bytes;
        }
    }

    public function open(FilterName $name): MemoryFilter
    {
        return $this->handle($this->resolve($name));
    }

    public function getOrCreate(FilterName $name, FilterOptions $options = new FilterOptions): MemoryFilter
    {
        if (! $this->exists($name)) {
            return $this->create($name, $options);
        }
        $generation = $this->resolve($name);
        $current = $generation->info->options;
        if (! $generation->engine instanceof StandardBloomFilter || $current->capacity !== $options->capacity || $current->errorRate !== $options->errorRate) {
            throw new IncompatibleConfiguration('Existing capacity or error_rate differs. Open it or use a different name.');
        }

        return new MemoryFilter($this, $generation);
    }

    private function mutable(FilterName $name): MemoryGeneration
    {
        $current = $this->resolve($name);
        if ($current->replacing) {
            throw new LifecycleConflict('A replacement is already in progress.');
        }

        return $current;
    }

    public function delete(FilterName $name): void
    {
        $this->retire($this->mutable($name));
    }

    private function retire(MemoryGeneration $current): void
    {
        $name = $current->info->name;
        unset($this->registry[':'.$name->value]);
        $this->active -= $current->bytes;
        $current->engine = null;
    }

    public function clear(FilterName $name): void
    {
        $this->rebuild($name, []);
    }

    public function rebuild(FilterName $name, iterable $values): void
    {
        $this->replace($this->mutable($name), $values);
    }

    /** @param iterable<mixed> $values */
    private function replace(MemoryGeneration $current, iterable $values): void
    {
        $name = $current->info->name;
        $scalable = $current->engine instanceof ScalableBloomFilter ? $current->engine->options : null;
        $bytes = $scalable === null ? $current->bytes : ScalableFilterSizer::layer($scalable, 0)->byteCount;
        $this->reserve($bytes);
        $current->replacing = true;
        try {
            $next = match (true) {
                $current->engine instanceof CountingBloomFilter => CountingBloomFilter::create($name, $current->engine->options),$scalable !== null => ScalableBloomFilter::create($name, $scalable),default => StandardBloomFilter::create($name, $current->info->options, $this->limits->maxFilterBytes)
            };
            foreach ($values as $value) {
                if ($next instanceof ScalableBloomFilter) {
                    $next->addWithin($value, $this->available($bytes));
                    $this->reserved += $next->byteCount() - $bytes;
                    $bytes = $next->byteCount();
                } else {
                    $next->add($value);
                }
            }
            if ($this->resolve($name) !== $current) {
                throw new LifecycleConflict('Generation changed during replacement.');
            }
            $this->registry[':'.$name->value] = new MemoryGeneration($next, $bytes);
            $this->active += $bytes - $current->bytes;
            $current->engine = null;
        } finally {
            $current->replacing = false;
            $this->reserved -= $bytes;
        }
    }

    private function available(int $bytes): int
    {
        return min($this->limits->maxFilterBytes - $bytes, $this->limits->maxStoreBytes - $this->active - $this->reserved);
    }

    /** @internal */
    public function insertScalable(MemoryFilter $filter, mixed $value): Insertion
    {
        $current = $this->original($filter);
        $engine = $current->engine;
        if (! $engine instanceof ScalableBloomFilter) {
            throw new IncompatibleConfiguration;
        }
        $result = $engine->addWithin($value, $this->available($current->bytes));
        $this->active += $engine->byteCount() - $current->bytes;
        $current->bytes = $engine->byteCount();

        return $result;
    }

    private function original(Filter $filter): MemoryGeneration
    {
        if (! $filter instanceof MemoryFilter || ! in_array($filter::class, [MemoryFilter::class, CountingMemoryFilter::class], true)) {
            throw new StaleFilterHandle;
        }
        // Each publication owns a distinct immutable FilterInfo instance.
        $info = $filter->originalFor($this);
        $head = $this->resolve($info->name);
        if ($head->info !== $info) {
            throw new StaleFilterHandle;
        }

        return $head;
    }

    public function clearIfCurrent(Filter $filter): void
    {
        $head = $this->original($filter);
        $this->replace($head, []);
    }

    public function deleteIfCurrent(Filter $filter): void
    {
        $head = $this->original($filter);
        $this->retire($head);
    }
}
