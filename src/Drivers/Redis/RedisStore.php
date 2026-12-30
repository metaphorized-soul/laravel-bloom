<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Redis;

use SunnyNath\Bloom\Core\Algorithms\FilterSizer;
use SunnyNath\Bloom\Core\Algorithms\PortableKernel;
use SunnyNath\Bloom\Core\Contracts\ClearFilter;
use SunnyNath\Bloom\Core\Contracts\ConditionalLifecycle;
use SunnyNath\Bloom\Core\Contracts\CountingCreation;
use SunnyNath\Bloom\Core\Contracts\DeleteFilter;
use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Core\Contracts\FilterDiscovery;
use SunnyNath\Bloom\Core\Contracts\FilterStore;
use SunnyNath\Bloom\Core\Contracts\RebuildFilter;
use SunnyNath\Bloom\Core\Contracts\ScalableCreation;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\FilterAlreadyExists;
use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\IncompatibleConfiguration;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Storage\BinaryBitSet;
use SunnyNath\Bloom\Core\Storage\CountingLayout;
use SunnyNath\Bloom\Core\Storage\ScalableLayout;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;

final readonly class RedisStore implements ClearFilter, ConditionalLifecycle, CountingCreation, DeleteFilter, FilterDiscovery, FilterStore, RebuildFilter, ScalableCreation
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
        $filter = $this->handle($this->current($name));
        if ($filter instanceof CountingRedisFilter) {
            $filter->countingStatistics();
        }

        return $filter;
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

    public function createScalable(FilterName $name, ScalableFilterOptions $options = new ScalableFilterOptions): RedisFilter
    {
        return $this->resolve($name, $options->initial, true, new ScalableLayout($options, $this->options->maxFilterBytes));
    }

    public function create(FilterName $name, FilterOptions $options = new FilterOptions): RedisFilter
    {
        return $this->resolve($name, $options, true);
    }

    public function getOrCreate(FilterName $name, FilterOptions $options = new FilterOptions): RedisFilter
    {
        return $this->resolve($name, $options, false);
    }

    private function handle(RedisManifest $head): RedisFilter
    {
        return $head->dimensions instanceof CountingLayout ? new CountingRedisFilter($this->connection, $this->options, $head) : new RedisFilter($this->connection, $this->options, $head);
    }

    public function createCounting(FilterName $name, CountingFilterOptions $options = new CountingFilterOptions): CountingRedisFilter
    {
        $layout = new CountingLayout($options, $this->options->maxFilterBytes);
        $handle = $this->resolve($name, $layout->options, true, $layout);
        if (! $handle instanceof CountingRedisFilter) {
            throw new \LogicException;
        }

        return $handle;
    }

    private function resolve(FilterName $name, FilterOptions $options, bool $exclusive, CountingLayout|ScalableLayout|null $layout = null): RedisFilter
    {
        $image = $layout?->image() ?? '';
        $next = new RedisManifest($this->options, $name, $layout ?? FilterSizer::calculate($options), RedisManifest::nonce(), $layout instanceof CountingLayout ? CountingLayout::revision($image) : RedisManifest::nonce());
        $result = $this->connection->run($this->options, 'create', $name->value, data: $next->body, next: $next->revision, bytes: $image);
        $head = RedisManifest::parse($this->options, $result[0] ?? '', $result[1] ?? '', $name);
        if (isset($result[2]) && $exclusive) {
            throw new FilterAlreadyExists;
        }
        if (($layout === null && ($head->dimensions instanceof ScalableLayout || $head->dimensions instanceof CountingLayout)) || $head->dimensions->options != $options) {
            throw new IncompatibleConfiguration;
        }

        return $this->handle($head);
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
        $h = $this->current($name);
        if (($h->dimensions instanceof ScalableLayout || $h->dimensions instanceof CountingLayout)) {
            $reply = $this->connection->run($this->options, 'stats', $name->value, $h->body);
            $data = $reply[0];
            if ($h->dimensions instanceof CountingLayout && CountingLayout::revision($data) !== ($reply[1] ?? null)) {
                throw new CorruptFilter('Revision mismatch or changed during verification.');
            }
            $h->dimensions->verify(static fn (int $i) => substr($data, $i * 4096, 4096));

            return;
        }
        $this->connection->run($this->options, 'verify', $name->value, $h->body);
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
        if (($head->dimensions instanceof ScalableLayout || $head->dimensions instanceof CountingLayout)) {
            $this->replace($head, $head->dimensions->image($values));

            return;
        }
        $set = BinaryBitSet::create($head->dimensions->bitCount, $this->options->maxFilterBytes);
        $kernel = new PortableKernel($head->dimensions, $set);
        foreach ($values as $value) {
            $kernel->add($value);
        }
        $this->replace($head, $set->bytes());
    }

    private function replace(RedisManifest $head, string $bytes, bool $clear = false): void
    {
        if ($bytes === '' && ($head->dimensions instanceof ScalableLayout || $head->dimensions instanceof CountingLayout)) {
            $bytes = $head->dimensions->image();
        }
        $next = new RedisManifest($this->options, $head->name, $head->dimensions, RedisManifest::nonce(), $head->dimensions instanceof CountingLayout ? CountingLayout::revision($bytes) : RedisManifest::nonce());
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
