<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;

require __DIR__.'/checks.php';

$extended = in_array('--extended', $argv, true);
$focused = in_array('--focused', $argv, true);
$name = new FilterName('study');
echo "seed,width,capacity,target,phase,distinct,multiplicity,positions,hashes,nonzero,maximum,saturated,sum,probes,hits,fn,estimate,low,high,overflow,underflow,status,peak_bytes,seconds,power,observed\n";
foreach ($focused ? [714, 915] : ($extended ? [71, 503] : [13, 37]) as $seed) {
    foreach ([[4, 100, .01], [8, 500, .001], [16, 1000, .0001]] as [$width,$n,$target]) {
        if ($focused && $target !== .0001) {
            continue;
        }
        $o = new CountingFilterOptions(['capacity' => $n, 'counter_bits' => $width, 'error_rate' => $target]);
        $store = new MemoryStore;
        $f = $store->createCounting($name, $o);
        $bag = [];
        $key = fn ($i) => "$seed/$n/$i";
        foreach (['empty', 'partial', 'near', 'full', 'over', 'duplicates', 'remove', 'churn', 'rebuild', 'drain'] as $phase) {
            $start = hrtime(true);
            $size = match ($phase) {
                'partial' => $n / 2,'near' => .95 * $n,'full' => $n,'over' => 1.25 * $n,default => 0
            };
            for ($i = count($bag); $i < $size; $i++) {
                $f->add($key($i));
                $bag[$key($i)] = 1;
            }
            if ($phase === 'duplicates') {
                foreach (array_slice(array_keys($bag), 0, intdiv($n, 2)) as $v) {
                    for ($j = 0; $j < 2; $j++) {
                        $f->add($v);
                        $bag[$v]++;
                    }
                }
            }
            if ($phase === 'remove' || $phase === 'drain') {
                foreach (array_keys($bag) as $i => $v) {
                    if ($phase === 'remove' && $i % 2) {
                        continue;
                    }
                    for ($j = 0; $j < $bag[$v]; $j++) {
                        $f->removeKnownPresent($v);
                    }
                    unset($bag[$v]);
                }
            }
            if ($phase === 'churn') {
                foreach (array_slice(array_keys($bag), 0, intdiv($n, 4)) as $i => $v) {
                    $f->removeKnownPresent($v);
                    if (--$bag[$v] === 0) {
                        unset($bag[$v]);
                    }
                    $new = $key(2 * $n + $i);
                    $f->add($new);
                    $bag[$new] = 1;
                }
            }
            if ($phase === 'rebuild') {
                $store->rebuild($name, (function () use ($bag) {
                    foreach ($bag as $v => $count) {
                        for ($j = 0; $j < $count; $j++) {
                            yield $v;
                        }
                    }
                })());
                $f = $store->open($name);
            }
            $standard = StandardBloomFilter::create($name, $o->dimensions->options);
            $fn = 0;
            foreach ($bag as $v => $count) {
                $standard->add($v);
                $fn += (int) ! $f->mightContain($v);
            }
            $s = $f->countingStatistics();
            expectCount($s->nonzero === $standard->statistics()->occupiedBitCount && $s->occurrences === array_sum($bag));
            $probes = $focused && $phase === 'full' ? 1000000 : ($extended ? 100000 : 5000);
            $hits = 0;
            for ($j = 0; $j < $probes; $j++) {
                $query = "probe/$seed/$n/$phase/$j";
                $yes = $f->mightContain($query);
                expectCount($yes === $standard->mightContain($query));
                $hits += (int) $yes;
            }
            $p = $hits / $probes;
            $z = 3.29;
            $a = $z * $z / $probes;
            $w = $z * sqrt(($p * (1 - $p) + $a / 4) / $probes);
            $lo = max(0, ($p + $a / 2 - $w) / (1 + $a));
            $hi = min(1, ($p + $a / 2 + $w) / (1 + $a));
            $model = $s->conditionalErrorRate;
            $threshold = count($bag) > $n ? $model : $target;
            $status = $fn || (! $bag && $hits) || $lo > 2 * $threshold ? 'FAIL' : ($lo > $threshold ? 'WARN' : 'PASS');
            $d = $o->dimensions;
            echo implode(',', [$seed, $width, $n, $target, $phase, count($bag), array_sum($bag), $d->bitCount, $d->hashCount, $s->nonzero, $s->maximumObserved, $s->saturated, $s->sum, $probes, $hits, $fn, $model, $lo, $hi, 0, 0, $status, memory_get_peak_usage(), (hrtime(true) - $start) / 1e9, $probes * $model < 10 ? 'low' : 'adequate', $p])."\n";
            expectCount($status !== 'FAIL');
        }
    }
}
