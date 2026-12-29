<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Storage\BinaryBitSet;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$name = new FilterName('diagnostic');

/** @param Closure():void $work */
function elapsed(Closure $work): float
{
    $start = hrtime(true);
    $work();

    return (hrtime(true) - $start) / 1e6;
}
StandardBloomFilter::create($name);
foreach ([1000, 100000, 1000000] as $n) {
    $options = new FilterOptions(['capacity' => $n]);
    $timings = [];
    for ($trial = 0; $trial < 3; $trial++) {
        unset($filter);
        $base = memory_get_usage();
        $start = hrtime(true);
        $filter = StandardBloomFilter::create($name, $options);
        $build = (hrtime(true) - $start) / 1e6;
        $delta = memory_get_usage() - $base;
        $d = $filter->statistics()->dimensions;
        $length = strlen($filter->snapshot());
        if ($length !== $d->byteCount) {
            throw new RuntimeException('Wrong payload length');
        }
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $insert = elapsed(static function () use ($filter) {
            for ($i = 0; $i < 1000; $i++) {
                $filter->add($i);
            }
        });
        $peak = memory_get_peak_usage() - $before;
        $present = elapsed(static function () use ($filter) {
            for ($i = 0; $i < 1000; $i++) {
                if (! $filter->mightContain($i)) {
                    throw new RuntimeException('Missing insertion');
                }
            }
        });
        $unseen = elapsed(static function () use ($filter) {
            for ($i = 1000; $i < 2000; $i++) {
                $filter->mightContain($i);
            }
        });
        $batch = StandardBloomFilter::create($name, $options);
        $values = range(0, 999);
        $bulk = elapsed(static function () use ($batch, $values) {
            $batch->addMany($values);
        });
        unset($batch);
        $set = BinaryBitSet::create($d->bitCount);
        $mutate = elapsed(static function () use ($set) {
            for ($i = 0; $i < 10000; $i++) {
                $set->set($i);
            }
        });
        $count = elapsed(static function () use ($set) {
            for ($i = 0; $i < 100000; $i++) {
                if ($set->occupiedBitCount() !== 10000) {
                    throw new RuntimeException('Incorrect occupied count');
                }
            }
        });
        $snapshot = $set->bytes();
        $baseline = memory_get_usage();
        $set->set(10000);
        $copy = memory_get_usage() - $baseline;
        if ($snapshot === $set->bytes() || $set->occupiedBitCount() !== 10001) {
            throw new RuntimeException('Snapshot isolation failed');
        }
        unset($snapshot, $set);
        $timings[] = [$build, $delta, $peak, 1000000 / $insert, 1000000 / $present, 1000000 / $unseen, 1000000 / $bulk, $mutate, $count * 10, $copy];
    }
    echo implode(' ', [$n, $d->bitCount, $d->byteCount, $length]);
    foreach (array_keys($timings[0]) as $column) {
        $samples = array_column($timings, $column);
        sort($samples);
        echo ' '.round($samples[1], 4);
    }
    echo PHP_EOL;
}
$prefix = str_repeat('x', 65536);
echo 'long-ms '.elapsed(static function () use ($prefix, $filter) {
    for ($i = 0; $i < 100; $i++) {
        $filter->add($prefix.$i);
    }
}).PHP_EOL;
