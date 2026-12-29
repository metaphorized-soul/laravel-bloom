<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;

final class IndexTest extends TestCase
{
    public function test_cycles(): void
    {
        $generator = new IndexedHashGenerator;
        foreach ([1, 2, 7, 8, 31, 64, 210, 255, 257, 1009, 65536, FilterDimensions::MAX_BITS] as $m) {
            $k = min(64, $m);
            for ($i = 0; $i < 32; $i++) {
                $value = pack('N', $i);
                $list = $generator->sample($value, $m, $k);
                self::assertNotEmpty($list);
                self::assertSame($list, $generator->sample($value, $m, $k));
                self::assertCount($k, array_unique($list));
                self::assertTrue($list !== [] && min($list) >= 0 && max($list) < $m);
            }
        }
    }

    public function test_dense_draws(): void
    {
        $generator = new IndexedHashGenerator;
        self::assertSame([0], $generator->sample('', 1, 1));
        self::assertSame(range(0, 63), $generator->sample('dense', 64, 64));
    }

    /** @return iterable<array{int,int}> */
    public static function invalidShapes(): iterable
    {
        yield [0, 1];
        yield [-1, 1];
        yield [1, 2];
        yield [64, 0];
        yield [100, 65];
        yield [PHP_INT_MAX, 1];
    }

    #[DataProvider('invalidShapes')]
    public function test_rejects_shape(int $bits, int $hashes): void
    {
        $this->expectException(InvalidConfiguration::class);
        (new IndexedHashGenerator)->sample('', $bits, $hashes);
    }

    public function test_bad_digest(): void
    {
        $this->expectException(InvalidConfiguration::class);
        IndexedHashGenerator::reduce('short', 10);
    }

    public function test_invalid_modulus(): void
    {
        $this->expectException(InvalidConfiguration::class);
        IndexedHashGenerator::reduce(str_repeat("\xff", 8), 0);
    }
}
