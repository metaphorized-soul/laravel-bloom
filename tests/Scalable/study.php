<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Algorithms\ScalableBloomFilter;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Exceptions\MemoryLimitExceeded;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;

require dirname(__DIR__, 2).'/vendor/autoload.php';

function item(int $seed, int $id): string|int
{
    $key = "$seed/$id";

    return match (($id + $seed) % 6) {
        0 => $id,1 => (string) $id,2 => "🌱$key",3 => "\0\xff$key",4 => "id:$key",default => hash('sha256', $key, true)
    };
}

function measure(ScalableBloomFilter $f, int $seed, string $phase, int $submitted, int $probes, int $start): void
{
    $stats = $f->statistics();
    $o = $stats->options;
    $miss = 0;
    for ($j = 0; $j < $submitted; $j++) {
        $miss += (int) ! $f->mightContain(item($seed, $j));
    }
    $hits = 0;
    for ($j = 0; $j < $probes; $j++) {
        $hits += (int) $f->mightContain(item($seed, 10000000 + $j));
    }
    $p = $hits / $probes;
    $z = 3.29;
    $a = $z * $z / $probes;
    $w = $z * sqrt(($p * (1 - $p) + $a / 4) / $probes);
    $lo = max(0, ($p + $a / 2 - $w) / (1 + $a));
    $hi = min(1, ($p + $a / 2 + $w) / (1 + $a));
    $target = $o->initial->errorRate;
    $status = $miss || (! $submitted && $hits) || $lo > 2 * $target ? 'FAIL' : ($lo > $target ? 'WARN' : 'PASS');
    $capacities = $rates = $fills = [];
    foreach ($stats->layers as $layer) {
        $capacities[] = $layer->dimensions->options->capacity;
        $rates[] = $layer->dimensions->options->errorRate;
        $fills[] = $layer->occupancy;
    }
    echo implode(',', [$seed, 'mixed'.$seed, $phase, $o->initial->capacity, $target, $o->growthFactor, $o->tighteningRatio, $submitted, array_sum($stats->changes), count($capacities), implode('|', $capacities), implode('|', $rates), implode('|', $fills), $stats->estimatedRate, $probes, $hits, $p, $lo, $hi, $miss, $status, (hrtime(true) - $start) / 1e9, memory_get_peak_usage(true), $target * $probes < 30 ? 'low' : 'adequate', $phase === 'duplicates' ? 1000 : 0])."\n";
    if ($status === 'FAIL') {
        throw new RuntimeException('Scalable accuracy failure');
    }
}
$extended = in_array('--extended', $argv, true);
echo "seed,dataset,phase,initial,target,growth,ratio,submitted,changed,layers,capacities,rates,occupancies,estimate,probes,hits,observed,low,high,fn,status,seconds,peak_bytes,power,extra_duplicates\n";
foreach ($extended ? [[1, 1, .01, 2, .5, 100000], [7, 50, .001, 3, .75, 100000], [23, 1000, .0001, 2, .5, 400000]] : [[1, 2, .01, 2, .5, 10000], [7, 100, .001, 2, .75, 30000]] as [$seed,$n,$target,$g,$r,$probes]) {
    $f = ScalableBloomFilter::create(new FilterName('study'), new ScalableFilterOptions(['capacity' => $n, 'error_rate' => $target, 'growth_factor' => $g, 'tightening_ratio' => $r, 'max_layers' => 4]));
    $i = 0;
    $start = hrtime(true);
    measure($f, $seed, 'empty', 0, $probes, $start);
    for ($layer = 0; $layer < 4; $layer++) {
        $cap = $n * $g ** $layer;
        $count = $layer === 0 ? 0 : 1;
        $start = hrtime(true);
        while ($count < $cap) {
            $count += (int) ($f->add(item($seed, $i++)) === Insertion::Changed);
            if ($layer === 0 && $count === intdiv($cap, 2) && $count > 0) {
                measure($f, $seed, 'partial', $i, $probes, $start);
                $start = hrtime(true);
            }
        }
        measure($f, $seed, 'full', $i, $probes, $start);
        $start = hrtime(true);
        if ($layer === 0) {
            for ($j = 0; $j < 1000; $j++) {
                if ($f->add(item($seed, 0)) !== Insertion::Unchanged) {
                    throw new LogicException;
                }
            }
            measure($f, $seed, 'duplicates', $i, $probes, $start);
            $start = hrtime(true);
        }
        try {
            while ($f->add(item($seed, $i)) === Insertion::Unchanged) {
                $i++;
            }
            $i++;
            measure($f, $seed, 'rollover', $i, $probes, $start);
        } catch (MemoryLimitExceeded $e) {
            if ($layer !== 3) {
                throw $e;
            }
            measure($f, $seed, 'refused', $i, $probes, $start);
        }
    }
}
