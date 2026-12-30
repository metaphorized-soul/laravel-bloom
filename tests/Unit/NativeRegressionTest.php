<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SunnyNath\Bloom\Tests\RedisBloom\Regression;

require_once __DIR__.'/../RedisBloom/Regression.php';

final class NativeRegressionTest extends TestCase
{
    public function test_independent_bounds_and_outcomes(): void
    {
        /** @var list<array{int,int,float,float}> $rows */
        $rows = json_decode((string) file_get_contents(__DIR__.'/../RedisBloom/wilson.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($rows as $i => [$n,$k,$lo,$hi]) {
            [,$low,$high,$status] = Regression::evaluate(1000, 0.01, 1000, 1, false, $n, $k, 0);
            self::assertEqualsWithDelta($lo, $low, 1e-12);
            self::assertEqualsWithDelta($hi, $high, 1e-12);
            self::assertSame(['PASS', 'PASS', 'PASS', 'WARN', 'FAIL', 'FAIL'][$i], $status);
        }
        foreach ([1, 2, 4, 8] as $filters) {
            self::assertSame('PASS', Regression::evaluate(100, 0.001, 100 * $filters, $filters, true, 100000, 40, 0)[3]);
        }
        self::assertSame('FAIL', Regression::evaluate(100, 0.001, 0, 1, true, 100000, 1, 0)[3]);
        self::assertSame('FAIL', Regression::evaluate(100, 0.001, 1, 1, true, 100000, 0, 1)[3]);
    }

    public function test_bad_inputs(): void
    {
        foreach ([[NAN, 10, 0], [INF, 10, 0], [0., 10, 0], [1., 10, 0], [0.01, 0, 0], [0.01, 3, 4], [0.01, 3, -1]] as [$p,$n,$hits]) {
            try {
                Regression::evaluate(10, $p, 5, 1, false, $n, $hits, 0);
                self::fail();
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
