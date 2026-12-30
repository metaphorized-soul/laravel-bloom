<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Database;

use PDO;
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
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Storage\BinaryBitSet;
use SunnyNath\Bloom\Core\Storage\CountingLayout;
use SunnyNath\Bloom\Core\Storage\ScalableLayout;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;

final readonly class DatabaseStore implements ClearFilter, ConditionalLifecycle, CountingCreation, DeleteFilter, FilterDiscovery, FilterStore, RebuildFilter, ScalableCreation
{
    public const FORMAT = 'database-v1';

    private DatabaseTransaction $tx;

    public function __construct(PDO $pdo, public DatabaseStoreOptions $options = new DatabaseStoreOptions)
    {
        $this->tx = new DatabaseTransaction($pdo, $options);
    }

    public function open(FilterName $name): DatabaseFilter
    {
        return $this->tx->run(false, fn () => $this->handle($this->tx->current($name)));
    }

    public function exists(FilterName $name): bool
    {
        try {
            $this->open($name);

            return true;
        } catch (FilterNotFound) {
            return false;
        }
    }

    public function createScalable(FilterName $name, ScalableFilterOptions $options = new ScalableFilterOptions): DatabaseFilter
    {
        return $this->resolve($name, $options->initial, true, new ScalableLayout($options, $this->options->maxFilterBytes));
    }

    public function create(FilterName $name, FilterOptions $options = new FilterOptions): DatabaseFilter
    {
        return $this->resolve($name, $options, true);
    }

    public function getOrCreate(FilterName $name, FilterOptions $options = new FilterOptions): DatabaseFilter
    {
        return $this->resolve($name, $options, false);
    }

    private function handle(DatabaseManifest $head): DatabaseFilter
    {
        if ($head->dimensions instanceof CountingLayout) {
            $head->dimensions->stats((new DatabasePages($this->tx, $head))->read([0])[0]);

            return new CountingDatabaseFilter($this->tx, $head);
        }

        return new DatabaseFilter($this->tx, $head);
    }

    public function createCounting(FilterName $name, CountingFilterOptions $options = new CountingFilterOptions): CountingDatabaseFilter
    {
        $layout = new CountingLayout($options, $this->options->maxFilterBytes);
        $handle = $this->resolve($name, $layout->options, true, $layout);
        if (! $handle instanceof CountingDatabaseFilter) {
            throw new \LogicException;
        }

        return $handle;
    }

    private function resolve(FilterName $name, FilterOptions $options, bool $exclusive, CountingLayout|ScalableLayout|null $layout = null): DatabaseFilter
    {
        return $this->tx->run(true, function () use ($name, $options, $exclusive, $layout) {
            try {
                $head = $this->tx->current($name);
                if ($exclusive) {
                    throw new FilterAlreadyExists;
                }
                if (($head->dimensions instanceof ScalableLayout || $head->dimensions instanceof CountingLayout) || $head->dimensions->options != $options) {
                    throw new IncompatibleConfiguration;
                }
            } catch (FilterNotFound) {
                $p = $this->tx->prefix;
                $count = $this->tx->sql("SELECT COUNT(*) FROM {$p}filters WHERE scope_id=?", [$this->options->scope()])->fetchColumn();
                if ((int) $count >= $this->options->maxFilters) {
                    throw new InvalidConfiguration('Database filter count exceeded.');
                }
                $d = $layout ?? FilterSizer::calculate($options);
                if ($d->byteCount > $this->options->maxFilterBytes) {
                    throw new InvalidConfiguration('Database filter too large.');
                }
                $image = $layout?->image();
                $head = new DatabaseManifest($name, $d, DatabaseManifest::nonce(), $d instanceof CountingLayout ? CountingLayout::revision($image ?? '') : DatabaseManifest::nonce());
                $head->save($this->tx, true);
                (new DatabasePages($this->tx, $head))->insert($image);
            }

            return $this->handle($head);
        });
    }

    public function names(): array
    {
        return $this->tx->run(false, function () {
            $p = $this->tx->prefix;
            $stmt = $this->tx->sql("SELECT {$this->tx->columns()} FROM {$p}filters WHERE scope_id=? LIMIT 10001", [$this->options->scope()]);
            $names = [];
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (count($names) >= 10000) {
                    throw new CorruptFilter('Unexpected filter count.');
                }
                $names[] = DatabaseManifest::parse($this->options, $row)->name;
            }
            usort($names, static fn (FilterName $a, FilterName $b) => strcmp($a->value, $b->value));

            return $names;
        });
    }

    public function verify(FilterName $name): void
    {
        $this->tx->run(false, fn () => (new DatabasePages($this->tx, $this->tx->current($name)))->verify());
    }

    public function clear(FilterName $name): void
    {
        $this->replace($name, null, false);
    }

    public function delete(FilterName $name): void
    {
        $this->replace($name, null, true);
    }

    public function rebuild(FilterName $name, iterable $values): void
    {
        $old = $this->tx->run(false, fn () => $this->tx->current($name));
        if (($old->dimensions instanceof ScalableLayout || $old->dimensions instanceof CountingLayout)) {
            $this->replace($name, $old, false, $old->dimensions->image($values));

            return;
        }
        $bits = BinaryBitSet::create($old->dimensions->bitCount, $this->options->maxFilterBytes);
        $kernel = new PortableKernel($old->dimensions, $bits);
        foreach ($values as $v) {
            $kernel->add($v);
        }
        $this->replace($name, $old, false, $bits->bytes());
    }

    private function replace(FilterName $name, ?DatabaseManifest $old, bool $delete, ?string $bytes = null, ?string $generation = null): void
    {
        $this->tx->run(true, function () use ($name, $old, $delete, $bytes, &$generation) {
            try {
                $active = $this->tx->current($name, $generation);
                // A rolled-back lifecycle operation must not retry against a replacement.
                if ($old === null) {
                    $generation ??= $active->generation;
                }
            } catch (FilterNotFound $e) {
                if ($old) {
                    throw new LifecycleConflict('Removed during rebuild.', 0, $e);
                }
                throw $e;
            }
            if ($old && ($old->revision !== $active->revision || $old->generation !== $active->generation)) {
                throw new LifecycleConflict('Changed during rebuild.');
            }
            (new DatabasePages($this->tx, $active))->verify();
            $p = $this->tx->prefix;
            $args = [$this->options->key($name->value)];
            $this->tx->sql("DELETE FROM {$p}pages WHERE filter_id=?", $args);
            if ($active->dimensions instanceof CountingLayout) {
                $this->tx->countingWrite();
            }
            if ($delete) {
                $this->tx->sql("DELETE FROM {$p}filters WHERE filter_id=?", $args);

                return;
            }
            $bytes ??= $active->dimensions instanceof CountingLayout ? $active->dimensions->image() : null;
            $head = new DatabaseManifest($name, $active->dimensions, DatabaseManifest::nonce(), $active->dimensions instanceof CountingLayout ? CountingLayout::revision($bytes ?? '') : DatabaseManifest::nonce());
            $head->save($this->tx, false);
            (new DatabasePages($this->tx, $head))->insert($bytes ?? (($active->dimensions instanceof ScalableLayout || $active->dimensions instanceof CountingLayout) ? $active->dimensions->image() : null));
        });
    }

    private function original(Filter $filter): DatabaseManifest
    {
        if (! $filter instanceof DatabaseFilter) {
            throw new StaleFilterHandle;
        }

        return $filter->originalFor($this->tx);
    }

    public function clearIfCurrent(Filter $filter): void
    {
        $head = $this->original($filter);
        $this->replace($head->name, null, false, generation: $head->generation);
    }

    public function deleteIfCurrent(Filter $filter): void
    {
        $head = $this->original($filter);
        $this->replace($head->name, null, true, generation: $head->generation);
    }
}
