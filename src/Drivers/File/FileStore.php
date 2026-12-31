<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File;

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
use SunnyNath\Bloom\Core\Exceptions\FilterAlreadyExists;
use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\IncompatibleConfiguration;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\Storage\BinaryBitSet;
use SunnyNath\Bloom\Core\Storage\CountingLayout;
use SunnyNath\Bloom\Core\Storage\ScalableLayout;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;

final readonly class FileStore implements ClearFilter, ConditionalLifecycle, CountingCreation, DeleteFilter, FilterDiscovery, FilterStore, RebuildFilter, ScalableCreation
{
    public const FORMAT = 'file-v1';

    private Disk $disk;

    public function __construct(public FileStoreOptions $options)
    {
        $this->disk = new Disk($options);
    }

    /**
     * @throws InvalidConfiguration
     * @throws StorageFailure
     */
    public function createScalable(FilterName $name, ScalableFilterOptions $options = new ScalableFilterOptions): FileFilter
    {
        return $this->resolve($name, $options->initial, true, new ScalableLayout($options, $this->options->maxFilterBytes));
    }

    /** @throws InvalidConfiguration
     * @throws StorageFailure */
    public function create(FilterName $name, FilterOptions $options = new FilterOptions): FileFilter
    {
        return $this->resolve($name, $options, true);
    }

    public function getOrCreate(FilterName $name, FilterOptions $options = new FilterOptions): FileFilter
    {
        return $this->resolve($name, $options, false);
    }

    public function open(FilterName $name): FileFilter
    {
        return $this->disk->locked(false, fn () => $this->handle($this->current($name)));
    }

    private function handle(Manifest $head): FileFilter
    {
        return $head->dimensions instanceof CountingLayout ? new CountingFileFilter($this->disk, $head->name, $head->generation, $head->dimensions) : new FileFilter($this->disk, $head->name, $head->generation, $head->dimensions);
    }

    public function createCounting(FilterName $name, CountingFilterOptions $options = new CountingFilterOptions): CountingFileFilter
    {
        $layout = new CountingLayout($options, $this->options->maxFilterBytes);
        $handle = $this->resolve($name, $layout->options, true, $layout);
        if (! $handle instanceof CountingFileFilter) {
            throw new \LogicException;
        }

        return $handle;
    }

    private function resolve(FilterName $name, FilterOptions $options, bool $exclusive, CountingLayout|ScalableLayout|null $layout = null): FileFilter
    {
        return $this->disk->locked(true, function () use ($name, $options, $exclusive, $layout) {
            $folder = $this->disk->folder($name);
            if ($this->present($folder)) {
                $head = $this->current($name);
                if ($exclusive) {
                    throw new FilterAlreadyExists;
                }
                if (($head->dimensions instanceof ScalableLayout || $head->dimensions instanceof CountingLayout) || $head->dimensions->options != $options) {
                    throw new IncompatibleConfiguration;
                }
            } else {
                if (count($this->entries()) >= $this->options->maxFilters) {
                    throw new InvalidConfiguration('Scope filter limit reached.');
                }
                $d = $layout ?? FilterSizer::calculate($options);
                $image = $layout?->image() ?? BinaryBitSet::create($d->bitCount, $this->options->maxFilterBytes)->bytes();
                $head = new Manifest($name, $d, random_bytes(16), 0);
                $stage = $this->disk->dir.'/stage';
                $this->cleanup($stage);
                Disk::ok(mkdir($stage, 0700));
                Pages::build($head, $stage, $image);
                $head->publish($this->disk, $stage);
                Disk::ok(rename($stage, $folder));
            }

            return $this->handle($head);
        });
    }

    private function present(string $folder): bool
    {
        if (is_link($folder)) {
            throw new StorageFailure('Redirected filter refused.');
        }
        if (file_exists($folder)) {
            return true;
        }

        return in_array(basename($folder), $this->entries(), true);
    }

    /** @return list<string> */
    private function entries(): array
    {
        $entries = scandir($this->disk->dir);
        if (! $entries) {
            throw new StorageFailure('Cannot list Bloom scope.');
        }

        return array_values(array_diff($entries, ['.', '..', 'scope.lock', 'stage']));
    }

    public function verify(FilterName $name): void
    {
        $this->disk->locked(false, fn () => $this->current($name, true));
    }

    private function current(FilterName $name, bool $full = false): Manifest
    {
        $folder = $this->disk->folder($name);
        if (! $this->present($folder)) {
            throw new FilterNotFound;
        }
        $head = Manifest::load($this->disk, $folder);
        if ($head->name->value !== $name->value) {
            throw new StorageFailure('Filter identity mismatch.');
        }
        Pages::run($this->disk, $head, false, static function (Pages $pages) use ($full, $head) {
            if ($full) {
                $pages->verify();
            } elseif ($head->dimensions instanceof ScalableLayout || $head->dimensions instanceof CountingLayout) {
                // Open has no subsequent layout operation to validate the control page.
                $head->dimensions->stats($pages->read([0])[0]);
            }
        });

        return $head;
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

    public function names(): array
    {
        return $this->disk->locked(false, function () {
            $names = [];
            foreach ($this->entries() as $entry) {
                if (! preg_match('/^f[0-9a-f]{32}$/D', $entry)) {
                    throw new StorageFailure('Unexpected file in Bloom scope.');
                }
                $head = Manifest::load($this->disk, $this->disk->dir.'/'.$entry);
                Pages::run($this->disk, $head, false, static function (Pages $pages) {
                    $pages->verify();
                });
                $names[] = $head->name;
            }
            usort($names, static fn (FilterName $a, FilterName $b) => strcmp($a->value, $b->value));

            return $names;
        });
    }

    private function cleanup(string $stage): void
    {
        clearstatcache(true);
        if (! file_exists($stage) && ! is_link($stage)) {
            return;
        }
        Disk::directory($stage);
        $entries = scandir($stage);
        if (! $entries || array_diff($entries, ['.', '..', 'head', 'pending', '0', '1'])) {
            throw new StorageFailure('Unrecognized staging contents.');
        }
        // An interrupted create or delete can leave a complete head. Check ownership before reclaiming it.
        if (Disk::regular($stage.'/head')) {
            Manifest::load($this->disk, $stage);
        }
        foreach (['head', 'pending', '0', '1'] as $file) {
            Disk::remove($stage.'/'.$file);
        }
        Disk::ok(rmdir($stage));
    }

    public function delete(FilterName $name): void
    {
        $this->remove($name, null);
    }

    private function remove(FilterName $name, ?string $generation): void
    {
        $this->disk->locked(true, function () use ($name, $generation) {
            $this->expected($name, $generation);
            $stage = $this->disk->dir.'/stage';
            $this->cleanup($stage);
            Disk::ok(rename($this->disk->folder($name), $stage));
            $this->cleanup($stage);
        });
    }

    public function clear(FilterName $name): void
    {
        $this->rebuild($name, []);
    }

    public function rebuild(FilterName $name, iterable $values): void
    {
        $this->build($name, $values, null);
    }

    private function expected(FilterName $name, ?string $generation): Manifest
    {
        try {
            $head = $this->current($name, true);
        } catch (FilterNotFound $e) {
            throw $generation === null ? $e : new StaleFilterHandle;
        }
        if ($generation !== null && $head->generation !== $generation) {
            throw new StaleFilterHandle;
        }

        return $head;
    }

    /** @param iterable<mixed> $values */
    private function build(FilterName $name, iterable $values, ?string $generation): void
    {
        $old = $this->disk->locked(false, fn () => $this->expected($name, $generation));
        $d = $old->dimensions;
        if (($d instanceof ScalableLayout || $d instanceof CountingLayout)) {
            $image = $d->image($values);
        } else {
            $bits = BinaryBitSet::create($d->bitCount, $this->options->maxFilterBytes);
            $kernel = new PortableKernel($d, $bits);
            foreach ($values as $value) {
                $kernel->add($value);
            }
            $image = $bits->bytes();
        }
        $this->disk->locked(true, function () use ($name, $old, $image, $generation) {
            try {
                $current = $this->expected($name, $generation);
            } catch (FilterNotFound $e) {
                throw new LifecycleConflict('Filter removed during rebuild.', 0, $e);
            }
            if ($current->generation !== $old->generation || $current->revision !== $old->revision) {
                throw new LifecycleConflict('Filter changed during rebuild.');
            }
            $folder = $this->disk->folder($name);
            $head = new Manifest($name, $old->dimensions, random_bytes(16), 1 - $old->bank);
            Pages::build($head, $folder, $image);
            // Rename can commit even when publication throws. Never guess which bank survived.
            $head->publish($this->disk, $folder);
            Disk::remove($folder.'/'.$old->bank);
        });
    }

    /** @return array{FilterName,string} */
    private function original(Filter $filter): array
    {
        if (! $filter instanceof FileFilter) {
            throw new StaleFilterHandle;
        }

        return $filter->originalFor($this->disk);
    }

    public function clearIfCurrent(Filter $filter): void
    {
        [$name, $generation] = $this->original($filter);
        $this->build($name, [], $generation);
    }

    public function deleteIfCurrent(Filter $filter): void
    {
        [$name, $generation] = $this->original($filter);
        $this->remove($name, $generation);
    }
}
