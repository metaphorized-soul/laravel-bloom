<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Redis;

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;

final readonly class RedisStoreOptions
{
    public string $namespace;

    public string $prefix;

    public int $maxFilterBytes;

    public int $maxFilters;

    public int $batchSize;

    public function __construct(mixed $namespace = 'default', mixed $prefix = 'bloom', mixed $maxFilterBytes = 2097152, mixed $maxFilters = 128, mixed $batchSize = 128)
    {
        if (! is_string($namespace) || ! preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/', $namespace) ||
            ! is_string($prefix) || ! preg_match('/\A[a-zA-Z0-9_-]{1,48}\z/', $prefix)) {
            throw new InvalidConfiguration('Invalid Redis prefix or namespace.');
        }
        $this->namespace = $namespace;
        $this->prefix = $prefix;
        $this->maxFilterBytes = self::limit($maxFilterBytes, 2097152);
        $this->maxFilters = self::limit($maxFilters, 128);
        $this->batchSize = self::limit($batchSize, 512);
    }

    private static function limit(mixed $n, int $max): int
    {
        if (! is_int($n) || $n < 1 || $n > $max) {
            throw new InvalidConfiguration('Invalid Redis resource limit.');
        }

        return $n;
    }

    public function key(): string
    {
        return $this->prefix.':{'.hash('sha256', $this->prefix."\0".$this->namespace).'}:filters';
    }
}
