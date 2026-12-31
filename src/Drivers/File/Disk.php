<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File;

use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\LockTimeout;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;

/** @internal */
final readonly class Disk
{
    public string $dir;

    public function __construct(public FileStoreOptions $options)
    {
        $this->dir = $options->path.'/s'.substr($options->scope, 0, 32);
    }

    public function folder(FilterName $name): string
    {
        return $this->dir.'/f'.substr(hash('sha256', $name->value), 0, 32);
    }

    /** @template T
     * @param  callable():T  $action
     * @return T
     */
    public function locked(bool $write, callable $action): mixed
    {
        clearstatcache(true);
        set_error_handler(static function (int $level, string $message): never {
            throw new StorageFailure('Local Bloom I/O failed.', 0, new \ErrorException($message, 0, $level));
        }, E_WARNING);
        try {
            self::directory($this->dir, true);
            $lock = self::open($this->dir.'/scope.lock', 'c+b');
            try {
                $until = hrtime(true) + 1000000 * $this->options->lockTimeoutMs;
                $poll = 2000;
                while (! flock($lock, ($write ? LOCK_EX : LOCK_SH) | LOCK_NB, $blocked)) {
                    if (! $blocked) {
                        throw new StorageFailure('File locking unavailable.');
                    }
                    $remaining = $until - hrtime(true);
                    if ($remaining <= 0) {
                        throw new LockTimeout('Bloom scope busy. Retry or increase lock_timeout_ms.');
                    }
                    // Jitter breaks synchronized polls. Older waiters probe more often, without owning a queue slot.
                    usleep(min(intdiv($remaining, 1000), random_int(intdiv($poll, 2), $poll)));
                    $poll = max(500, $poll - 100);
                    if (hrtime(true) >= $until) {
                        throw new LockTimeout('Bloom scope busy. Retry or increase lock_timeout_ms.');
                    }
                }
                try {
                    clearstatcache(true);

                    return $action();
                } finally {
                    self::ok(flock($lock, LOCK_UN));
                }
            } finally {
                self::ok(fclose($lock));
            }
        } finally {
            restore_error_handler();
        }
    }

    public static function ok(bool $ok): void
    {
        if (! $ok) {
            throw new StorageFailure('Bloom filesystem operation failed.');
        }
    }

    public static function directory(string $path, bool $create = false): void
    {
        if (is_link($path)) {
            throw new StorageFailure('Linked directory refused.');
        }
        if (! is_dir($path) && $create) {
            $parent = str_replace('\\', '/', dirname($path));
            if ($parent === $path) {
                throw new StorageFailure('Missing volume.');
            }
            self::directory($parent, true);
            try {
                self::ok(mkdir($path, 0700));
            } catch (StorageFailure $e) {
                clearstatcache(true);
                if (! is_dir($path)) {
                    throw $e;
                }
            }
        }
        $real = realpath($path);
        if ($real === false || ! is_dir($path) || is_link($path) || (DIRECTORY_SEPARATOR === '/' ? $real !== $path : strcasecmp(str_replace('\\', '/', $real), $path) !== 0)) {
            throw new StorageFailure('Invalid or redirected Bloom directory.');
        }
    }

    public static function regular(string $path): bool
    {
        if (is_link($path) || (file_exists($path) && (! is_file($path) || (stat($path)['nlink'] ?? null) !== 1))) {
            throw new StorageFailure('Expected a private regular file.');
        }

        return is_file($path);
    }

    /** @return resource */
    public static function open(string $path, string $mode)
    {
        $exists = self::regular($path);
        $h = fopen($path, $mode);
        if (! $h) {
            throw new StorageFailure('Cannot open Bloom file.');
        }
        try {
            if (! $exists && DIRECTORY_SEPARATOR === '/') {
                self::ok(chmod($path, 0600));
            }

            return $h;
        } catch (\Throwable $e) {
            fclose($h);
            throw $e;
        }
    }

    /** @param resource $h */
    public static function read($h, int $length): string
    {
        $bytes = '';
        while (($remaining = $length - strlen($bytes)) > 0) {
            $part = fread($h, $remaining);
            if ($part === false || $part === '') {
                throw new CorruptFilter('Incomplete Bloom data.');
            }
            $bytes .= $part;
        }

        return $bytes;
    }

    /** @param resource $h */
    public static function write($h, string $bytes): void
    {
        for ($i = 0; $i < strlen($bytes); $i += $n) {
            $n = fwrite($h, substr($bytes, $i));
            if (! $n) {
                throw new StorageFailure('No write progress.');
            }
        }
    }

    /** @param resource $h */
    public static function flush($h): void
    {
        self::ok(fflush($h) && fsync($h));
    }

    public static function remove(string $path): void
    {
        if (self::regular($path)) {
            self::ok(unlink($path));
        }
    }
}
