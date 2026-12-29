<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Core\Storage\BinaryBitSet;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryGeneration;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;

require dirname(__DIR__, 2).'/vendor/autoload.php';

function milliseconds(Closure $work): float
{
    $start = hrtime(true);
    $work();

    return (hrtime(true) - $start) / 1e6;
}

/** @return list<int> */
function rates(Filter $filter): array
{
    $values = range(0, 999);
    $add = milliseconds(static function () use ($filter, $values) {
        foreach ($values as $i) {
            $filter->add($i);
        }
    });
    $present = milliseconds(static function () use ($filter, $values) {
        foreach ($values as $i) {
            if (! $filter->mightContain($i)) {
                throw new RuntimeException('Missing member');
            }
        }
    });
    $negative = [];
    for ($i = 1000; count($negative) < 1000 && $i < 4000; $i++) {
        if (! $filter->mightContain($i)) {
            $negative[] = $i;
        }
    }
    if (count($negative) !== 1000) {
        throw new RuntimeException('Insufficient negative probes');
    }
    $unseen = milliseconds(static function () use ($filter, $negative) {
        foreach ($negative as $i) {
            if ($filter->mightContain($i)) {
                throw new RuntimeException('Negative probe changed');
            }
        }
    });
    $batch = milliseconds(static function () use ($filter, $values) {
        $filter->addMany($values);
    });

    return array_map(static fn (float $ms): int => (int) round(1000000 / $ms), [$add, $present, $unseen, $batch]);
}

/** Observe payload lifetime without retaining the engine.
 * @return WeakReference<BinaryBitSet>
 */
function observePayload(MemoryStore $store): WeakReference
{
    $registry = (new ReflectionProperty($store, 'registry'))->getValue($store);
    if (! is_array($registry)) {
        throw new RuntimeException('Missing registry');
    }
    $generation = reset($registry);
    if (! $generation instanceof MemoryGeneration || $generation->engine === null) {
        throw new RuntimeException('Missing generation');
    }
    $storage = (new ReflectionProperty($generation->engine, 'storage'))->getValue($generation->engine);
    if (! $storage instanceof BinaryBitSet) {
        throw new RuntimeException('Missing payload');
    }

    return WeakReference::create($storage);
}

/** @return list<int|float> */
function measureStore(int $capacity): array
{
    $n = new FilterName('measure');
    $o = new FilterOptions(['capacity' => $capacity]);
    $base = memory_get_usage();
    $start = hrtime(true);
    $direct = StandardBloomFilter::create($n, $o);
    $directMs = (hrtime(true) - $start) / 1e6;
    $directBytes = memory_get_usage() - $base;
    $directRates = rates($direct);
    unset($direct);
    $base = memory_get_usage();
    $s = new MemoryStore;
    $start = hrtime(true);
    $f = $s->create($n, $o);
    $create = (hrtime(true) - $start) / 1e6;
    $storeBytes = memory_get_usage() - $base;
    $active = $s->activeBytes();
    $handleRates = rates($f);
    $base = memory_get_usage();
    $handles = [];
    $start = hrtime(true);
    for ($i = 0; $i < 1000; $i++) {
        $handles[] = $s->open($n);
    }
    $open = (hrtime(true) - $start) / 1e6;
    $handleBytes = memory_get_usage() - $base;
    if ($s->activeBytes() !== $active || ! $handles[999]->mightContain(1)) {
        throw new RuntimeException('Handle sharing failed');
    }
    $resolve = milliseconds(static function () use ($s, $n, $o) {
        for ($i = 0; $i < 1000; $i++) {
            $s->getOrCreate($n, $o);
        }
    });
    $old = observePayload($s);
    $clear = milliseconds(static function () use ($s, $n) {
        $s->clear($n);
    });
    if ($old->get() !== null) {
        throw new RuntimeException('Clear retained payload');
    }
    $pending = 0;
    $source = static function () use ($s, &$pending): Generator {
        $pending = $s->reservedBytes();
        for ($i = 0; $i < 1000; $i++) {
            yield $i;
        }
    };
    memory_reset_peak_usage();
    $base = memory_get_usage();
    $rebuild = milliseconds(static function () use ($s, $n, $source) {
        $s->rebuild($n, $source());
    });
    $peak = memory_get_peak_usage() - $base;
    if ($pending !== $active || $s->reservedBytes() !== 0) {
        throw new RuntimeException('Reservation mismatch');
    }
    for ($i = 0; $i < 25; $i++) {
        $handles[] = $s->open($n);
        $old = observePayload($s);
        $s->rebuild($n, [$i]);
        if ($old->get() !== null) {
            throw new RuntimeException('Rebuild retained payload');
        }
    }
    $old = observePayload($s);
    $delete = milliseconds(static function () use ($s, $n) {
        $s->delete($n);
    });
    if ($old->get() !== null || $s->activeBytes() !== 0) {
        throw new RuntimeException('Delete retained payload');
    }

    return [$capacity, $active, $directMs, $create, $directBytes, $storeBytes, $open, $resolve, $handleBytes, $clear, $rebuild, $pending, $peak, $delete, ...$directRates, ...$handleRates];
}
measureStore(1000);
foreach ([1000, 100000, 1000000] as $n) {
    $rows = [];
    for ($trial = 0; $trial < 5; $trial++) {
        $rows[] = measureStore($n);
    }
    $median = [];
    foreach (array_keys($rows[0]) as $key) {
        $values = array_column($rows, $key);
        sort($values);
        $median[] = round($values[2], 5);
    }
    echo implode(' ', $median).PHP_EOL;
}
