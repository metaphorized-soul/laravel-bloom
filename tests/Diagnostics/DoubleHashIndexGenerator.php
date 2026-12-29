<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Diagnostics;

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;

final class DoubleHashIndexGenerator
{
    public const PROFILE = 'xxh64-double-v1';

    public function __construct()
    {
        if (PHP_INT_SIZE !== 8 || ! in_array('xxh64', hash_algos(), true) || hash('xxh64', '') !== 'ef46db3751d8e999') {
            throw new InvalidConfiguration('xxh64-double-v1 requires 64-bit PHP with compatible xxh64 support.');
        }
    }

    /** @return non-empty-list<int> */
    public function indexes(string $encoded, int $bitCount, int $hashCount): array
    {
        FilterDimensions::validateShape($bitCount, $hashCount);
        $index = self::reduce(hash('xxh64', "\x00".$encoded, true), $bitCount);
        $positions = [$index];
        if ($hashCount === 1) {
            return $positions;
        }
        $step = self::step(hash('xxh64', "\x01".$encoded, true), $bitCount);
        for ($i = 1; $i < $hashCount; $i++) {
            // Both operands are below 2^47, so the sum fits a signed 64-bit integer.
            $index = ($index + $step) % $bitCount;
            $positions[] = $index;
        }

        return $positions;
    }

    /** @internal */
    public static function reduce(string $digest, int $modulus): int
    {
        FilterDimensions::validateShape($modulus, 1);
        if (strlen($digest) !== 8) {
            throw new InvalidConfiguration('Expected an eight-byte digest.');
        }
        // Horner reduction in base 2^16 keeps each intermediate below 2^63.
        $result = 0;
        for ($i = 0; $i < 8; $i += 2) {
            $word = (ord($digest[$i]) << 8) | ord($digest[$i + 1]);
            $result = (($result << 16) | $word) % $modulus;
        }

        return $result;
    }

    /** @internal */
    public static function step(string $digest, int $modulus): int
    {
        $candidate = self::reduce($digest, $modulus);
        if ($modulus === 1) {
            return 0;
        }
        for ($attempt = 0; $attempt < 256; $attempt++) {
            if ($attempt > 0) {
                $candidate = self::reduce(hash('xxh64', "\x02".$digest.chr($attempt), true), $modulus);
            }
            $a = $modulus;
            $b = $candidate;
            while ($b !== 0) {
                [$a, $b] = [$b, $a % $b];
            }
            if ($a === 1) {
                return $candidate;
            }
        }

        // Both directions are units for every modulus above one.
        return (ord($digest[7]) & 1) === 0 ? 1 : $modulus - 1;
    }

    /** Historical sizing for comparison only.
     * @return array{int,int,float}
     */
    public static function shape(int $n, float $p): array
    {
        $opt = min(64, max(1, -log($p) / M_LN2));
        $best = PHP_INT_MAX;
        $count = 1;
        foreach ([(int) floor($opt), (int) ceil($opt)] as $k) {
            $x = log($p) / $k;
            $m = max($k, (int) ceil(-((float) $n * $k) / ($x < -M_LN2 ? log1p(-exp($x)) : log(-expm1($x)))));
            if ($m < $best) {
                $best = $m;
                $count = $k;
            }
        }

        return [$best, $count, (-expm1(-((float) $n * $count) / $best)) ** $count];
    }
}
