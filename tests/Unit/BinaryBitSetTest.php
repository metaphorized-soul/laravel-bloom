<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Storage\BinaryBitSet;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;

final class BinaryBitSetTest extends TestCase
{
    /** @return iterable<array{int,list<int>,string}> */
    public static function layouts(): iterable
    {
        yield [1, [0], '80'];
        yield [8, [], '00'];
        yield [8, [0], '80'];
        yield [8, [1], '40'];
        yield [8, [7], '01'];
        yield [8, [0, 2, 7], 'a1'];
        yield [8, range(0, 7), 'ff'];
        yield [16, [0, 7, 8, 15], '8181'];
        yield [9, [0, 8], '8080'];
        yield [13, [0, 7, 8, 12], '8188'];
        yield [13, range(0, 12), 'fff8'];
        yield [17, [8, 9, 15, 16], '00c180'];
    }

    /** @param list<int> $positions */
    #[DataProvider('layouts')]
    public function test_layout(int $bits, array $positions, string $hex): void
    {
        $set = BinaryBitSet::create($bits);
        self::assertSame(str_repeat("\0", $set->byteCount()), $set->bytes());
        self::assertSame($bits, $set->bitCount());
        self::assertSame($positions !== [], $set->setMany([...$positions, ...$positions]));
        self::assertFalse($set->setMany($positions));
        self::assertSame($hex, bin2hex($set->bytes()));
        $restored = BinaryBitSet::fromBytes($bits, $set->bytes());
        foreach ([$set, $restored] as $copy) {
            self::assertSame(count($positions), $copy->occupiedBitCount());
            self::assertTrue($copy->testAll($positions));
            for ($i = 0; $i < $bits; $i++) {
                self::assertSame(in_array($i, $positions, true), $copy->test($i));
            }
        }
    }

    public function test_restore_across_histogram_chunks(): void
    {
        $payload = str_repeat("\xff", 65536)."\x80";
        $set = BinaryBitSet::fromBytes(524289, $payload);
        self::assertSame(524289, $set->occupiedBitCount());
        self::assertSame($payload, $set->bytes());
    }

    public function test_snapshots_and_isolation(): void
    {
        $a = BinaryBitSet::create(9, 2);
        $b = BinaryBitSet::create(9);
        self::assertTrue($a->set(0));
        self::assertFalse($a->set(0));
        $snapshot = $a->bytes();
        $c = BinaryBitSet::fromBytes(9, $snapshot, 2);
        $snapshot[0] = "\xff";
        $a->set(8);
        self::assertSame('8080', bin2hex($a->bytes()));
        self::assertSame('8000', bin2hex($c->bytes()));
        self::assertSame(0, $b->occupiedBitCount());
    }

    public function test_reference_model(): void
    {
        foreach ([1, 7, 8, 9, 16, 17, 127, 257] as $bits) {
            $set = BinaryBitSet::create($bits);
            $model = array_fill(0, $bits, false);
            for ($step = 0; $step < 100; $step++) {
                $positions = [($step * 17 + 3) % $bits, ($step * 31) % $bits, $bits - 1];
                $changed = false;
                foreach ($positions as $pos) {
                    $changed = $changed || ! $model[$pos];
                    $model[$pos] = true;
                }
                self::assertSame($changed, $set->setMany($positions));
                self::assertSame(count(array_filter($model)), $set->occupiedBitCount());
                if ($step % 11 === 0) {
                    $binary = '';
                    foreach ($model as $i => $flag) {
                        self::assertSame($flag, $set->test($i));
                        $binary .= $flag ? '1' : '0';
                    }
                    $expected = '';
                    foreach (str_split($binary, 8) as $chunk) {
                        $expected .= chr((int) bindec(str_pad($chunk, 8, '0')));
                    }
                    self::assertSame($expected, $set->bytes());
                }
            }
        }
    }

    /** @return iterable<array{mixed}> */
    public static function badPositions(): iterable
    {
        foreach ([-1, 9, 10, PHP_INT_MAX, '1', 1.0, true, false, null, [], new \stdClass] as $bad) {
            yield [$bad];
        }
    }

    #[DataProvider('badPositions')]
    public function test_rejection_before_mutation(mixed $bad): void
    {
        $set = BinaryBitSet::create(9);
        foreach ([fn () => $set->test($bad), fn () => $set->set($bad), fn () => $set->testAll([1, $bad]), fn () => $set->setMany([0, 8, $bad])] as $try) {
            try {
                $try();
                self::fail('Position accepted');
            } catch (InvalidConfiguration) {
                self::assertSame(0, $set->occupiedBitCount());
                self::assertSame("\0\0", $set->bytes());
            }
        }
    }

    public function test_bulk_limit(): void
    {
        $set = BinaryBitSet::create(65);
        self::assertTrue($set->setMany(range(0, 63)));
        try {
            $set->setMany(range(64, 0));
            self::fail('Oversized operation accepted');
        } catch (InvalidConfiguration) {
            self::assertFalse($set->test(64));
        }
    }

    /** @return iterable<array{mixed,mixed}> */
    public static function badSizes(): iterable
    {
        foreach ([0, -1, '1', true, null, 1.5, PHP_INT_MAX, FilterDimensions::MAX_BITS, FilterDimensions::MAX_BITS + 1] as $bits) {
            yield [$bits, 1024];
        }
        foreach ([0, -1, 1, '2', 2.5, null, true] as $limit) {
            yield [9, $limit];
        }
    }

    #[DataProvider('badSizes')]
    public function test_size_and_budget(mixed $bits, mixed $limit): void
    {
        $this->expectException(InvalidConfiguration::class);
        BinaryBitSet::create($bits, $limit);
    }

    /** @return iterable<array{mixed,mixed,int}> */
    public static function badImports(): iterable
    {
        yield [9, "\x80", 2];
        yield [9, "\0\0\0", 3];
        yield [9, "\x80\x81", 2];
        yield [13, "\xff\xff", 2];
        yield [9, "\0\0", 1];
        yield [0, '', 1];
        yield [8, 1, 1];
        yield ['8', 'a', 1];
    }

    #[DataProvider('badImports')]
    public function test_import_rejection(mixed $bits, mixed $payload, int $limit): void
    {
        $this->expectException(InvalidConfiguration::class);
        BinaryBitSet::fromBytes($bits, $payload, $limit);
    }
}
