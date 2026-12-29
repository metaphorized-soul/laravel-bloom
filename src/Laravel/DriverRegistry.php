<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Laravel;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use SunnyNath\Bloom\Core\Contracts\FilterStore;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;
use SunnyNath\Bloom\Drivers\Memory\MemoryStoreOptions;

final class DriverRegistry
{
    /** @var array<string,Closure> */
    private array $factories = [];

    public function extend(mixed $implementation, Closure $factory): void
    {
        $type = Configuration::identifier($implementation);
        if (in_array($type, ['memory', 'file'], true) || isset($this->factories[$type])) {
            throw new InvalidConfiguration('Bloom implementation already registered.');
        }
        $this->factories[$type] = $factory;
    }

    /** @param array<array-key,mixed> $config */
    public function make(Application $app, array $config): FilterStore
    {
        $type = Configuration::identifier($config['driver'] ?? null);
        unset($config['driver']);
        if ($type === 'file') {
            $defaults = ['path' => null, 'namespace' => null, 'tenant' => null, 'max_filter_bytes' => 8388608, 'lock_timeout_ms' => 5000, 'batch_size' => 1024, 'max_filters' => 1024];
            if (array_diff_key($config, $defaults) !== []) {
                throw new InvalidConfiguration('Unknown file driver option.');
            }
            $settings = $config + $defaults;

            return new FileStore(new FileStoreOptions($settings['path'], $settings['namespace'], $settings['tenant'], $settings['max_filter_bytes'], $settings['lock_timeout_ms'], $settings['batch_size'], $settings['max_filters']));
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
}
