<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\RedisBloom;

use SunnyNath\Bloom\Core\Contracts\ClearFilter;
use SunnyNath\Bloom\Core\Contracts\ConditionalLifecycle;
use SunnyNath\Bloom\Core\Contracts\DeleteFilter;
use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Core\Contracts\FilterDiscovery;
use SunnyNath\Bloom\Core\Contracts\FilterStore;
use SunnyNath\Bloom\Core\Contracts\RebuildFilter;
use SunnyNath\Bloom\Core\Exceptions\FilterAlreadyExists;
use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\IncompatibleConfiguration;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedCapability;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

final readonly class RedisBloomStore implements ClearFilter, ConditionalLifecycle, DeleteFilter, FilterDiscovery, FilterStore, RebuildFilter
{
    public const FORMAT = 'redisbloom-v1';

    private NativeConnection $connection;

    public function __construct(object $client, public RedisBloomStoreOptions $options = new RedisBloomStoreOptions)
    {
        $this->connection = new NativeConnection($client, $options);
    }

    public function verify(FilterName $name): RedisBloomInfo
    {
        return RedisBloomInfo::parse($name, $this->connection->run('open', $name->value));
    }

    public function open(FilterName $name): RedisBloomFilter
    {
        return new RedisBloomFilter($this->connection, $this->verify($name));
    }

    public function exists(FilterName $name): bool
    {
        try {
            $this->verify($name);

            return true;
        } catch (FilterNotFound) {
            return false;
        }
    }

    public function names(): array
    {
        $names = $this->connection->run('names');
        sort($names, SORT_STRING);

        return array_map(static fn (string $n) => new FilterName($n), $names);
    }

    public function createCounting(FilterName $name, CountingFilterOptions $options = new CountingFilterOptions): never
    {
        throw new UnsupportedCapability('Native RedisBloom does not support portable counting.');
    }

    public function create(FilterName $name, FilterOptions $options = new FilterOptions): RedisBloomFilter
    {
        return $this->resolve($name, $options, true);
    }

    public function getOrCreate(FilterName $name, FilterOptions $options = new FilterOptions): RedisBloomFilter
    {
        return $this->resolve($name, $options, false);
    }

    private function resolve(FilterName $name, FilterOptions $options, bool $exclusive): RedisBloomFilter
    {
        $this->options->validate($options);
        $body = RedisBloomInfo::descriptor($name, $options, $this->options->growth, bin2hex(random_bytes(16)));
        $reply = $this->connection->run('create', $name->value, next: $body);
        if (($reply[6] ?? null) === 'existing') {
            array_pop($reply);
            if ($exclusive) {
                throw new FilterAlreadyExists;
            }
        }
        $head = RedisBloomInfo::parse($name, $reply);
        if ($head->requested != $options || $head->expansion !== $this->options->growth) {
            throw new IncompatibleConfiguration;
        }

        return new RedisBloomFilter($this->connection, $head);
    }

    public function delete(FilterName $name): void
    {
        $this->connection->run('delete', $name->value);
    }

    public function clear(FilterName $name): void
    {
        $this->replace($name, null);
    }

    public function rebuild(FilterName $name, iterable $values): void
    {
        $this->replace($name, $values);
    }

    /** @param iterable<mixed>|null $values */
    private function replace(FilterName $name, ?iterable $values, ?RedisBloomInfo $expected = null): void
    {
        $h = $expected ?? $this->verify($name);
        $this->options->validate($h->requested);
        $next = RedisBloomInfo::descriptor($name, $h->requested, $h->expansion, bin2hex(random_bytes(16)));
        $args = [$name->value, $h->body(), $expected === null ? $h->revision : '', $next];
        if ($values === null) {
            $this->connection->run('clear', ...$args);

            return;
        }
        $this->connection->run('begin', ...$args);
        foreach ($this->connection->blocks($values) as $block) {
            $this->connection->flags('fill', $h, $block, $next);
        }
        $this->connection->run('commit', ...$args);
    }

    private function original(Filter $filter): RedisBloomInfo
    {
        if (! $filter instanceof RedisBloomFilter) {
            throw new StaleFilterHandle;
        }

        return $filter->originalFor($this->connection);
    }

    public function clearIfCurrent(Filter $filter): void
    {
        $head = $this->original($filter);
        $this->replace($head->name, null, $head);
    }

    public function deleteIfCurrent(Filter $filter): void
    {
        $head = $this->original($filter);
        $this->connection->run('delete', $head->name->value, $head->body());
    }
}
