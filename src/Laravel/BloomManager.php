<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Laravel;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use SunnyNath\Bloom\Core\Contracts\CountingFilter;
use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedCapability;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;

final class BloomManager
{
    /** @var array<string,BloomStore> */
    private array $stores = [];

    /** @var array<string,true> */
    private array $resolving = [];

    public function __construct(private readonly Application $app, private readonly DriverRegistry $registry, private readonly Configuration $config) {}

    public function isRegistered(mixed $implementation): bool
    {
        return $this->registry->isRegistered($implementation);
    }

    public function extend(mixed $implementation, Closure $factory): void
    {
        $this->registry->extend($implementation, $factory);
    }

    public function driver(mixed $name): BloomStore
    {
        $key = Configuration::identifier($name);
        if (isset($this->stores[$key])) {
            return $this->stores[$key];
        }
        if (isset($this->resolving[$key])) {
            throw new InvalidConfiguration('Recursive Bloom store resolution.');
        }
        $this->resolving[$key] = true;
        try {
            $store = $this->registry->make($this->app, $this->config->driver($key));

            return $this->stores[$key] = new BloomStore($store, $this->config);
        } finally {
            unset($this->resolving[$key]);
        }
    }

    public function configuration(): Configuration
    {
        return $this->config;
    }

    public function defaultStore(): BloomStore
    {
        return $this->driver($this->config->default);
    }

    private function forName(mixed $name): BloomStore
    {
        return $this->driver($this->config->route(new FilterName($name)));
    }

    /** @param array<array-key,mixed> $options */
    public function createCounting(mixed $name, array $options = []): CountingFilter
    {
        $key = $this->config->route(new FilterName($name));
        if (in_array($this->config->driver($key)['driver'], ['redisbloom', 'redis', 'database', 'file'], true)) {
            throw new UnsupportedCapability('Counting creation is unavailable on persistent stores.');
        }

        return $this->driver($key)->createCounting($name, $options);
    }

    /** @param array<array-key,mixed> $options */
    public function createScalable(mixed $name, array $options = []): Filter
    {
        $key = $this->config->route(new FilterName($name));
        if ($this->config->driver($key)['driver'] === 'redisbloom') {
            throw new UnsupportedCapability('Portable scalable creation is unavailable on native RedisBloom.');
        }

        return $this->driver($key)->createScalable($name, $options);
    }

    /** @param array<array-key,mixed> $options */
    public function create(mixed $name, array $options = []): Filter
    {
        return $this->forName($name)->create($name, $options);
    }

    /** @param array<array-key,mixed> $options */
    public function getOrCreate(mixed $name, array $options = []): Filter
    {
        return $this->forName($name)->getOrCreate($name, $options);
    }

    public function open(mixed $name): Filter
    {
        return $this->forName($name)->open($name);
    }

    public function filter(mixed $name): Filter
    {
        return $this->open($name);
    }

    public function exists(mixed $name): bool
    {
        return $this->forName($name)->exists($name);
    }

    /** @return list<string> */
    public function names(): array
    {
        return $this->defaultStore()->names();
    }

    public function clear(mixed $name): void
    {
        $this->forName($name)->clear($name);
    }

    public function delete(mixed $name): void
    {
        $this->forName($name)->delete($name);
    }

    /** @param iterable<mixed> $values */
    public function rebuild(mixed $name, iterable $values): void
    {
        $this->forName($name)->rebuild($name, $values);
    }
}
