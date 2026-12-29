<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Algorithms;

use SunnyNath\Bloom\Core\Contracts\BitStorage;
use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedCapability;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\Storage\BinaryBitSet;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;
use SunnyNath\Bloom\Core\ValueObjects\FilterInfo;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterStatistics;

final readonly class StandardBloomFilter implements Filter
{
    private FilterInfo $info;

    private TypedValueEncoder $encoder;

    private IndexedHashGenerator $generator;

    private function __construct(FilterName $name, private FilterDimensions $dimensions, private BitStorage $storage)
    {
        if ($storage->bitCount() !== $dimensions->bitCount) {
            throw new InvalidConfiguration('Storage length must match the usable bit count.');
        }
        $this->info = new FilterInfo($name, $dimensions->options);
        $this->encoder = new TypedValueEncoder;
        $this->generator = new IndexedHashGenerator;
    }

    private function __clone() {}

    public static function create(FilterName $name, FilterOptions $options = new FilterOptions, mixed $maxBytes = BinaryBitSet::DEFAULT_MAX_BYTES): self
    {
        $dimensions = FilterSizer::calculate($options);

        return new self($name, $dimensions, BinaryBitSet::create($dimensions->bitCount, $maxBytes));
    }

    /** @return list<int> */
    private function positions(mixed $value): array
    {
        return $this->generator->indexes($this->encoder->encode($value), $this->dimensions);
    }

    public function add(mixed $value): Insertion
    {
        return $this->storage->setMany($this->positions($value)) ? Insertion::Changed : Insertion::Unchanged;
    }

    public function check(mixed $value): Membership
    {
        return $this->storage->testAll($this->positions($value)) ? Membership::PossiblyPresent : Membership::DefinitelyAbsent;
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

    public function statistics(): FilterStatistics
    {
        return new FilterStatistics($this->dimensions, $this->storage->occupiedBitCount(), $this->encoder->id());
    }

    public function snapshot(): string
    {
        if (! $this->storage instanceof BinaryBitSet) {
            throw new UnsupportedCapability('Raw snapshots require local binary storage.');
        }

        return $this->storage->bytes();
    }
}
