<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Redis;

use SunnyNath\Bloom\Core\Algorithms\FilterSizer;
use SunnyNath\Bloom\Core\Algorithms\PortableKernel;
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
use SunnyNath\Bloom\Core\Storage\BinaryBitSet;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

final readonly class RedisStore implements ClearFilter, ConditionalLifecycle, DeleteFilter, FilterDiscovery, FilterStore, RebuildFilter
{
    public const FORMAT = 'redis-v1';

    private RedisConnection $connection;

    public function __construct(object $client, public RedisStoreOptions $options = new RedisStoreOptions)
    {
        $this->connection = $client instanceof RedisConnection ? $client : new RedisConnection($client);
    }

    private function current(FilterName $name): RedisManifest
    {
        $result = $this->connection->run($this->options, 'open', $name->value);

        return RedisManifest::parse($this->options, $result[0] ?? '', $result[1] ?? '', $name);
    }

    public function open(FilterName $name): RedisFilter
    {
        return new RedisFilter($this->connection, $this->options, $this->current($name));
    }

    public function exists(FilterName $name): bool
    {
        try {
            $this->current($name);

            return true;
        } catch (FilterNotFound) {
            return false;
        }
    }

    public function create(FilterName $name, FilterOptions $options = new FilterOptions): RedisFilter
    {
        return $this->resolve($name, $options, true);
    }

    public function getOrCreate(FilterName $name, FilterOptions $options = new FilterOptions): RedisFilter
    {
        return $this->resolve($name, $options, false);
    }

    private function resolve(FilterName $name, FilterOptions $options, bool $exclusive): RedisFilter
    {
        $next = new RedisManifest($this->options, $name, FilterSizer::calculate($options), RedisManifest::nonce(), RedisManifest::nonce());
        $result = $this->connection->run($this->options, 'create', $name->value, data: $next->body, next: $next->revision);
        $head = RedisManifest::parse($this->options, $result[0] ?? '', $result[1] ?? '', $name);
        if (isset($result[2]) && $exclusive) {
            throw new FilterAlreadyExists;
        }
        if ($head->dimensions->options != $options) {
            throw new IncompatibleConfiguration;
        }

        return new RedisFilter($this->connection, $this->options, $head);
    }

    public function names(): array
    {
        $names = [];
        foreach ($this->connection->run($this->options, 'names') as $record) {
            $names[] = RedisManifest::parse($this->options, substr($record, 0, -32), substr($record, -32))->name;
        }
        usort($names, static fn (FilterName $a, FilterName $b) => strcmp($a->value, $b->value));

        return $names;
    }

    public function verifyScope(): void
    {
        foreach ($this->connection->run($this->options, 'scope') as $record) {
            RedisManifest::parse($this->options, substr($record, 0, -32), substr($record, -32));
        }
    }

    public function verify(FilterName $name): void
    {
        $this->connection->run($this->options, 'verify', $name->value, $this->current($name)->body);
    }

    public function clear(FilterName $name): void
    {
        $this->replace($this->current($name), '');
    }

    public function delete(FilterName $name): void
    {
        $this->connection->run($this->options, 'delete', $name->value, $this->current($name)->body);
    }

    public function rebuild(FilterName $name, iterable $values): void
    {
        $head = $this->current($name);
        $set = BinaryBitSet::create($head->dimensions->bitCount, $this->options->maxFilterBytes);
        $kernel = new PortableKernel($head->dimensions, $set);
        foreach ($values as $value) {
            $kernel->add($value);
        }
        $this->replace($head, $set->bytes());
    }

    private function replace(RedisManifest $head, string $bytes, bool $clear = false): void
    {
        $next = new RedisManifest($this->options, $head->name, $head->dimensions, RedisManifest::nonce(), RedisManifest::nonce());
        $this->connection->run($this->options, $clear ? 'clear' : 'replace', $head->name->value, $head->body, $head->revision, $next->body, $next->revision, $bytes);
    }

    private function original(Filter $filter): RedisManifest
    {
        if (! $filter instanceof RedisFilter) {
            throw new StaleFilterHandle;
        }

        return $filter->originalFor($this->connection);
    }

    public function clearIfCurrent(Filter $filter): void
    {
        $head = $this->original($filter);
        $this->replace($head, '', true);
    }

    public function deleteIfCurrent(Filter $filter): void
    {
        $head = $this->original($filter);
        $this->connection->run($this->options, 'delete', $head->name->value, $head->body);
    }
}
