<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File;

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;

final readonly class FileStoreOptions
{
    public string $path;

    public string $scope;

    public int $maxFilterBytes;

    public int $lockTimeoutMs;

    public int $batchSize;

    public int $maxFilters;

    public function __construct(mixed $path, mixed $namespace = 'default', mixed $tenant = null, mixed $maxFilterBytes = 8388608, mixed $lockTimeoutMs = 5000, mixed $batchSize = 1024, mixed $maxFilters = 1024)
    {
        $win = DIRECTORY_SEPARATOR === '\\';
        if (! is_string($path) || preg_match('/[\x00-\x1f]/', $path) || (! $win && str_contains($path, '\\'))) {
            throw new InvalidConfiguration('Invalid path.');
        }
        $path = str_replace('\\', '/', $path);
        if (($win ? ! preg_match('~^[A-Za-z]:/~', $path) : ! str_starts_with($path, '/')) || str_contains($path, '//')) {
            throw new InvalidConfiguration('Only local absolute paths are supported.');
        }
        $path = rtrim($path, '/');
        foreach (explode('/', substr($path, $win ? 3 : 1)) as $part) {
            if ($part === '' || $part === '.' || $part === '..' || str_contains($part, ':') || ($win && preg_match('/[ .]$|[<>?"*|]|^(con|prn|aux|nul|com[0-9]|lpt[0-9])(\.|$)/i', $part))) {
                throw new InvalidConfiguration('Unsafe path component.');
            }
        }
        if (! is_string($namespace) || ($tenant !== null && ! is_string($tenant)) || ! preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/', $namespace) || ! preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/', $tenant ?? 'default')) {
            throw new InvalidConfiguration('Invalid file scope.');
        }
        $this->path = $path;
        $this->scope = hash('sha256', $namespace."\0".$tenant);
        $this->maxFilterBytes = self::limit($maxFilterBytes, 33554432);
        $this->lockTimeoutMs = self::limit($lockTimeoutMs, 600000);
        $this->batchSize = self::limit($batchSize, 4096);
        $this->maxFilters = self::limit($maxFilters, 10000);
    }

    private static function limit(mixed $value, int $max): int
    {
        if (! is_int($value) || $value < 1 || $value > $max) {
            throw new InvalidConfiguration('File budget outside supported range.');
        }

        return $value;
    }
}
