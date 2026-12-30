<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Algorithms;

use SunnyNath\Bloom\Core\Contracts\CountingFilter;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Enums\Capability;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\Storage\PackedCounterArray;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterStatistics;
use SunnyNath\Bloom\Core\ValueObjects\FilterInfo;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;

final readonly class CountingBloomFilter implements CountingFilter
{
    private FilterInfo $info;

    private TypedValueEncoder $encoder;

    private IndexedHashGenerator $generator;

    private PackedCounterArray $storage;

    private function __construct(FilterName $name, public CountingFilterOptions $options)
    {
        $this->info = new FilterInfo($name, $options->dimensions->options, Capability::Remove);
        $this->encoder = new TypedValueEncoder;
        $this->generator = new IndexedHashGenerator;
        $this->storage = new PackedCounterArray($options);
    }

    private function __clone() {}

    public static function create(FilterName $name, CountingFilterOptions $options = new CountingFilterOptions): self
    {
        return new self($name, $options);
    }

    /** @return list<int> */
    private function positions(mixed $value): array
    {
        return $this->generator->indexes($this->encoder->encode($value), $this->options->dimensions);
    }

    public function add(mixed $value): Insertion
    {
        $positions = $this->positions($value);
        $result = Insertion::Changed;
        $this->storage->update($positions, true);

        return $result;
    }

    /** Requires independent proof of one outstanding typed insertion in this generation. */
    public function removeKnownPresent(mixed $value): void
    {
        $this->storage->update($this->positions($value), false);
    }

    public function check(mixed $value): Membership
    {
        foreach ($this->positions($value) as $position) {
            if ($this->storage->read($position) === 0) {
                return Membership::DefinitelyAbsent;
            }
        }

        return Membership::PossiblyPresent;
    }

    public function countingStatistics(): CountingFilterStatistics
    {
        return $this->storage->statistics();
    }

    public function mightContain(mixed $value): bool
    {
        return $this->check($value)->mightContain();
    }

    public function addMany(iterable $values): array
    {
        $results = [];
        foreach ($values as $value) {
            $results[] = $this->add($value);
        }

        return $results;
    }

    public function checkMany(iterable $values): array
    {
        $results = [];
        foreach ($values as $value) {
            $results[] = $this->check($value);
        }

        return $results;
    }

    public function mightContainMany(iterable $values): array
    {
        $results = [];
        foreach ($values as $value) {
            $results[] = $this->mightContain($value);
        }

        return $results;
    }

    public function info(): FilterInfo
    {
        return $this->info;
    }
}
