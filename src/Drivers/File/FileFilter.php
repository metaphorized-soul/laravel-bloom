<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File;

use SunnyNath\Bloom\Core\Algorithms\PortableKernel;
use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Core\Enums\Capability;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\MemoryLimitExceeded;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedCapability;
use SunnyNath\Bloom\Core\Storage\CountingLayout;
use SunnyNath\Bloom\Core\Storage\ScalableLayout;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;
use SunnyNath\Bloom\Core\ValueObjects\FilterInfo;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterStatistics;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterStatistics;

readonly class FileFilter implements Filter
{
    private const MAX_PAGES = 512;

    /** @internal */
    final public function __construct(protected Disk $disk, private FilterName $name, private string $generation, private FilterDimensions|ScalableLayout|CountingLayout|null $dimensions = null) {}

    final protected function head(): Manifest
    {
        $dir = $this->disk->folder($this->name);
        if (! file_exists($dir) && ! is_link($dir)) {
            throw new StaleFilterHandle;
        }
        $head = Manifest::load($this->disk, $dir, $this->generation, $this->dimensions);
        if ($head->generation !== $this->generation || $head->name->value !== $this->name->value) {
            throw new StaleFilterHandle;
        }

        return $head;
    }

    public function info(): FilterInfo
    {
        return $this->disk->locked(false, fn () => new FilterInfo($this->name, $this->head()->dimensions->options, Capability::Clear, Capability::Delete, Capability::Rebuild, ...($this instanceof CountingFileFilter ? [Capability::Remove] : [])));
    }

    public function scalableStatistics(): ?ScalableFilterStatistics
    {
        return $this->disk->locked(false, function () {
            $h = $this->head();
            $layout = $h->dimensions;

            return $layout instanceof ScalableLayout ? Pages::run($this->disk, $h, false, static fn (Pages $p) => $layout->stats($p->read([0])[0])) : null;
        });
    }

    public function statistics(): FilterStatistics
    {
        return $this->disk->locked(false, function () {
            $head = $this->head();

            if (($head->dimensions instanceof ScalableLayout || $head->dimensions instanceof CountingLayout)) {
                throw new UnsupportedCapability;
            }

            return Pages::run($this->disk, $head, false, static fn (Pages $pages) => new FilterStatistics($head->dimensions, $pages->occupiedBitCount(), 'typed-v1'));
        });
    }

    /** @param list<mixed> $values
     * @return ($write is true ? list<Insertion> : list<Membership>)
     */
    private function block(array $values, bool $write): array
    {
        return $this->disk->locked($write, function () use ($values, $write) {
            $head = $this->head();

            $layout = $head->dimensions;
            if ($layout instanceof CountingLayout) {
                throw new UnsupportedCapability;
            }
            if ($layout instanceof ScalableLayout) {
                return Pages::run($this->disk, $head, $write, static fn (Pages $p) => [$layout->operate($p->read([0])[0], $values[0], $write, $p->read(...), $p->replace(...))]);
            }
            $pages = min($head->count(), count($values) * $layout->hashCount);
            $limit = ini_parse_quantity((string) ini_get('memory_limit'));
            // Reserve 10 KiB per cached page plus 4 MiB for tables, arrays and transient copies.
            if ($pages > self::MAX_PAGES || ($limit > 0 && $limit - memory_get_usage(true) < 4194304 + $pages * 10240)) {
                throw new MemoryLimitExceeded('Insufficient working memory for file membership block.');
            }

            return Pages::run($this->disk, $head, $write, static function (Pages $pages) use ($layout, $values, $write) {
                $kernel = new PortableKernel($layout, $pages);

                return $write ? array_map($kernel->add(...), $values) : array_map($kernel->check(...), $values);
            });
        });
    }

    public function add(mixed $value): Insertion
    {
        return $this->block([$value], true)[0];
    }

    public function check(mixed $value): Membership
    {
        return $this->block([$value], false)[0];
    }

    public function mightContain(mixed $value): bool
    {
        return $this->check($value)->mightContain();
    }

    /** @param iterable<mixed> $values
     * @return ($write is true ? list<Insertion> : list<Membership>)
     */
    private function batch(iterable $values, bool $write): array
    {

        $size = $this->disk->locked(false, function (): int {
            $head = $this->head();
            if (($head->dimensions instanceof ScalableLayout || $head->dimensions instanceof CountingLayout)) {
                return 1;
            }
            $size = $this->disk->options->batchSize;

            return $head->count() <= self::MAX_PAGES ? $size : min($size, intdiv(self::MAX_PAGES, $head->dimensions->hashCount));
        });
        $buffer = $results = [];
        foreach ($values as $value) {
            if (! is_int($value) && ! is_string($value)) {
                if ($write && $buffer) {
                    $this->block($buffer, true);
                }
                throw new \InvalidArgumentException('Expected an integer or string.');
            }
            $buffer[] = $value;
            if (count($buffer) === $size) {
                array_push($results, ...$this->block($buffer, $write));
                $buffer = [];
            }
        }
        if ($buffer) {
            array_push($results, ...$this->block($buffer, $write));
        } else {
            $this->info();
        }

        return $results;
    }

    public function addMany(iterable $values): array
    {
        return $this->batch($values, true);
    }

    public function checkMany(iterable $values): array
    {
        return $this->batch($values, false);
    }

    public function mightContainMany(iterable $values): array
    {
        return array_map(static fn (Membership $m) => $m->mightContain(), $this->checkMany($values));
    }

    /** @internal
     * @return array{FilterName,string} */
    final public function originalFor(Disk $owner): array
    {
        if ($this->disk !== $owner) {
            throw new StaleFilterHandle;
        }

        return [$this->name, $this->generation];
    }
}
