<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Laravel;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\DatabaseManager;
use SunnyNath\Bloom\Core\Contracts\FilterStore;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;
use SunnyNath\Bloom\Drivers\Memory\MemoryStoreOptions;
use SunnyNath\Bloom\Drivers\Redis\RedisStore;
use SunnyNath\Bloom\Drivers\Redis\RedisStoreOptions;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;

final class DriverRegistry
{
    /** @var array<string,Closure> */
    private array $factories = [];

    public function isRegistered(mixed $implementation): bool
    {
        $type = Configuration::identifier($implementation);

        return in_array($type, ['memory', 'file', 'database', 'redis', 'redisbloom'], true) || isset($this->factories[$type]);
    }

    public function extend(mixed $implementation, Closure $factory): void
    {
        $type = Configuration::identifier($implementation);
        if ($this->isRegistered($type)) {
            throw new InvalidConfiguration('Bloom implementation already registered.');
        }
        $this->factories[$type] = $factory;
    }

    /** @param array<array-key,mixed> $config */
    public function make(Application $app, array $config): FilterStore
    {
        $type = Configuration::identifier($config['driver'] ?? null);
        unset($config['driver']);
        if ($type === 'redis' || $type === 'redisbloom') {
            $defaults = $type === 'redisbloom' ? ['connection' => 'default', 'namespace' => null, 'prefix' => 'bloom_native', 'scaling' => true, 'expansion' => null, 'max_capacity' => 1000000, 'max_filters' => 128, 'batch_size' => 128] : ['connection' => 'default', 'namespace' => null, 'prefix' => 'bloom', 'max_filter_bytes' => 2097152, 'max_filters' => 128, 'batch_size' => 128];
            $s = $config + $defaults;
            $name = $s['connection'];
            if (array_diff_key($config, $defaults) !== [] || ! is_string($name) || ! preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $name)) {
                throw new InvalidConfiguration('Invalid Redis configuration.');
            }
            $options = $type === 'redisbloom' ? new RedisBloomStoreOptions($s['namespace'], $s['prefix'], $s['scaling'], $s['expansion'], $s['max_capacity'], $s['max_filters'], $s['batch_size']) : new RedisStoreOptions($s['namespace'], $s['prefix'], $s['max_filter_bytes'], $s['max_filters'], $s['batch_size']);
            try {
                $manager = $app->make(RedisFactory::class);
                if (! is_object($client = $manager->connection($name)->client())) {
                    throw new StorageFailure('Redis client unavailable.');
                }
            } catch (\Throwable $e) {
                throw new StorageFailure('Cannot resolve Laravel Redis connection.', 0, $e);
            }

            return $options instanceof RedisBloomStoreOptions ? new RedisBloomStore($client, $options) : new RedisStore($client, $options);
        }
        if ($type === 'database') {
            $defaults = ['connection' => null, 'namespace' => null, 'table_prefix' => 'bloom_', 'max_filter_bytes' => 8388608, 'max_filters' => 1024, 'batch_size' => 512, 'transaction_attempts' => 3];
            if (array_diff_key($config, $defaults) !== []) {
                throw new InvalidConfiguration('Unknown database setting.');
            }
            $s = $config + $defaults;
            $name = $s['connection'];
            if ($name !== null && (! is_string($name) || trim($name) === '' || str_contains($name, '::'))) {
                throw new InvalidConfiguration('Invalid database connection name.');
            }
            $options = new DatabaseStoreOptions($s['namespace'], $s['table_prefix'], $s['max_filter_bytes'], $s['max_filters'], $s['batch_size'], $s['transaction_attempts']);
            if (! extension_loaded('pdo')) {
                throw new InvalidConfiguration('Database storage requires PDO.');
            }
            try {
                $db = $app->make('db');
                if (! $db instanceof DatabaseManager) {
                    throw new StorageFailure('Database manager unavailable.');
                }
                $pdo = $db->connection($name)->getPdo();
            } catch (\Throwable $e) {
                throw new StorageFailure('Bloom write connection unavailable.', 0, $e);
            }

            return new DatabaseStore($pdo, $options);
        }
        if ($type === 'file') {
            return new FileStore(self::fileOptions($config));
        }
        if ($type === 'memory') {
            if (array_diff_key($config, array_flip(['max_filter_bytes', 'max_store_bytes', 'max_filters'])) !== []) {
                throw new InvalidConfiguration('Unknown memory driver option.');
            }
            $defaults = new MemoryStoreOptions;
            $settings = $config + ['max_filter_bytes' => $defaults->maxFilterBytes, 'max_store_bytes' => $defaults->maxStoreBytes, 'max_filters' => $defaults->maxFilters];

            return new MemoryStore(new MemoryStoreOptions($settings['max_filter_bytes'], $settings['max_store_bytes'], $settings['max_filters']));
        }
        $factory = $this->factories[$type] ?? throw new InvalidConfiguration('Bloom implementation is not registered.');
        $store = $factory($app, $config);
        if (! $store instanceof FilterStore) {
            throw new InvalidConfiguration('Bloom driver factories must return FilterStore.');
        }

        return $store;
    }

    /** @param array<array-key,mixed> $config */
    public static function fileOptions(array $config): FileStoreOptions
    {
        $defaults = ['path' => null, 'namespace' => null, 'tenant' => null, 'max_filter_bytes' => 8388608, 'lock_timeout_ms' => 5000, 'batch_size' => 1024, 'max_filters' => 1024];
        if (array_diff_key($config, $defaults) !== []) {
            throw new InvalidConfiguration('Unknown file driver option.');
        }
        $settings = $config + $defaults;

        return new FileStoreOptions($settings['path'], $settings['namespace'], $settings['tenant'], $settings['max_filter_bytes'], $settings['lock_timeout_ms'], $settings['batch_size'], $settings['max_filters']);
    }
}
