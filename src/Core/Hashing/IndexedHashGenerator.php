<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Hashing;

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;

final class IndexedHashGenerator
{
    public const PROFILE = 'xxh64-floyd-v1';

    public function __construct()
    {
        if (PHP_INT_SIZE !== 8 || ! in_array('xxh64', hash_algos(), true) || hash('xxh64', '') !== 'ef46db3751d8e999') {
            throw new InvalidConfiguration('xxh64-floyd-v1 requires 64-bit PHP with compatible xxh64 support.');
        }
    }

    /** @return list<int> */
    public function indexes(string $encoded, FilterDimensions $dimensions): array
    {
        return $this->sample($encoded, $dimensions->bitCount, $dimensions->hashCount);
    }

    /** @internal
     * @return list<int>
     */
    public function sample(string $encoded, int $bitCount, int $hashCount): array
    {
        FilterDimensions::validateShape($bitCount, $hashCount);
        $selected = [];
        for ($i = 0; $i < $hashCount; $i++) {
            $upper = $bitCount - $hashCount + $i;
            $digest = hash('xxh64', "\x03".pack('N', $i).$encoded, true);
            $draw = self::reduce($digest, $upper + 1);
            // Floyd's sampler maps a repeat to the newly available position.
            $selected[isset($selected[$draw]) ? $upper : $draw] = true;
        }

        return array_keys($selected);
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
}
