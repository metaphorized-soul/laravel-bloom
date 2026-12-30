<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Memory;

use SunnyNath\Bloom\Core\Algorithms\CountingBloomFilter;
use SunnyNath\Bloom\Core\Algorithms\ScalableBloomFilter;
use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedCapability;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterStatistics;
use SunnyNath\Bloom\Core\ValueObjects\FilterInfo;
use SunnyNath\Bloom\Core\ValueObjects\FilterStatistics;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterStatistics;
use WeakReference;

readonly class MemoryFilter implements Filter
{
    /** @var WeakReference<MemoryGeneration> */
    private WeakReference $generation;

    /** @var WeakReference<MemoryStore> */
    private WeakReference $owner;

    /** @internal */
    final public function __construct(MemoryStore $store, MemoryGeneration $generation)
    {
        $this->generation = WeakReference::create($generation);
        $this->owner = WeakReference::create($store);
    }

    private function __clone() {}

    public function __serialize(): never
    {
        throw new UnsupportedCapability('Memory handles cannot be serialized.');
    }

    /** @param array<array-key,mixed> $data */
    public function __unserialize(array $data): never
    {
        throw new UnsupportedCapability('Memory handles cannot be restored.');
    }

    private function current(bool $write = false): MemoryGeneration
    {
        $generation = $this->generation->get();
        if ($this->owner->get() === null || $generation === null || $generation->engine === null) {
            throw new StaleFilterHandle('Generation unavailable. Open the current filter from its live store.');
        }
        if ($write && $generation->replacing) {
            throw new LifecycleConflict('Writes are blocked during replacement.');
        }

        return $generation;
    }

    final protected function decrement(mixed $value): void
    {
        $engine = $this->engine(true);
        if (! $engine instanceof CountingBloomFilter) {
            throw new UnsupportedCapability;
        }
        $engine->removeKnownPresent($value);
    }

    final protected function counterStats(): CountingFilterStatistics
    {
        $engine = $this->engine();
        if (! $engine instanceof CountingBloomFilter) {
            throw new UnsupportedCapability;
        }

        return $engine->countingStatistics();
    }

    private function engine(bool $write = false): StandardBloomFilter|ScalableBloomFilter|CountingBloomFilter
    {
        return $this->current($write)->engine ?? throw new StaleFilterHandle('Generation retired.');
    }

    public function add(mixed $value): Insertion
    {
        $engine = $this->engine(true);
        if ($engine instanceof ScalableBloomFilter) {
            return ($this->owner->get() ?? throw new StaleFilterHandle)->insertScalable($this, $value);
        }

        return $engine->add($value);
    }

    public function check(mixed $value): Membership
    {
        return $this->engine()->check($value);
    }

    public function mightContain(mixed $value): bool
    {
        return $this->engine()->mightContain($value);
    }

    public function info(): FilterInfo
    {
        return $this->current()->info;
    }

    public function statistics(): FilterStatistics
    {
        $engine = $this->engine();
        if ($engine instanceof CountingBloomFilter) {
            throw new UnsupportedCapability('Use countingStatistics for counting filters.');
        }
        if ($engine instanceof ScalableBloomFilter) {
            throw new UnsupportedCapability('Use scalableStatistics for layered filters.');
        }

        return $engine->statistics();
    }

    public function scalableStatistics(): ?ScalableFilterStatistics
    {
        $engine = $this->engine();

        return $engine instanceof ScalableBloomFilter ? $engine->statistics() : null;
    }

    public function addMany(iterable $values): array
    {
        $this->current(true);
        $results = [];
        foreach ($values as $value) {
            $results[] = $this->add($value);
        }
        $this->current(true);

        return $results;
    }

    public function checkMany(iterable $values): array
    {
        $this->current();
        $results = [];
        foreach ($values as $value) {
            $results[] = $this->check($value);
        }
        $this->current();

        return $results;
    }

    public function mightContainMany(iterable $values): array
    {
        $this->current();
        $results = [];
        foreach ($values as $value) {
            $results[] = $this->mightContain($value);
        }
        $this->current();

        return $results;
    }

    /** @internal */
    public function originalFor(MemoryStore $owner): FilterInfo
    {
        if ($this->owner->get() !== $owner) {
            throw new StaleFilterHandle;
        }

        return $this->current(true)->info;
    }
}
