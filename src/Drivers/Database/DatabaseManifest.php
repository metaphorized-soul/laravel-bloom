<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Database;

use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedStorageFormat;
use SunnyNath\Bloom\Core\Storage\CountingLayout;
use SunnyNath\Bloom\Core\Storage\ScalableLayout;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

/** @internal */
final readonly class DatabaseManifest
{
    public const PAGE = 4096;

    private const PROFILE = 'database-v1:standard:typed-v1:xxh64-floyd-v1:subset-bound-v1:msb0-v1:4096';

    public int $count;

    public function __construct(public FilterName $name, public FilterDimensions|ScalableLayout|CountingLayout $dimensions, public string $generation, public string $revision)
    {
        $this->count = intdiv($dimensions->byteCount - 1, self::PAGE) + 1;
    }

    public static function nonce(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function size(int $page): int
    {
        return min(self::PAGE, $this->dimensions->byteCount - self::PAGE * $page);
    }

    public function descriptor(DatabaseStoreOptions $options): string
    {
        $d = $this->dimensions;

        if ($d instanceof ScalableLayout || $d instanceof CountingLayout) {
            return implode('|', [($d instanceof CountingLayout ? 'database-cbf-v1:'.CountingLayout::PROFILE : 'database-sbf-v1:'.ScalableLayout::PROFILE), $options->namespace, $this->name->value, $this->generation, $this->revision, $d->code(), $d->byteCount]);
        }

        return implode('|', [self::PROFILE, $options->namespace, $this->name->value, $this->generation, $this->revision, $d->options->capacity, bin2hex(pack('E', $d->options->errorRate)), $d->bitCount, $d->hashCount, $d->byteCount]);
    }

    /** @param array<string,mixed> $row */
    public static function parse(DatabaseStoreOptions $options, array $row): self
    {
        $body = $row['descriptor'];
        if (! is_string($body) || strlen($body) > 1024 || hash('sha256', $body) !== $row['checksum']) {
            throw new CorruptFilter('Invalid database descriptor checksum.');
        }
        $parts = explode('|', $body);
        $counting = $parts[0] === 'database-cbf-v1:'.CountingLayout::PROFILE;
        $scaled = $counting || $parts[0] === 'database-sbf-v1:'.ScalableLayout::PROFILE;
        if (! $scaled && $parts[0] !== self::PROFILE) {
            throw new UnsupportedStorageFormat('Unsupported database profile.');
        }
        if (count($parts) !== ($scaled ? 7 : 10) || ! preg_match('/\A[a-f0-9]{32}\z/', $parts[3]) || ! preg_match('/\A[a-f0-9]{32}\z/', $parts[4]) || ! $scaled && ! preg_match('/\A[a-f0-9]{16}\z/', $parts[6])) {
            throw new CorruptFilter('Malformed database descriptor.');
        }
        try {
            $name = new FilterName($parts[2]);
            if ($scaled) {
                $d = ($counting ? CountingLayout::class : ScalableLayout::class)::parse($parts[5], (int) $parts[6], $options->maxFilterBytes);
            } else {
                if (count($parts) !== 10) {
                    throw new CorruptFilter;
                }
                $config = new FilterOptions(['capacity' => (int) $parts[5], 'error_rate' => unpack('E', hex2bin($parts[6]) ?: '')[1] ?? null]);
                $d = new FilterDimensions($config, (int) $parts[7], (int) $parts[8]);
            }
        } catch (\Throwable $e) {
            throw new CorruptFilter('Invalid database dimensions.', 0, $e);
        }
        $head = new self($name, $d, $parts[3], $parts[4]);
        if ($body !== $head->descriptor($options) || $row['scope_id'] !== $options->scope() || $row['filter_id'] !== $options->key($name->value)) {
            throw new CorruptFilter('Database identity or shape mismatch.');
        }
        if ($d->byteCount > $options->maxFilterBytes) {
            throw new InvalidConfiguration('Database payload exceeds budget.');
        }

        return $head;
    }

    public function save(DatabaseTransaction $tx, bool $new): void
    {
        if ($this->dimensions instanceof CountingLayout) {
            $tx->countingWrite();
        }
        $table = $tx->prefix.'filters';
        $body = $this->descriptor($tx->options);
        $args = [$tx->options->scope(), $body, hash('sha256', $body), $tx->options->key($this->name->value)];
        $sql = $new ? "INSERT INTO $table (scope_id,descriptor,checksum,filter_id) VALUES (?,?,?,?)" : "UPDATE $table SET scope_id=?,descriptor=?,checksum=? WHERE filter_id=?";
        if ($tx->sql($sql, $args)->rowCount() !== 1) {
            throw new CorruptFilter('Metadata write failed.');
        }
    }
}
