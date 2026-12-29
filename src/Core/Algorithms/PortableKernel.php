<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Algorithms;

use SunnyNath\Bloom\Core\Contracts\BitStorage;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;

/** @internal Single-item operations on already validated portable storage. */
final readonly class PortableKernel
{
    private TypedValueEncoder $encoder;

    private IndexedHashGenerator $generator;

    public function __construct(private FilterDimensions $dimensions, private BitStorage $storage)
    {
        if ($storage->bitCount() !== $dimensions->bitCount) {
            throw new InvalidConfiguration('Storage length must match the usable bit count.');
        }
        $this->encoder = new TypedValueEncoder;
        $this->generator = new IndexedHashGenerator;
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
}
