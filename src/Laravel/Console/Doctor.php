<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Laravel\Console;

use Illuminate\Contracts\Redis\Factory;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedCapability;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedStorageFormat;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Laravel\BloomManager;
use SunnyNath\Bloom\Laravel\DriverRegistry;
use Throwable;

/** @internal */
final class Doctor
{
    /**
     * @param  array<array-key,mixed>  $settings
     * @return array{php:string,integer_bits:int,checks:array<string,string>}
     */
    public static function inspect(BloomManager $manager, string $driver, string $type, array $settings): array
    {
        unset($settings['driver']);
        $checks = ['configuration' => 'PASS', 'writes' => 'UNKNOWN'];
        if (! $manager->isRegistered($type)) {
            $checks['configuration'] = $checks['registration'] = 'FAIL';

            return ['php' => PHP_VERSION, 'integer_bits' => PHP_INT_SIZE * 8, 'checks' => $checks];
        }
        $checks['registration'] = 'PASS';
        $checks['portable_counting'] = $checks['portable_scalable'] = in_array($type, ['memory', 'file', 'database', 'redis'], true) ? 'PASS' : 'UNKNOWN';
        if ($type !== 'redisbloom') {
            try {
                new IndexedHashGenerator;
                $checks['xxh64'] = 'PASS';
            } catch (Throwable) {
                $checks['xxh64'] = 'FAIL';
            }
        }
        if ($type === 'file') {
            // Disk initialization may create directories and lock files.
            $path = DriverRegistry::fileOptions($settings)->path;
            $checks['directory'] = is_link($path) ? 'FAIL' : (! file_exists($path) ? 'UNKNOWN' : (is_dir($path) && is_readable($path) ? 'PASS' : 'FAIL'));
            $checks['writable_hint'] = ! is_dir($path) ? 'UNKNOWN' : (is_writable($path) ? 'PASS' : 'WARN');
        } elseif (in_array($type, ['memory', 'database', 'redis', 'redisbloom'], true)) {
            $stage = 'connection';
            try {
                if ($type === 'database') {
                    $checks += self::database($settings['connection'] ?? config('database.default'));
                } elseif ($type !== 'memory') {
                    $client = config('database.redis.client', 'phpredis');
                    if ($client === 'phpredis' || $client === 'predis') {
                        $available = $client === 'phpredis' ? extension_loaded('redis') : class_exists('Predis\\Client');
                        $checks['redis_client'] = $available ? 'PASS' : 'FAIL';
                    }
                }
                if (in_array('FAIL', $checks, true)) {
                    return ['php' => PHP_VERSION, 'integer_bits' => PHP_INT_SIZE * 8, 'checks' => $checks];
                }
                $store = $manager->driver($driver);
                $stage = $type === 'database' ? 'schema_or_catalogue' : 'catalogue';
                $store->names();
                $checks['catalogue'] = 'PASS';
                if ($type === 'memory') {
                    $checks['process_local'] = 'WARN';
                } elseif ($type === 'database') {
                    $checks['transaction'] = 'PASS';
                    $checks['scalable_schema'] = 'PASS';
                    $checks['page_integrity'] = 'UNKNOWN';
                } else {
                    $checks['redis_client'] = 'PASS';
                    if ($type === 'redisbloom') {
                        $checks['native_commands'] = 'PASS';
                    }
                    $checks['noeviction'] = self::eviction($settings['connection'] ?? 'default');
                }
            } catch (InvalidConfiguration $e) {
                throw $e;
            } catch (CorruptFilter) {
                $checks['catalogue_integrity'] = 'FAIL';
            } catch (UnsupportedCapability) {
                $checks[$type === 'redisbloom' ? 'native_commands' : 'capability'] = 'FAIL';
            } catch (UnsupportedStorageFormat) {
                $checks['storage_format'] = 'FAIL';
            } catch (Throwable $e) {
                $cause = $e->getPrevious();
                if ($type === 'database' && $cause instanceof \PDOException && in_array($cause->getCode(), ['42P01', '42S02'], true)) {
                    $stage = 'schema';
                }
                $checks[$stage] = 'FAIL';
            }
        } else {
            $checks['custom_store'] = 'UNKNOWN';
        }

        return ['php' => PHP_VERSION, 'integer_bits' => PHP_INT_SIZE * 8, 'checks' => $checks];
    }

    /** @return array<string,string> */
    private static function database(mixed $name): array
    {
        $checks = ['pdo' => extension_loaded('pdo') ? 'PASS' : 'FAIL'];
        if (! is_string($name) || ! extension_loaded('pdo')) {
            return $checks;
        }
        $connection = config('database.connections.'.$name);
        if (! is_array($connection)) {
            return $checks;
        }
        $driver = $connection['driver'] ?? null;
        if (is_string($driver) && in_array($driver, ['sqlite', 'mysql', 'mariadb', 'pgsql'], true)) {
            $checks['pdo_driver'] = in_array($driver === 'mariadb' ? 'mysql' : $driver, \PDO::getAvailableDrivers(), true) ? 'PASS' : 'FAIL';
        }
        if ($driver === 'sqlite') {
            $path = $connection['database'] ?? null;
            if (! empty($connection['url']) || isset($connection['write']) || ! is_string($path) || ($path !== ':memory:' && ! is_file($path) && ! is_file(base_path($path)))) {
                $checks['sqlite_path'] = 'FAIL';
            }
        }

        return $checks;
    }

    private static function eviction(mixed $name): string
    {
        try {
            if (is_string($name)) {
                $client = app(Factory::class)->connection($name)->client();
                if (is_object($client)) {
                    $raw = is_callable([$client, 'executeRaw']) && ! ($client instanceof \Redis) ? $client->executeRaw(['INFO', 'memory']) : (is_callable([$client, 'rawCommand']) ? $client->rawCommand('INFO', 'memory') : null);
                    if (is_string($raw) && preg_match('/^maxmemory_policy:([a-z-]+)\r?$/m', $raw, $match)) {
                        return $match[1] === 'noeviction' ? 'PASS' : 'WARN';
                    }
                }
            }
        } catch (Throwable) {
            // INFO memory may be restricted independently of catalogue access.
        }

        return 'UNKNOWN';
    }
}
