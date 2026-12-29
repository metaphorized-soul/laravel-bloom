<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Storage;

use SunnyNath\Bloom\Core\Contracts\BitStorage;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;

final class BinaryBitSet implements BitStorage
{
    public const ORDER = 'msb0-v1';

    public const DEFAULT_MAX_BYTES = 8_388_608;

    private const HEADROOM_BYTES = 4_194_304;

    private int $occupied = 0;

    private function __construct(private readonly int $bits, private string $bytes) {}

    public static function create(mixed $bitCount, mixed $maxBytes = self::DEFAULT_MAX_BYTES): self
    {
        $bits = self::validateSize($bitCount, $maxBytes);
        $length = intdiv($bits - 1, 8) + 1;
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0 && $length > $limit - memory_get_usage(true) - self::HEADROOM_BYTES) {
            throw new InvalidConfiguration('Insufficient PHP memory headroom for this bitset. Reduce capacity.');
        }

        return new self($bits, str_repeat("\0", $length));
    }

    public static function fromBytes(mixed $bitCount, mixed $bytes, mixed $maxBytes = self::DEFAULT_MAX_BYTES): self
    {
        $bits = self::validateSize($bitCount, $maxBytes);
        if (! is_string($bytes) || strlen($bytes) !== intdiv($bits - 1, 8) + 1) {
            throw new InvalidConfiguration('Raw payload must be a string of exactly the required byte length.');
        }
        $padding = (8 - $bits % 8) % 8;
        if ((ord($bytes[-1]) & ((1 << $padding) - 1)) !== 0) {
            throw new InvalidConfiguration('Unused low bits of the final byte must be zero.');
        }
        $set = new self($bits, $bytes);
        // Bound histogram counters even when callers allow multi-gigabyte payloads.
        for ($offset = 0; $offset < strlen($bytes); $offset += 65536) {
            foreach (count_chars(substr($bytes, $offset, 65536), 1) as $byte => $frequency) {
                $set->occupied += $frequency * substr_count(decbin($byte), '1');
            }
        }

        return $set;
    }

    private static function validateSize(mixed $bits, mixed $limit): int
    {
        if (! is_int($bits) || $bits < 1 || $bits > FilterDimensions::MAX_BITS || PHP_INT_SIZE !== 8) {
            throw new InvalidConfiguration('Use an integer bit count from 1 to 2^47-1 on 64-bit PHP.');
        }
        if (! is_int($limit) || $limit < 1 || intdiv($bits - 1, 8) + 1 > $limit) {
            throw new InvalidConfiguration('Use a positive integer byte budget large enough for the packed payload.');
        }

        return $bits;
    }

    public function bitCount(): int
    {
        return $this->bits;
    }

    public function byteCount(): int
    {
        return strlen($this->bytes);
    }

    public function occupiedBitCount(): int
    {
        return $this->occupied;
    }

    public function bytes(): string
    {
        return $this->bytes;
    }

    public function test(mixed $position): bool
    {
        return $this->testAll([$position]);
    }

    public function set(mixed $position): bool
    {
        return $this->setMany([$position]);
    }

    /** @param array<array-key,mixed> $positions
     * @phpstan-assert array<array-key,int> $positions
     */
    private function validatePositions(array $positions): void
    {
        if (count($positions) > FilterDimensions::MAX_HASHES) {
            throw new InvalidConfiguration('Supply at most 64 positions per operation.');
        }
        foreach ($positions as $position) {
            if (! is_int($position) || $position < 0 || $position >= $this->bits) {
                throw new InvalidConfiguration('Positions must be integers within the usable bit range.');
            }
        }
    }

    public function testAll(array $positions): bool
    {
        $this->validatePositions($positions);
        foreach ($positions as $position) {
            if ((ord($this->bytes[intdiv($position, 8)]) & (0x80 >> ($position % 8))) === 0) {
                return false;
            }
        }

        return true;
    }

    public function setMany(array $positions): bool
    {
        $this->validatePositions($positions);
        $before = $this->occupied;
        foreach ($positions as $position) {
            $offset = intdiv($position, 8);
            $byte = ord($this->bytes[$offset]);
            $updated = $byte | (0x80 >> ($position % 8));
            if ($byte !== $updated) {
                $this->bytes[$offset] = chr($updated);
                $this->occupied++;
            }
        }

        return $before !== $this->occupied;
    }
}
