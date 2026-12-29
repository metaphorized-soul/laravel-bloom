<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterStatistics;

final class StandardBloomFilterTest extends TestCase
{
    public function test_local_instances(): void
    {
        $name = new FilterName('demo');
        $f = StandardBloomFilter::create($name);
        $other = StandardBloomFilter::create($name);
        self::assertSame($name, $f->info()->name);
        self::assertSame([], $f->info()->capabilities);
        self::assertSame(100000, $f->info()->options->capacity);
        $initial = $f->statistics();
        self::assertSame(179722, strlen($f->snapshot()));
        foreach ([1, '1', '', "\0a", "\xff", '東京', -10, PHP_INT_MIN, PHP_INT_MAX] as $value) {
            self::assertSame(Membership::DefinitelyAbsent, $other->check($value));
        }
        self::assertSame(Insertion::Changed, $f->add(1));
        self::assertSame(Insertion::Unchanged, $f->add(1));
        self::assertTrue($f->mightContain(1));
        self::assertFalse($other->mightContain(1));
        self::assertSame(0, $initial->occupiedBitCount);
        self::assertSame(10, $f->statistics()->occupiedBitCount);
        self::assertSame(0.0, $initial->conditionalErrorRate);
    }

    public function test_medium_insertions(): void
    {
        $f = StandardBloomFilter::create(new FilterName('users'), new FilterOptions(['capacity' => 1000]));
        for ($i = 0; $i < 1500; $i++) {
            $f->add($i);
        }
        for ($i = 0; $i < 1500; $i++) {
            self::assertSame(Membership::PossiblyPresent, $f->check($i));
        }
        self::assertSame(1000, $f->statistics()->dimensions->options->capacity);
    }

    public function test_saturation_and_false_positive(): void
    {
        $f = StandardBloomFilter::create(new FilterName('tiny'), new FilterOptions(['capacity' => 1, 'error_rate' => 0.9]), 1);
        self::assertSame(2, $f->statistics()->dimensions->bitCount);
        for ($i = 0; $i < 32; $i++) {
            $f->add($i);
        }
        self::assertSame(1.0, $f->statistics()->occupancy);
        self::assertSame(1.0, $f->statistics()->conditionalErrorRate);
        self::assertTrue($f->mightContain('never inserted'));
        self::assertSame(Insertion::Unchanged, $f->add('never inserted'));
    }

    public function test_batches(): void
    {
        $f = StandardBloomFilter::create(new FilterName('batch'));
        $other = StandardBloomFilter::create(new FilterName('batch'));
        $values = [1, '1', 1, "\0\xff", '', -5, '東京'];
        $generator = static function () use ($values): \Generator {
            foreach ($values as $v) {
                yield 9 => $v;
            }
        };
        self::assertSame([], $f->addMany([]));
        self::assertSame([], $f->checkMany([]));
        self::assertSame([], $f->mightContainMany([]));
        self::assertSame(array_map($other->add(...), $values), $f->addMany($generator()));
        self::assertSame($other->snapshot(), $f->snapshot());
        self::assertSame(array_fill(0, 7, Membership::PossiblyPresent), $f->checkMany($generator()));
        self::assertSame([true, true], $f->mightContainMany(new \ArrayIterator([99 => 1, 2 => '1'])));
    }

    public function test_partial_batch(): void
    {
        $f = StandardBloomFilter::create(new FilterName('batch'));
        $g = static function () use ($f): \Generator {
            yield 'first';
            self::assertTrue($f->mightContain('first'));
            yield null;
            self::fail('Continued after invalid input');
        };
        try {
            $f->addMany($g());
            self::fail('Expected encoder error');
        } catch (\InvalidArgumentException) {
            self::assertTrue($f->mightContain('first'));
        }
        $bytes = $f->snapshot();
        foreach ([fn () => $f->check(false), fn () => $f->mightContain(1.5), fn () => $f->add([])] as $try) {
            try {
                $try();
                self::fail('Invalid value accepted');
            } catch (\InvalidArgumentException) {
                self::assertSame($bytes, $f->snapshot());
            }
        }
        $failure = new \RuntimeException('iterator failed');
        $broken = static function () use ($failure): \Generator {
            yield 'next';
            throw $failure;
        };
        try {
            $f->addMany($broken());
            self::fail('Iterator failure swallowed');
        } catch (\RuntimeException $e) {
            self::assertSame($failure, $e);
            self::assertTrue($f->mightContain('next'));
        }
    }

    public function test_budget(): void
    {
        $this->expectException(InvalidConfiguration::class);
        StandardBloomFilter::create(new FilterName('budget'), maxBytes: 1);
    }

    public function test_probability_boundaries(): void
    {
        $d = new FilterDimensions(new FilterOptions(['capacity' => 1, 'error_rate' => 0.9]), 8, 3);
        foreach ([0 => 0, 2 => 0, 3 => 1 / 56, 5 => 10 / 56, 8 => 1] as $count => $expected) {
            $s = new FilterStatistics($d, $count, 'typed-v1');
            self::assertEqualsWithDelta($expected, $s->conditionalErrorRate, 1e-15);
            self::assertSame($count / 8.0, $s->occupancy);
        }
        $wide = new FilterDimensions(new FilterOptions, FilterDimensions::MAX_BITS, 64);
        self::assertSame(0.0, (new FilterStatistics($wide, 64, 'typed-v1'))->conditionalErrorRate);
        foreach ([-1, 9, '1', 1.5, true, null] as $bad) {
            try {
                new FilterStatistics($d, $bad, 'typed-v1');
                self::fail('Invalid occupancy');
            } catch (InvalidConfiguration $error) {
                self::assertStringContainsString('Occupied', $error->getMessage());
            }
        }
    }
}
