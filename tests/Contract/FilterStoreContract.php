<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Contract;

use PHPUnit\Framework\TestCase;
use SunnyNath\Bloom\Core\Contracts\FilterStore;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\FilterAlreadyExists;
use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\IncompatibleConfiguration;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

abstract class FilterStoreContract extends TestCase
{
    abstract protected function store(): FilterStore;

    public function test_sharing_and_scopes(): void
    {
        $a = $this->store();
        $b = $this->store();
        $name = new FilterName('users');
        $first = $a->create($name);
        $second = $a->open(new FilterName('users'));
        self::assertSame(Membership::DefinitelyAbsent, $second->check('x'));
        self::assertSame(Insertion::Changed, $first->add('x'));
        self::assertSame(Membership::PossiblyPresent, $second->check('x'));
        self::assertSame(Insertion::Unchanged, $second->add('x'));
        self::assertFalse($a->create(new FilterName('Users'))->mightContain('x'));
        self::assertFalse($b->create($name)->mightContain('x'));
        self::assertSame($first->info()->capabilities, $second->info()->capabilities);
    }

    public function test_conditional_lifecycle(): void
    {
        $s = $this->store();
        GenerationCases::run($s, $this->store());
        $this->expectException(FilterNotFound::class);
        $s->open(new FilterName('generationCases'));
    }

    public function test_missing(): void
    {
        $s = $this->store();
        $this->expectException(FilterNotFound::class);
        $s->open(new FilterName('missing'));
    }

    public function test_duplicate(): void
    {
        $s = $this->store();
        $n = new FilterName('users');
        $s->create($n);
        $this->expectException(FilterAlreadyExists::class);
        $s->create($n);
    }

    public function test_compatibility(): void
    {
        $s = $this->store();
        $n = new FilterName('users');
        $first = $s->getOrCreate($n, new FilterOptions(['capacity' => 1]));
        $first->add(7);
        self::assertTrue($s->getOrCreate($n, new FilterOptions(['capacity' => 1]))->mightContain(7));
        foreach ([['capacity' => 2], ['capacity' => 1, 'error_rate' => 0.00101]] as $options) {
            try {
                $s->getOrCreate($n, new FilterOptions($options));
                self::fail('Incompatible options accepted');
            } catch (IncompatibleConfiguration) {
                self::assertTrue($first->mightContain(7));
            }
        }
    }

    public function test_typed_retention_across_handles(): void
    {
        $store = $this->store();
        $name = new FilterName('typed');
        $filter = $store->create($name);
        $values = ['', ' ', '🌱', "\x80\xff", "a\0b", '001', 0, '0', 1, '1', PHP_INT_MIN, PHP_INT_MAX];
        self::assertCount(count($values), $filter->addMany($values));
        $other = $store->open($name);
        self::assertSame(array_fill(0, count($values), Membership::PossiblyPresent), $other->checkMany($values));
        self::assertSame(array_fill(0, count($values), Insertion::Unchanged), $other->addMany($values));
    }

    public function test_ordered_batches(): void
    {
        $s = $this->store();
        $n = new FilterName('batch');
        $f = $s->create($n);
        self::assertSame([], $f->addMany([]));
        self::assertSame([], $f->checkMany([]));
        self::assertSame([], $f->mightContainMany([]));
        $values = static function (): \Generator {
            yield 7 => 1;
            yield 7 => 1;
            yield 2 => 'two';
        };
        $results = $f->addMany($values());
        self::assertSame([0, 1, 2], array_keys($results));
        self::assertSame(Insertion::Changed, $results[0]);
        self::assertSame(Insertion::Unchanged, $results[1]);
        self::assertSame(array_fill(0, 3, Membership::PossiblyPresent), $s->open($n)->checkMany($values()));
        self::assertSame([true, true, true], $f->mightContainMany($values()));
        $f->addMany(range(1, 200));
        foreach (range(1, 200) as $i) {
            self::assertTrue($f->mightContain($i));
        }
        try {
            $f->addMany(['ok', null]);
            self::fail('Invalid input accepted');
        } catch (\InvalidArgumentException) {
            self::assertTrue($f->mightContain('ok'));
        }
    }
}
