<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Algorithms;

use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\MemoryLimitExceeded;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedCapability;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\Storage\BinaryBitSet;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;
use SunnyNath\Bloom\Core\ValueObjects\FilterInfo;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterStatistics;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterStatistics;

final class ScalableBloomFilter implements Filter
{
    public const PROFILE = 'sbf-layer-v1';

    private readonly TypedValueEncoder $encoder;

    private readonly FilterInfo $info;

    /** @var non-empty-list<array{FilterDimensions,BinaryBitSet}> */
    private array $layers;

    /** @var list<int> */
    private array $changes = [0];

    private int $bytes;

    private function __construct(FilterName $name, public readonly ScalableFilterOptions $options)
    {
        $this->encoder = new TypedValueEncoder;

        $this->info = new FilterInfo($name, $options->initial);
        $d = ScalableFilterSizer::layer($options, 0);
        $this->layers = [[$d, $this->allocate($d, $options->maxBytes)]];
        $this->bytes = $d->byteCount;
    }

    private function __clone() {}

    public function __serialize(): never
    {
        throw new UnsupportedCapability('Object serialization is unsupported. Use a scalable store.');
    }

    /** @param array<array-key,mixed> $data */
    public function __unserialize(array $data): never
    {
        throw new UnsupportedCapability('Object serialization is unsupported. Use a scalable store.');
    }

    public static function create(FilterName $name, ScalableFilterOptions $options = new ScalableFilterOptions): self
    {
        return new self($name, $options);
    }

    private function allocate(FilterDimensions $d, int $remaining): BinaryBitSet
    {
        if ($d->byteCount > min($remaining, $this->options->maxLayerBytes)) {
            throw new MemoryLimitExceeded('Insufficient bitmap budget for scalable layer.');
        }

        return BinaryBitSet::create($d->bitCount, $this->options->maxLayerBytes);
    }

    /** @internal Packed staging payload without page metadata. */
    public function bitmapBytes(): string
    {
        $data = '';
        foreach ($this->layers as [,$bits]) {
            $data .= $bits->bytes();
        }

        return $data;
    }

    public function byteCount(): int
    {
        return $this->bytes;
    }

    /** @internal
     * @return list<int> */
    public static function positions(string $frame, int $index, FilterDimensions $dimensions): array
    {
        return (new IndexedHashGenerator)->indexes("SBF\x01".pack('N', $index).$frame, $dimensions);
    }

    public function check(mixed $value): Membership
    {
        $frame = $this->encoder->encode($value);
        for ($i = count($this->layers) - 1; $i >= 0; $i--) {
            [$d,$bits] = $this->layers[$i];
            if ($bits->testAll(self::positions($frame, $i, $d))) {
                return Membership::PossiblyPresent;
            }
        }

        return Membership::DefinitelyAbsent;
    }

    public function add(mixed $value): Insertion
    {
        return $this->addWithin($value, PHP_INT_MAX);
    }

    /** @internal The owning store can further restrict growth. */
    public function addWithin(mixed $value, int $available): Insertion
    {
        $frame = $this->encoder->encode($value);
        $i = count($this->layers) - 1;
        for ($j = 0; $j < $i; $j++) {
            [$d,$bits] = $this->layers[$j];
            if ($bits->testAll(self::positions($frame, $j, $d))) {
                return Insertion::Unchanged;
            }
        }
        [$d,$bits] = $this->layers[$i];
        $mask = self::positions($frame, $i, $d);
        if ($this->changes[$i] < $d->options->capacity) {
            if (! $bits->setMany($mask)) {
                return Insertion::Unchanged;
            }
            $this->changes[$i]++;

            return Insertion::Changed;
        }
        if ($bits->testAll($mask)) {
            return Insertion::Unchanged;
        }
        if (++$i >= $this->options->maxLayers) {
            throw new MemoryLimitExceeded('Maximum scalable layer count reached.');
        }
        $next = ScalableFilterSizer::layer($this->options, $i);
        $new = $this->allocate($next, min($available, $this->options->maxBytes - $this->bytes));
        $new->setMany(self::positions($frame, $i, $next));
        $this->layers[] = [$next, $new];
        $this->changes[] = 1;
        $this->bytes += $next->byteCount;

        return Insertion::Changed;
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

    public function statistics(): ScalableFilterStatistics
    {
        $layers = [];
        foreach ($this->layers as [$d,$bits]) {
            $layers[] = new FilterStatistics($d, $bits->occupiedBitCount(), $this->encoder->id());
        }

        return new ScalableFilterStatistics($this->options, $layers, $this->changes);
    }
}
