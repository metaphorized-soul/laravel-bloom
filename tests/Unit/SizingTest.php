<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SunnyNath\Bloom\Core\Algorithms\FilterSizer;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

final class SizingTest extends TestCase
{
    public function test_default_and_load_curve(): void
    {
        $d = FilterSizer::calculate(new FilterOptions);
        self::assertSame(1437769, $d->bitCount);
        self::assertSame(179722, $d->byteCount);
        self::assertSame(10, $d->hashCount);
        self::assertTrue((new \ReflectionClass($d))->isReadOnly());
        self::assertSame(0.0, $d->estimate(0));
        self::assertSame($d->estimatedErrorRate, $d->estimate(100000));
        $previous = 0.0;
        foreach ([1, 50000, 100000, 200000, PHP_INT_MAX] as $n) {
            $p = $d->estimate($n);
            self::assertTrue(is_finite($p) && $p >= $previous && $p <= 1);
            $previous = $p;
        }
        self::assertSame(1.0, $previous);
        $this->expectException(InvalidConfiguration::class);
        $d->estimate(-1);
    }

    public function test_boundaries(): void
    {
        foreach ([2, 7, 8, 9, FilterDimensions::MAX_BITS] as $bits) {
            $d = new FilterDimensions(new FilterOptions(['capacity' => 1, 'error_rate' => 0.9]), $bits, 1);
            self::assertSame((int) ceil($bits / 8), $d->byteCount);
            self::assertGreaterThan(0, $d->estimate(1));
        }
        $d = new FilterDimensions(new FilterOptions, FilterDimensions::MAX_BITS, 64);
        self::assertSame(0.0, $d->estimate(1));
    }

    public function test_parameter_grid(): void
    {
        foreach ([1, 10, 100000, 1000000, 10000000] as $capacity) {
            foreach ([0.1, 0.01, 0.001, 0.0001, 1e-9, 0.9999999999999999] as $p) {
                $o = new FilterOptions(['capacity' => $capacity, 'error_rate' => $p]);
                $d = FilterSizer::calculate($o);
                self::assertEquals($d, FilterSizer::calculate($o));
                self::assertTrue($d->hashCount >= 1 && $d->hashCount <= min(64, $d->bitCount));
                self::assertLessThanOrEqual($p * (1 + 1e-12), $d->estimatedErrorRate);
            }
        }
    }

    /** @return iterable<array{int,int}> */
    public static function invalid(): iterable
    {
        yield [0, 1];
        yield [-1, 1];
        yield [7, 0];
        yield [1, 2];
        yield [100, 65];
        yield [PHP_INT_MAX, 1];
        yield [8, 1];
    }

    #[DataProvider('invalid')]
    public function test_invalid_dimensions(int $m, int $k): void
    {
        $this->expectException(InvalidConfiguration::class);
        new FilterDimensions(new FilterOptions, $m, $k);
    }

    /** @return iterable<array{int,float}> */
    public static function excessive(): iterable
    {
        yield [PHP_INT_MAX, 0.99];
        yield [FilterDimensions::MAX_BITS, 0.001];
        yield [100000000, 5e-324];
        yield [1, 1e-30];
        yield [1, 1e-50];
        yield [1, 9.99999999e-10];
    }

    #[DataProvider('excessive')]
    public function test_limits(int $capacity, float $rate): void
    {
        $this->expectException(InvalidConfiguration::class);
        FilterSizer::calculate(new FilterOptions(['capacity' => $capacity, 'error_rate' => $rate]));
    }

    public function test_finite_limits(): void
    {
        $o = new FilterOptions(['capacity' => 1]);
        $d = FilterSizer::calculate($o);
        self::assertEqualsWithDelta(1 / 1716, $d->estimate(1), 1e-17);
        self::assertEqualsWithDelta((1 - (7 / 13) ** 2) ** 6, $d->estimate(2), 1e-15);
        $this->expectException(InvalidConfiguration::class);
        new FilterDimensions(new FilterOptions(['capacity' => 10]), 144, 10);
    }

    public function test_manual_profile_floor(): void
    {
        $this->expectException(InvalidConfiguration::class);
        new FilterDimensions(new FilterOptions(['capacity' => 1, 'error_rate' => 1e-30]), 10000, 64);
    }
}
