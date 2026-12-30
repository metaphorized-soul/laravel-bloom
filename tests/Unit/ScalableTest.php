<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SunnyNath\Bloom\Core\Algorithms\ScalableBloomFilter;
use SunnyNath\Bloom\Core\Algorithms\ScalableFilterSizer;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Exceptions\FilterAlreadyExists;
use SunnyNath\Bloom\Core\Exceptions\IncompatibleConfiguration;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\Exceptions\MemoryLimitExceeded;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;
use SunnyNath\Bloom\Drivers\Memory\MemoryStoreOptions;

final class ScalableTest extends TestCase
{
    /** @param class-string<\Throwable> $expected */
    private function rejects(string $expected, callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            self::assertInstanceOf($expected, $e);

            return;
        }
        self::fail('Expected '.$expected);
    }

    public function test_saturation(): void
    {
        $f = ScalableBloomFilter::create(new FilterName('tiny'), new ScalableFilterOptions(['capacity' => 2, 'error_rate' => 0.9, 'tightening_ratio' => 0.1]));
        self::assertFalse($f->statistics()->saturated);
        self::assertSame([Insertion::Changed, Insertion::Changed], $f->addMany([0, 3]));
        self::assertTrue($f->statistics()->saturated);
        self::assertSame(2, $f->statistics()->bits);
        self::assertSame(Insertion::Unchanged, $f->add('anything'));
        self::assertTrue($f->mightContain('another'));
        self::assertCount(1, $f->statistics()->layers);
    }

    public function test_validation(): void
    {
        foreach ([['capacity' => 0], ['capacity' => -1], ['capacity' => '1'], ['capacity' => PHP_INT_MAX], ['growth_factor' => 1], ['growth_factor' => 2.0], ['max_layers' => 65], ['max_layers' => false], ['max_layers' => 0], ['max_bytes' => 0], ['max_layer_bytes' => -1], ['unknown' => 1], ['error_rate' => 1e-300], ['tightening_ratio' => 1e-300, 'capacity' => 0]] as $bad) {
            $this->rejects(InvalidConfiguration::class, fn () => new ScalableFilterOptions($bad));
        }
        foreach (['error_rate', 'tightening_ratio'] as $key) {
            foreach ([0, 0., 1., '0.1', INF, -INF, NAN, null] as $badValue) {
                $this->rejects(InvalidConfiguration::class, fn () => new ScalableFilterOptions([$key => $badValue]));
            }
        }
        foreach ([-1, 32, '2', 19] as $i) {
            $this->rejects(InvalidConfiguration::class, fn () => ScalableFilterSizer::layer(new ScalableFilterOptions, $i));
        }
        foreach ([['growth_factor' => PHP_INT_MAX], ['tightening_ratio' => 1e-300], ['capacity' => 140737488355327]] as $badPlan) {
            $this->rejects(InvalidConfiguration::class, fn () => ScalableFilterSizer::layer(new ScalableFilterOptions($badPlan), 1));
        }
        $this->rejects(MemoryLimitExceeded::class, fn () => ScalableBloomFilter::create(new FilterName('a'), new ScalableFilterOptions(['max_bytes' => 1])));
    }

    public function test_growth(): void
    {
        $n = new FilterName('a');
        foreach ([['max_layers' => 1], ['max_bytes' => 3], ['max_layer_bytes' => 3]] as $limit) {
            $f = ScalableBloomFilter::create($n, new ScalableFilterOptions(['capacity' => 1] + $limit));
            self::assertSame(Insertion::Changed, $f->add(1));
            $initial = $f->statistics();
            for ($i = 0; $i < 100; $i++) {
                self::assertSame(Insertion::Unchanged, $f->add(1));
            }
            for ($i = 0; $i < 3; $i++) {
                $this->rejects(MemoryLimitExceeded::class, fn () => $f->add(2));
            }
            self::assertEquals($initial, $f->statistics());
            self::assertTrue($f->mightContain(1));
        }
        $f = ScalableBloomFilter::create($n, new ScalableFilterOptions(['capacity' => 1]));
        self::assertSame([], $f->addMany((static function (): \Generator {
            yield from [];
        })()));
        self::assertSame([Insertion::Changed, Insertion::Unchanged, Insertion::Changed], $f->addMany([1, 1, '1']));
        $this->rejects(\InvalidArgumentException::class, fn () => $f->addMany([3, null]));
        $this->rejects(\RuntimeException::class, fn () => $f->addMany((static function (): \Generator {
            yield 4;
            throw new \RuntimeException;
        })()));
        self::assertSame([true, true, true, true], $f->mightContainMany([1, '1', 3, 4]));
        self::assertSame([1, 2, 1], $f->statistics()->changes);
    }

    public function test_lifecycle(): void
    {
        $s = new MemoryStore;
        $n = new FilterName('layers');
        $options = new ScalableFilterOptions(['capacity' => 1]);
        $a = $s->createScalable($n, $options);
        $b = $s->open($n);
        $this->rejects(IncompatibleConfiguration::class, fn () => $s->getOrCreate($n));
        $this->rejects(FilterAlreadyExists::class, fn () => $s->create($n));
        $a->addMany(range(1, 40));
        self::assertSame($s->activeBytes(), $b->scalableStatistics()?->bytes);
        $old = $s->activeBytes();
        $values = (function () use ($s, $a): \Generator {
            yield from range(1, 20);
            self::assertGreaterThan(2, $s->reservedBytes());
            $this->rejects(LifecycleConflict::class, fn () => $a->add(99));
            throw new \RuntimeException;
        })();
        $this->rejects(\RuntimeException::class, fn () => $s->rebuild($n, $values));
        self::assertSame(0, $s->reservedBytes());
        self::assertSame($old, $s->activeBytes());
        self::assertTrue($b->mightContain(40));
        $s->rebuild($n, range(50, 80));
        $this->rejects(StaleFilterHandle::class, fn () => $s->deleteIfCurrent($b));
        $c = $s->open($n);
        self::assertSame($options, $c->scalableStatistics()?->options);
        self::assertTrue($c->mightContain(80));
        $this->rejects(StaleFilterHandle::class, fn () => (new MemoryStore)->clearIfCurrent($c));
        $s->clearIfCurrent($c);
        $this->rejects(StaleFilterHandle::class, fn () => $c->add(1));
        self::assertSame(0, $s->open($n)->scalableStatistics()?->activeLayer);
        $s->deleteIfCurrent($s->open($n));
        self::assertSame(0, $s->activeBytes());
        $s->create($n);
        $this->rejects(StaleFilterHandle::class, fn () => $s->clearIfCurrent($c));
        $this->rejects(FilterAlreadyExists::class, fn () => $s->createScalable($n));
    }

    public function test_competing_budgets(): void
    {
        $o = new ScalableFilterOptions(['capacity' => 1]);
        $bytes = ScalableFilterSizer::layer($o, 0)->byteCount + ScalableFilterSizer::layer($o, 1)->byteCount;
        $s = new MemoryStore(new MemoryStoreOptions($bytes, $bytes));
        $a = $s->createScalable(new FilterName('a'), $o);
        $b = $s->createScalable(new FilterName('b'), $o);
        $a->add(1);
        $this->rejects(MemoryLimitExceeded::class, fn () => $a->add(2));
        $s->deleteIfCurrent($b);
        $a->add(2);
        self::assertSame($bytes, $s->activeBytes());
        $a->add(3);
        $this->rejects(MemoryLimitExceeded::class, fn () => $a->add(4));
        self::assertSame(0, $s->reservedBytes());
        self::assertTrue($a->mightContain(2));
    }
}
