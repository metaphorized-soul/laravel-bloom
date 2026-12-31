<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Database;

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
use SunnyNath\Bloom\Core\ValueObjects\FilterInfo;
use SunnyNath\Bloom\Core\ValueObjects\FilterStatistics;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterStatistics;

readonly class DatabaseFilter implements Filter
{
    private const MAX_PAGES = 256;

    /** @internal */
    final public function __construct(protected DatabaseTransaction $tx, protected DatabaseManifest $original) {}

    final protected function head(): DatabaseManifest
    {
        return $this->tx->current($this->original->name, $this->original->generation);
    }

    public function info(): FilterInfo
    {
        return $this->tx->run(false, fn () => new FilterInfo($this->original->name, $this->head()->dimensions->options, Capability::Clear, Capability::Delete, Capability::Rebuild, ...($this instanceof CountingDatabaseFilter ? [Capability::Remove] : [])));
    }

    public function scalableStatistics(): ?ScalableFilterStatistics
    {
        return $this->tx->run(false, function () {
            $head = $this->head();

            return $head->dimensions instanceof ScalableLayout ? $head->dimensions->stats((new DatabasePages($this->tx, $head))->read([0])[0]) : null;
        });
    }

    public function statistics(): FilterStatistics
    {
        return $this->tx->run(false, function () {
            $head = $this->head();

            if (($head->dimensions instanceof ScalableLayout || $head->dimensions instanceof CountingLayout)) {
                throw new UnsupportedCapability;
            }

            return new FilterStatistics($head->dimensions, (new DatabasePages($this->tx, $head))->verify(), 'typed-v1');
        });
    }

    /** @param list<mixed> $values
     * @return ($write is true ? list<Insertion> : list<Membership>) */
    private function block(array $values, bool $write): array
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0 && $limit - memory_get_usage(true) < 4194304 + 16384 * min($this->original->count, count($values) * (($this->original->dimensions instanceof ScalableLayout || $this->original->dimensions instanceof CountingLayout) ? 1 : $this->original->dimensions->hashCount))) {
            throw new MemoryLimitExceeded('Insufficient database batch headroom.');
        }

        return $this->tx->run($write, function () use ($values, $write) {
            $head = $this->head();
            $pages = new DatabasePages($this->tx, $head);
            if ($head->dimensions instanceof CountingLayout) {
                throw new UnsupportedCapability;
            }
            if ($head->dimensions instanceof ScalableLayout) {
                $result = $head->dimensions->operate($pages->read([0])[0], $values[0], $write, $pages->read(...), $pages->replace(...));
                if ($write) {
                    (new DatabaseManifest($head->name, $head->dimensions, $head->generation, DatabaseManifest::nonce()))->save($this->tx, false);
                }

                return [$result];
            }
            $kernel = new PortableKernel($head->dimensions, $pages);
            $indices = $masks = [];
            foreach ($values as $value) {
                $mask = $kernel->positions($value);
                $masks[] = $mask;
                foreach ($mask as $bit) {
                    $indices[intdiv($bit, 32768)] = true;
                }
            }
            $pages->load(array_keys($indices));
            if (! $write) {
                return array_map(static fn (array $mask) => $pages->testAll($mask) ? Membership::PossiblyPresent : Membership::DefinitelyAbsent, $masks);
            }
            $results = array_map(static fn (array $mask) => $pages->setMany($mask) ? Insertion::Changed : Insertion::Unchanged, $masks);
            $pages->flush();
            (new DatabaseManifest($head->name, $head->dimensions, $head->generation, DatabaseManifest::nonce()))->save($this->tx, false);

            return $results;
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
        $this->info();
        if (($this->original->dimensions instanceof ScalableLayout || $this->original->dimensions instanceof CountingLayout)) {
            $size = 1;
        } else {
            $size = min($this->tx->options->batchSize, intdiv(4096, $this->original->dimensions->hashCount));
            if ($this->original->count > self::MAX_PAGES) {
                $size = min($size, intdiv(self::MAX_PAGES, $this->original->dimensions->hashCount));
            }
        }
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

    /** @internal */
    final public function originalFor(DatabaseTransaction $owner): DatabaseManifest
    {
        if ($this->tx !== $owner) {
            throw new StaleFilterHandle;
        }

        return $this->original;
    }
}
