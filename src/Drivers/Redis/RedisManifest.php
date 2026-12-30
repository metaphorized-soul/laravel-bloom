<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Redis;

use SunnyNath\Bloom\Core\Algorithms\FilterSizer;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedStorageFormat;
use SunnyNath\Bloom\Core\Storage\CountingLayout;
use SunnyNath\Bloom\Core\Storage\ScalableLayout;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

/** @internal */
final readonly class RedisManifest
{
    private const PROFILE = 'redis-v1:standard:typed-v1:xxh64-floyd-v1:subset-bound-v1:msb0-v1:4096';

    public string $body;

    public function __construct(RedisStoreOptions $options, public FilterName $name, public FilterDimensions|ScalableLayout|CountingLayout $dimensions, public string $generation, public string $revision)
    {
        if ($dimensions->byteCount > $options->maxFilterBytes) {
            throw new InvalidConfiguration('Redis payload exceeds configured limit.');
        }
        if ($dimensions instanceof ScalableLayout || $dimensions instanceof CountingLayout) {
            $this->body = implode('|', [($dimensions instanceof CountingLayout ? 'redis-cbf-v1:'.CountingLayout::PROFILE : 'redis-sbf-v1:'.ScalableLayout::PROFILE), $options->namespace, $name->value, $generation, $dimensions->code(), $dimensions->bitCount, 1, $dimensions->byteCount]);

            return;
        }
        $this->body = implode('|', [self::PROFILE, $options->namespace, $name->value, $generation, $dimensions->options->capacity, bin2hex(pack('E', $dimensions->options->errorRate)), $dimensions->bitCount, $dimensions->hashCount, $dimensions->byteCount]);
    }

    public static function nonce(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function parse(RedisStoreOptions $options, string $body, string $revision, ?FilterName $expected = null): self
    {
        $p = explode('|', $body);
        $counting = $p[0] === 'redis-cbf-v1:'.CountingLayout::PROFILE;
        $scaled = $counting || $p[0] === 'redis-sbf-v1:'.ScalableLayout::PROFILE;
        if (! $scaled && $p[0] !== self::PROFILE) {
            throw new UnsupportedStorageFormat('Unsupported Redis profile.');
        }
        if (count($p) !== ($scaled ? 8 : 9) || ! preg_match('/\A[a-f0-9]{32}\z/', $p[3]) || ! preg_match('/\A[a-f0-9]{32}\z/', $revision) || ! $scaled && ! preg_match('/\A[a-f0-9]{16}\z/', $p[5])) {
            throw new CorruptFilter('Invalid Redis descriptor.');
        }
        try {
            $name = new FilterName($p[2]);
            if ($scaled) {
                $dimensions = ($counting ? CountingLayout::class : ScalableLayout::class)::parse($p[4], (int) $p[7], $options->maxFilterBytes);
            } else {
                if (count($p) !== 9) {
                    throw new CorruptFilter;
                }
                $config = new FilterOptions(['capacity' => (int) $p[4], 'error_rate' => unpack('E', hex2bin($p[5]) ?: '')[1] ?? null]);
                $dimensions = FilterSizer::calculate($config);
            }
        } catch (\Throwable $e) {
            throw new CorruptFilter('Malformed Redis dimensions.', 0, $e);
        }
        $head = new self($options, $name, $dimensions, $p[3], $revision);
        if ($body !== $head->body || ($expected !== null && $expected->value !== $name->value)) {
            throw new CorruptFilter('Redis identity or shape mismatch.');
        }

        return $head;
    }
}
