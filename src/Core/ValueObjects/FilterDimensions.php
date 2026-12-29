<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\ValueObjects;

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;

final readonly class FilterDimensions
{
    public const POLICY = 'subset-bound-v1';

    public const MIN_RATE = 1e-9;

    public const MAX_BITS = 140737488355327;

    public const MAX_HASHES = 64;

    public int $byteCount;

    public float $estimatedErrorRate;

    public function __construct(public FilterOptions $options, public int $bitCount, public int $hashCount)
    {
        self::validateOptions($options);
        self::validateShape($bitCount, $hashCount);
        if ($bitCount === $hashCount) {
            throw new InvalidConfiguration('At least one bit must remain outside each mask.');
        }
        $this->byteCount = intdiv($bitCount - 1, 8) + 1;
        $logRate = $this->logEstimate($options->capacity);
        $this->estimatedErrorRate = exp($logRate);
        if ($logRate > log($options->errorRate) + 1e-12) {
            throw new InvalidConfiguration('Dimensions miss the requested error rate. Recalculate with FilterSizer.');
        }
    }

    public static function validateOptions(FilterOptions $options): void
    {
        if ($options->errorRate < self::MIN_RATE) {
            throw new InvalidConfiguration('subset-bound-v1 requires error_rate >= 1e-9.');
        }
        $capacity = $options->capacity;
        if (PHP_INT_SIZE !== 8 || $capacity < 1 || $capacity > self::MAX_BITS) {
            throw new InvalidConfiguration('Portable sizing requires 64-bit PHP and capacity between 1 and 2^47-1.');
        }
    }

    public static function validateShape(int $bitCount, int $hashCount): void
    {
        if (PHP_INT_SIZE !== 8 || $bitCount < 1 || $bitCount > self::MAX_BITS || $hashCount < 1 || $hashCount > min($bitCount, self::MAX_HASHES)) {
            throw new InvalidConfiguration('Use 64-bit PHP, 1 to 2^47-1 bits and 1 to min(bits,64) positions.');
        }
    }

    public function estimate(int $distinctCount): float
    {
        if ($distinctCount < 0) {
            throw new InvalidConfiguration('Distinct count must be nonnegative.');
        }
        if ($distinctCount === 0) {
            return 0.0;
        }

        return exp($this->logEstimate($distinctCount));
    }

    private function logEstimate(int $distinctCount): float
    {
        if ($distinctCount === 1) {
            return self::logSingle($this->bitCount, $this->hashCount);
        }
        $load = -(float) $distinctCount * log1p(-$this->hashCount / $this->bitCount);

        return $this->hashCount * ($load > M_LN2 ? log1p(-exp(-$load)) : log(-expm1(-$load)));
    }

    /** @internal */
    public static function logSingle(int $bits, int $hashes): float
    {
        self::validateShape($bits, $hashes);
        $log = 0.0;
        for ($i = 0; $i < $hashes; $i++) {
            $log += log(($hashes - $i) / ($bits - $i));
        }

        return $log;
    }
}
