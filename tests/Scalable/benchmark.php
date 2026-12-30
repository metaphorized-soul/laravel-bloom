<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Algorithms\ScalableBloomFilter;
use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;

require dirname(__DIR__, 2).'/vendor/autoload.php';
function timeOp(string $op, callable $fn, int $count = 51): void
{
    global $n,$type,$layer,$filter;
    memory_reset_peak_usage();
    $times = [];
    for ($j = 0; $j < $count; $j++) {
        $t = hrtime(true);
        $fn($j);
        $times[] = (hrtime(true) - $t) / 1000;
    }
    $peak = memory_get_peak_usage();
    sort($times);
    $bytes = $filter instanceof StandardBloomFilter ? [$filter->statistics()->dimensions->byteCount] : array_map(fn ($l) => $l->dimensions->byteCount, $filter->statistics()->layers);
    echo implode(',', [$n, $type, $layer, $op, $count, $times[intdiv($count, 2)], $times[(int) ceil(.95 * $count) - 1], max($times), $peak, array_sum($bytes), implode('|', $bytes)])."\n";
}
echo "initial,type,layers,operation,trials,median_us,p95_us,worst_us,peak_php_bytes,bitmap_bytes,layer_bytes\n";
$name = new FilterName('bench');
foreach ([10000, 100000, 1000000] as $n) {
    foreach (['standard', 'scalable'] as $type) {
        $create = fn () => $type === 'standard' ? StandardBloomFilter::create($name, new FilterOptions(['capacity' => $n])) : ScalableBloomFilter::create($name, new ScalableFilterOptions(['capacity' => $n, 'max_bytes' => 67108864]));
        $filter = $create();
        $layer = 1;
        timeOp('create', $create, 11);
        timeOp('first', fn () => $filter->add(0), 1);
        timeOp('warm_add', fn ($j) => $filter->add($j + 1));
        $batch = range(100, 199);
        timeOp('batch_add100', fn ($j) => $filter->addMany(range(100 + $j * 100, 199 + $j * 100)), 11);
        $id = 2000;
        while (true) {
            timeOp('positive', fn () => $filter->check(0));
            timeOp('negative_probe', fn ($j) => $filter->check(-1 - $j));
            timeOp('duplicate', fn () => $filter->add(0));
            timeOp('batch_check100', fn () => $filter->checkMany($batch), 11);
            timeOp('statistics', fn () => $filter->statistics());
            if ($type === 'standard' || $n !== 10000 || $layer === 4) {
                break;
            }
            $stats = $filter->statistics();
            $remaining = $stats->capacity - array_sum($stats->changes);
            while ($remaining > 0) {
                if ($filter->add($id++) === Insertion::Changed) {
                    $remaining--;
                }
            }
            while ($filter->mightContain($id)) {
                $id++;
            }
            $layer++;
            timeOp('rollover', fn () => $filter->add($id), 1);
            $id++;
        }
    }
}
