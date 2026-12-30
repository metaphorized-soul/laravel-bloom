<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\RedisBloom\NativeCapacityExceeded;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;

require __DIR__.'/../Redis/bootstrap.php';

function dataset(int $start, int $count, int $seed): array
{
    $values = [];
    for ($i = $start; $i < $start + $count; $i++) {
        $j = $seed * 100000000 + $i;
        $values[] = match ($i % 3) {
            0 => $j,1 => "user-$j",2 => "\0\xff".pack('N', $j)
        };
    }

    return $values;
}

require __DIR__.'/Regression.php';
use SunnyNath\Bloom\Tests\RedisBloom\Regression;

$full = in_array('--full', $argv, true);
$n = new FilterName('study');
$probes = $full ? 500000 : 100000;
echo "seed,dataset,initial,target,load,submitted,items,capacity,filters,expansion,scaling,bytes,probes,native_fp,portable_fp,native_rate,low,high,retained,fn,seconds,status\n";
foreach ($full ? [1, 2] : [1] as $seed) {
    foreach ($full ? [100, 1000, 10000, 100000, 1000000] : [100, 1000, 10000] as $capacity) {
        foreach ([0.01, 0.001, 0.0001] as $target) {
            foreach ([true, false] as $scaling) {
                $s = new RedisBloomStore(redisClient(), new RedisBloomStoreOptions(bin2hex(random_bytes(12)), scaling: $scaling, batchSize: $full ? 512 : 128));
                $cfg = new FilterOptions(['capacity' => $capacity, 'error_rate' => $target]);
                $native = $s->create($n, $cfg);
                $portable = StandardBloomFilter::create($n, $cfg);
                $submitted = 0;
                foreach ($scaling ? [0, 10, 50, 90, 100, 150, 320] : [0, 10, 50, 90, 100] as $load) {
                    $start = hrtime(true);
                    $end = intdiv($capacity * $load, 100);
                    while ($submitted < $end) {
                        $items = dataset($submitted, min(2000, $end - $submitted), $seed);
                        $native->addMany($items);
                        $portable->addMany($items);
                        $submitted += count($items);
                    }
                    $fn = 0;
                    for ($i = 0; $i < $submitted; $i += 2000) {
                        $items = dataset($i, min(2000, $submitted - $i), $seed);
                        $fn += count($items) - array_sum($native->mightContainMany($items));
                        ensure(! in_array(false, $portable->mightContainMany($items), true));
                    }
                    $fp = $ref = 0;
                    for ($i = 0; $i < $probes; $i += 2000) {
                        $batch = dataset(10000000 + $i, min(2000, $probes - $i), $seed);
                        $fp += array_sum($native->mightContainMany($batch));
                        $ref += array_sum($portable->mightContainMany($batch));
                    }
                    $info = $native->nativeInfo();
                    [$rate,$low,$high,$status] = Regression::evaluate($capacity, $target, $submitted, $info->subfilters, $scaling, $probes, $fp, $fn);
                    echo implode(',', [$seed, 'mixed', $capacity, $target, $load, $submitted, $info->items, $info->capacity, $info->subfilters, $info->expansion, (int) $scaling, $info->bytes, $probes, $fp, $ref, $rate, $low, $high, $submitted, $fn, round((hrtime(true) - $start) / 1e9, 5), $status])."\n";
                    ensure($status !== 'FAIL');
                }
                if (! $scaling) {
                    $saturated = false;
                    for ($i = 0; $i < $capacity; $i++) {
                        try {
                            $native->add(dataset($capacity + $i, 1, $seed)[0]);
                        } catch (NativeCapacityExceeded) {
                            $saturated = true;
                            break;
                        }
                    }
                    ensure($saturated && $native->nativeInfo()->items === $capacity);
                }
                $s->delete($n);
            }
        }
    }
}
