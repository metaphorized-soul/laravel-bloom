<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Storage;

use SunnyNath\Bloom\Core\Exceptions\CounterOverflow;
use SunnyNath\Bloom\Core\Exceptions\CounterUnderflow;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\MemoryLimitExceeded;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedCapability;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterStatistics;

/** @internal */
final class PackedCounterArray
{
    private string $bytes;

    private int $nonzero = 0;

    private int $sum = 0;

    private int $saturated = 0;

    private ?int $peak = 0;

    public function __construct(private readonly CountingFilterOptions $options)
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0 && $options->byteCount > $limit - memory_get_usage(true) - 4194304) {
            throw new MemoryLimitExceeded('Insufficient PHP memory headroom for packed counters.');
        }
        $this->bytes = str_repeat("\0", $options->byteCount);
    }

    private function __clone() {}

    public function __serialize(): never
    {
        throw new UnsupportedCapability('Packed counters are process-local.');
    }

    /** @param array<array-key,mixed> $data */
    public function __unserialize(array $data): never
    {
        throw new UnsupportedCapability('Packed counters cannot be restored.');
    }

    public function read(mixed $position): int
    {
        if (! is_int($position) || $position < 0 || $position >= $this->options->dimensions->bitCount) {
            throw new InvalidConfiguration('Counter position out of range.');
        }

        return self::decode($this->bytes, $position, $this->options->counterBits);
    }

    public function packed(): string
    {
        return $this->bytes;
    }

    public static function decode(string $bytes, int $position, int $width): int
    {
        return match ($width) {
            4 => (ord($bytes[$position >> 1]) >> ($position % 2 === 0 ? 4 : 0)) & 15,
            8 => ord($bytes[$position]),
            default => (ord($bytes[2 * $position]) << 8) | ord($bytes[2 * $position + 1]),
        };
    }

    public static function encode(string &$bytes, int $p, int $width, int $value): void
    {
        switch ($width) {
            case 4:
                $i = $p >> 1;
                $byte = ord($bytes[$i]);
                $bytes[$i] = chr($p % 2 === 0 ? ($byte & 15) | ($value << 4) : ($byte & 240) | $value);
                break;
            case 8:
                $bytes[$p] = chr($value);
                break;
            default:
                $bytes[2 * $p] = chr($value >> 8);
                $bytes[2 * $p + 1] = chr($value & 255);
        }
    }

    /** @param array<array-key,mixed> $positions */
    public function update(array $positions, bool $increment): void
    {
        if (count($positions) !== $this->options->dimensions->hashCount) {
            throw new InvalidConfiguration('Supply one complete mask.');
        }
        $max = $this->options->maximum;
        $next = [];
        foreach ($positions as $p) {
            if (! is_int($p) || isset($next[$p])) {
                throw new InvalidConfiguration('Expected distinct integer positions.');
            }
            $old = $this->read($p);
            if ($increment && $old === $max) {
                throw new CounterOverflow('Counter full. No insertion applied.');
            }
            if (! $increment && $old === 0) {
                throw new CounterUnderflow('Zero counter. No removal applied.');
            }
            $next[$p] = $old + ($increment ? 1 : -1);
        }
        // Each distinct position contributes exactly one unit. Aggregates are bounded by m * maximum.
        foreach ($next as $p => $value) {
            self::encode($this->bytes, $p, $this->options->counterBits, $value);
            $this->nonzero += (int) ($increment && $value === 1) - (int) ($value === 0);
            $this->saturated += (int) ($value === $max) - (int) (! $increment && $value === $max - 1);
            if ($this->peak !== null) {
                $this->peak = ! $increment && $value + 1 === $this->peak ? null : max($this->peak, $value);
            }
        }
        $this->sum += $increment ? count($next) : -count($next);
    }

    public function statistics(): CountingFilterStatistics
    {
        if ($this->peak === null) {
            $peak = 0;
            // Scan bounded blocks only after a possible maximum was removed.
            $width = $this->options->counterBits;
            for ($i = 0; $this->sum > 0 && $i < strlen($this->bytes); $i += 8192) {
                $block = substr($this->bytes, $i, 8192);
                if (strspn($block, "\0") === strlen($block)) {
                    continue;
                }
                if ($width === 16) {
                    for ($j = 0; $j < strlen($block); $j += 2) {
                        $peak = max($peak, (ord($block[$j]) << 8) | ord($block[$j + 1]));
                    }
                } else {
                    foreach (count_chars($block, 1) as $byte => $frequency) {
                        $peak = $width === 8 ? max($peak, $byte) : max($peak, $byte >> 4, $byte & 15);
                    }
                }
            }
            $this->peak = $peak;
        }

        return new CountingFilterStatistics($this->options, $this->nonzero, $this->sum, $this->saturated, $this->peak);
    }
}
