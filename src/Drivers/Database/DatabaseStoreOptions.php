<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Database;

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;

final readonly class DatabaseStoreOptions
{
    public string $namespace;

    public string $tablePrefix;

    public int $maxFilterBytes;

    public int $maxFilters;

    public int $batchSize;

    public int $transactionAttempts;

    public function __construct(mixed $namespace = 'default', mixed $tablePrefix = 'bloom_', mixed $maxFilterBytes = 8388608, mixed $maxFilters = 1024, mixed $batchSize = 512, mixed $transactionAttempts = 3)
    {
        if (! is_string($namespace) || ! preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $namespace)) {
            throw new InvalidConfiguration('Invalid database namespace.');
        }
        if (! is_string($tablePrefix) || ! preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $tablePrefix)) {
            throw new InvalidConfiguration('Use a short lowercase SQL prefix.');
        }
        $this->namespace = $namespace;
        $this->tablePrefix = $tablePrefix;
        $this->maxFilterBytes = self::limit($maxFilterBytes, 33554432);
        $this->maxFilters = self::limit($maxFilters, 10000);
        $this->batchSize = self::limit($batchSize, 4096);
        $this->transactionAttempts = self::limit($transactionAttempts, 8);
    }

    private static function limit(mixed $value, int $max): int
    {
        if (! is_int($value) || $value < 1 || $value > $max) {
            throw new InvalidConfiguration('Invalid database limit.');
        }

        return $value;
    }

    public function scope(): string
    {
        return hash('sha256', $this->namespace);
    }

    public function key(string $name): string
    {
        return hash('sha256', $this->namespace."\0".$name);
    }
}
