<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Exceptions as E;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;
use SunnyNath\Bloom\Drivers\Memory\MemoryStoreOptions;

require __DIR__.'/checks.php';

use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;

$name = new FilterName('bench');
echo "capacity,type,bytes,operation,samples,median_us,p95_us,worst_us,peak_bytes\n";
foreach ([10000, 100000, 1000000] as $n) {
    foreach (['standard', 'scalable', 4, 8, 16] as $type) {
        $store = new MemoryStore(new MemoryStoreOptions(40000000, 80000000));
        $times = [];
        $peaks = [];
        $time = static function ($op, $call) use (&$times, &$peaks) {
            memory_reset_peak_usage();
            $start = hrtime(true);
            $result = $call();
            $times[$op][] = (hrtime(true) - $start) / 1000;
            $peaks[$op] = max($peaks[$op] ?? 0, memory_get_peak_usage());

            return $result;
        };
        $create = fn () => match ($type) {
            'standard' => $store->create($name, new FilterOptions(['capacity' => $n])),
            'scalable' => $store->createScalable($name, new ScalableFilterOptions(['capacity' => $n, 'max_bytes' => 40000000])),
            default => $store->createCounting($name, new CountingFilterOptions(['capacity' => $n, 'counter_bits' => $type, 'max_bytes' => 40000000])),
        };
        $batch = range(1, 10);
        for ($i = 0; $i < 30; $i++) {
            $f = $time('create', $create);
            $bytes = $store->activeBytes();
            if (is_int($type)) {
                $o = $f->countingStatistics()->options;
                expectCount($bytes === intdiv($o->dimensions->bitCount * $type + 7, 8));
                $time('underflow', fn () => refused(E\CounterUnderflow::class, fn () => $f->removeKnownPresent(0)));
            }
            $time('insert', fn () => $f->add(0));
            $time('duplicate', fn () => $f->add(0));
            $time('hit', fn () => $f->mightContain(0));
            $time('miss', fn () => $f->mightContain(-1));
            if (is_int($type)) {
                $time('remove', fn () => $f->removeKnownPresent(0));
            }
            $time('batch10', fn () => $f->addMany($batch));
            $time('lookup10', fn () => $f->checkMany($batch));
            $time('stats', fn () => match ($type) {
                'standard' => $f->statistics(),'scalable' => $f->scalableStatistics(),default => $f->countingStatistics()
            });
            $time('rebuild10', fn () => $store->rebuild($name, $batch));
            $time('clear', fn () => $store->clear($name));
            $store->delete($name);
        }
        if (is_int($type)) {
            $f = $create();
            for ($i = 0; $i < $o->maximum; $i++) {
                $f->add(0);
            }
            for ($i = 0; $i < 30; $i++) {
                $time('overflow', fn () => refused(E\CounterOverflow::class, fn () => $f->add(0)));
            }
            expectCount($f->mightContain(0));
        }
        foreach ($times as $op => $samples) {
            sort($samples);
            echo implode(',', [$n, $type, $bytes, $op, count($samples), ($samples[14] + $samples[15]) / 2, $samples[28], $samples[29], $peaks[$op]])."\n";
        }
    }
}
