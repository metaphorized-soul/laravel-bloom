<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\Exceptions\MemoryLimitExceeded;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedCapability;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryFilter;
use SunnyNath\Bloom\Drivers\Memory\MemoryGeneration;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;
use SunnyNath\Bloom\Drivers\Memory\MemoryStoreOptions;

final class MemoryStoreTest extends TestCase
{
    /** @param class-string<\Throwable> $type */
    private function rejects(string $type, \Closure $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            self::assertInstanceOf($type, $e);

            return;
        }
        self::fail('Expected '.$type);
    }

    private function stale(MemoryFilter $f): void
    {
        foreach ([fn () => $f->add(1), fn () => $f->check(1), fn () => $f->mightContain(1), fn () => $f->info(), fn () => $f->statistics(), fn () => $f->addMany([]), fn () => $f->checkMany([]), fn () => $f->mightContainMany([]), fn () => $f->addMany([1])] as $call) {
            $this->rejects(StaleFilterHandle::class, $call);
        }
    }

    public function test_registry(): void
    {
        $s = new MemoryStore;
        self::assertSame([], $s->names());
        $names = ['users', 'Users', 'USERS', '0', '1', '01', '001', '123', 'users_2026', 'users-2026', str_repeat('x', 64)];
        foreach ($names as $i => $value) {
            $n = new FilterName($value);
            self::assertFalse($s->exists($n));
            $s->create($n)->add($i);
            self::assertTrue($s->exists($n));
            self::assertSame($value, $s->open($n)->info()->name->value);
        }
        $snapshot = $s->names();
        $s->delete(new FilterName('0'));
        self::assertSame($names, array_map(fn (FilterName $n) => $n->value, $snapshot));
        self::assertSame(array_values(array_diff($names, ['0'])), array_map(fn (FilterName $n) => $n->value, $s->names()));
    }

    public function test_generations(): void
    {
        $s = new MemoryStore;
        $n = new FilterName('users');
        $o = new FilterOptions(['capacity' => 10]);
        $first = $s->create($n, $o);
        $first->add(7);
        $other = $s->open($n);
        $before = $first->statistics();
        $s->clear($n);
        $this->stale($first);
        $this->stale($other);
        self::assertSame($o, $s->open($n)->info()->options);
        self::assertEquals($before->dimensions, $s->open($n)->statistics()->dimensions);
        self::assertFalse($s->open($n)->mightContain(7));
        for ($i = 0; $i < 12; $i++) {
            $s->clear($n);
            $s->clear($n);
            $old = $s->open($n);
            $s->rebuild($n, [$i, $i]);
            $this->stale($old);
            $old = $s->open($n);
            self::assertTrue($old->mightContain($i));
            $s->rebuild($n, []);
            self::assertSame(0, $s->open($n)->statistics()->occupiedBitCount);
            $s->delete($n);
            $s->create($n, $o);
            $this->stale($old);
        }
        $deleted = $s->open($n);
        $s->delete($n);
        $this->stale($deleted);
        $s->create($n);
        $this->stale($deleted);
        $this->stale($first);
        self::assertSame(0, $s->open($n)->statistics()->occupiedBitCount);
    }

    public function test_failed_rebuild(): void
    {
        $s = new MemoryStore;
        $n = new FilterName('users');
        $old = $s->create($n);
        $old->add('live');
        $stats = $old->statistics();
        $bad = static function (int $count): \Generator {
            for ($i = 0; $i < $count; $i++) {
                yield $i;
            }
            throw new \DomainException('source failed');
        };
        foreach ([0, 3, 5] as $count) {
            $this->rejects(\DomainException::class, fn () => $s->rebuild($n, $bad($count)));
            $this->rejects(\InvalidArgumentException::class, fn () => $s->rebuild($n, [1, null]));
            self::assertSame(0, $s->reservedBytes());
            self::assertEquals($stats, $old->statistics());
            self::assertTrue($old->mightContain('live'));
        }
        $old->add('accepted');
        self::assertTrue($old->mightContain('accepted'));
    }

    public function test_callbacks(): void
    {
        $s = new MemoryStore;
        $n = new FilterName('users');
        $a = $s->create($n);
        $a->add('original');
        $b = $s->create(new FilterName('other'));
        $source = function () use ($a, $b, $n, $s): \Generator {
            yield 'replacement';
            self::assertTrue($s->open($n)->mightContain('original'));
            self::assertSame(179722, $s->reservedBytes());
            foreach ([fn () => $a->add('discard'), fn () => $s->open($n)->addMany([]), fn () => $s->clear($n), fn () => $s->delete($n), fn () => $s->rebuild($n, [])] as $call) {
                $this->rejects(LifecycleConflict::class, $call);
            }
            $b->add('allowed');
            yield 'done';
        };
        $s->rebuild($n, $source());
        $this->stale($a);
        self::assertTrue($b->mightContain('allowed'));
        $current = $s->open($n);
        self::assertSame([true, true], $current->mightContainMany(['replacement', 'done']));
        $conflict = static function () use ($current): \Generator {
            yield 3;
            $current->add(4);
        };
        $this->rejects(LifecycleConflict::class, fn () => $s->rebuild($n, $conflict()));
        self::assertSame(0, $s->reservedBytes());
        $current->add(5);
        self::assertTrue($current->mightContain(5));
    }

    public function test_batch_generation_changes(): void
    {
        foreach (['addMany', 'checkMany', 'mightContainMany'] as $method) {
            foreach (['clear', 'delete', 'rebuild'] as $change) {
                $s = new MemoryStore;
                $n = new FilterName('batch');
                $f = $s->create($n);
                $source = static function () use ($s, $n, $change): \Generator {
                    yield 'first';
                    match ($change) {
                        'clear' => $s->clear($n),'delete' => $s->delete($n),'rebuild' => $s->rebuild($n, [])
                    };
                    if ($change !== 'rebuild') {
                        yield 'second';
                    }
                };
                $this->rejects(StaleFilterHandle::class, fn () => $f->$method($source()));
                if ($s->exists($n)) {
                    self::assertSame(0, $s->open($n)->statistics()->occupiedBitCount);
                }
            }
        }
    }

    public function test_fiber_reservation(): void
    {
        $s = new MemoryStore(new MemoryStoreOptions(2, 4, 3));
        $n = new FilterName('tiny');
        $o = new FilterOptions(['capacity' => 1]);
        $f = $s->create($n, $o);
        $f->add(1);
        $source = static function (): \Generator {
            yield 3;
            \Fiber::suspend();
            yield 4;
        };
        $fiber = new \Fiber(fn () => $s->rebuild($n, $source()));
        $fiber->start();
        self::assertSame(2, $s->reservedBytes());
        self::assertTrue($f->mightContain(1));
        $this->rejects(LifecycleConflict::class, fn () => $f->add(7));
        $this->rejects(MemoryLimitExceeded::class, fn () => $s->create(new FilterName('other'), $o));
        $fiber->resume();
        self::assertSame(0, $s->reservedBytes());
        self::assertSame([true, true], $s->open($n)->mightContainMany([3, 4]));
        $this->stale($f);
    }

    public function test_bad_limits(): void
    {
        foreach ([false, 0, -1, 1.0, '2', null, [], PHP_INT_MAX + 1] as $value) {
            $this->rejects(InvalidConfiguration::class, fn () => new MemoryStoreOptions(maxFilterBytes: $value));
            $this->rejects(InvalidConfiguration::class, fn () => new MemoryStoreOptions(maxStoreBytes: $value));
            $this->rejects(InvalidConfiguration::class, fn () => new MemoryStoreOptions(maxFilters: $value));
        }
    }

    public function test_budget_edges(): void
    {
        $n = new FilterName('a');
        $b = new FilterName('b');
        $o = new FilterOptions(['capacity' => 1]);
        foreach ([new MemoryStoreOptions(1, 2), new MemoryStoreOptions(2, 1)] as $limits) {
            $s = new MemoryStore($limits);
            for ($i = 0; $i < 5; $i++) {
                $this->rejects(MemoryLimitExceeded::class, fn () => $s->create($n, $o));
                self::assertSame([0, 0, 0], [$s->count(), $s->activeBytes(), $s->reservedBytes()]);
            }
        }
        $s = new MemoryStore(new MemoryStoreOptions(2, 3));
        $f = $s->create($n, $o);
        $f->add(1);
        $this->rejects(MemoryLimitExceeded::class, fn () => $s->clear($n));
        $this->rejects(MemoryLimitExceeded::class, fn () => $s->rebuild($n, [2]));
        $this->rejects(MemoryLimitExceeded::class, fn () => $s->create($b, $o));
        self::assertTrue($f->mightContain(1));
        self::assertSame(0, $s->reservedBytes());
        $s->delete($n);
        $s->create($b, $o);
        self::assertSame(2, $s->activeBytes());
        $s = new MemoryStore(new MemoryStoreOptions(PHP_INT_MAX, PHP_INT_MAX, 1));
        $s->create($n, $o);
        $this->rejects(MemoryLimitExceeded::class, fn () => $s->create($b, $o));
        $s->clear($n);
        $s->delete($n);
        $s->create($b, $o);
        self::assertSame(1, $s->count());
    }

    public function test_retired_payloads_are_released(): void
    {
        $s = new MemoryStore;
        $n = new FilterName('history');
        $held = $s->create($n);
        $property = new \ReflectionProperty(MemoryFilter::class, 'generation');
        $reference = $property->getValue($held);
        self::assertInstanceOf(\WeakReference::class, $reference);
        $generation = $reference->get();
        self::assertInstanceOf(MemoryGeneration::class, $generation);
        $engine = $generation->engine;
        self::assertNotNull($engine);
        $weak = \WeakReference::create($engine);
        unset($engine);
        $s->clear($n);
        self::assertNull($weak->get());
        $this->stale($held);
    }

    public function test_unsupported_creation_leaves_no_entry(): void
    {
        $s = new MemoryStore;
        $n = new FilterName('bad');
        $this->rejects(InvalidConfiguration::class, fn () => $s->getOrCreate($n, new FilterOptions(['error_rate' => 1e-10])));
        self::assertSame([[], 0, 0], [$s->names(), $s->activeBytes(), $s->reservedBytes()]);
        $s->create($n);
        self::assertTrue($s->exists($n));
    }

    public function test_lifetimes(): void
    {
        $s = new MemoryStore;
        $n = new FilterName('scope');
        $f = $s->create($n);
        foreach ([$s, $f] as $object) {
            $this->rejects(\Error::class, fn () => clone $object);
            $this->rejects(UnsupportedCapability::class, fn () => serialize($object));
        }
        unset($object);
        $handles = [];
        for ($i = 0; $i < 200; $i++) {
            $handles[] = $s->open($n);
        }
        self::assertSame(179722, $s->activeBytes());
        $weak = \WeakReference::create($s);
        unset($s);
        self::assertNull($weak->get());
        $this->stale($f);
        $this->stale($handles[199]);
    }
}
