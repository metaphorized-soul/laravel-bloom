<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Laravel;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use SunnyNath\Bloom\Core\Contracts\FilterStore;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;
use SunnyNath\Bloom\Drivers\Memory\MemoryStoreOptions;

final class DriverRegistry
{
    /** @var array<string,Closure> */
    private array $factories = [];

    public function extend(mixed $implementation, Closure $factory): void
    {
        $type = Configuration::identifier($implementation);
        if ($type === 'memory' || isset($this->factories[$type])) {
            throw new InvalidConfiguration('Bloom implementation already registered.');
        }
        $this->factories[$type] = $factory;
    }

    /** @param array<array-key,mixed> $config */
    public function make(Application $app, array $config): FilterStore
    {
        $type = Configuration::identifier($config['driver'] ?? null);
        unset($config['driver']);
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
