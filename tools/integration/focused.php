<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;
use SunnyNath\Bloom\Tests\RedisBloom\Regression;

require 'tests/Redis/bootstrap.php';
require 'tests/RedisBloom/dataset.php';
require 'tests/RedisBloom/Regression.php';

$r = redisClient('phpredis');
$encode = (new TypedValueEncoder)->encode(...);
$n = new FilterName('study');
$failed = false;
echo "seed,initial,target,scaling,submitted,items,capacity,filters,bytes,probes,fp,rate,low,high,fn,mismatches,status\n";
foreach ([1, 2, 3] as $seed) {
    foreach ([50, 100, 200, 500, 1000] as $cap) {
        foreach ([0.001, 0.0001] as $p) {
            foreach ([false, true] as $scale) {
                $s = new RedisBloomStore(redisClient('phpredis'), new RedisBloomStoreOptions(bin2hex(random_bytes(12)), scaling: $scale, batchSize: 512));
                $f = $s->create($n, new FilterOptions(['capacity' => $cap, 'error_rate' => $p]));
                $key = 'direct:'.bin2hex(random_bytes(16));
                $mode = $scale ? ['EXPANSION', 2] : ['NONSCALING'];
                ensure($r->rawCommand('BF.RESERVE', $key, sprintf('%.17H', $p), $cap, ...$mode) === true);
                try {
                    $count = 0;
                    foreach ($scale ? [$cap, $cap + 1, 3 * $cap, 3 * $cap + 1, (int) ($cap * 3.2)] : [$cap] as $end) {
                        $values = dataset($count, $end - $count, $seed);
                        $f->addMany($values);
                        $flags = $r->rawCommand('BF.INSERT', $key, 'NOCREATE', 'ITEMS', ...array_map($encode, $values));
                        ensure(is_array($flags) && count($flags) === count($values) && ! in_array(false, $flags, true));
                        $count = $end;
                        $info = $f->nativeInfo();
                        ensure($r->rawCommand('BF.CARD', $key) === $info->items);
                        $probes = $cap === 100 && $p === 0.0001 && in_array($end, [100, 320], true) ? 1000000 : 100000;
                        $fn = $end - array_sum($f->mightContainMany(dataset(0, $end, $seed)));
                        $fp = $diff = 0;
                        for ($i = 0; $i < $probes; $i += 2000) {
                            $batch = dataset(10000000 + $i, 2000, $seed);
                            $bits = $f->mightContainMany($batch);
                            $raw = $r->rawCommand('BF.MEXISTS', $key, ...array_map($encode, $batch));
                            ensure(count($raw) === count($bits));
                            foreach ($bits as $j => $b) {
                                $diff += (int) ((int) $b !== $raw[$j]);
                            }
                            $fp += array_sum($bits);
                        }
                        [$rate,$lo,$hi,$status] = Regression::evaluate($cap, $p, $end, $info->subfilters, $scale, $probes, $fp, $fn);
                        if ($diff) {
                            $status = 'FAIL';
                        }
                        echo implode(',', [$seed, $cap, $p, (int) $scale, $end, $info->items, $info->capacity, $info->subfilters, $info->bytes, $probes, $fp, $rate, $lo, $hi, $fn, $diff, $status])."\n";
                        $failed = $failed || $status === 'FAIL';
                    }
                } finally {
                    $r->del($key);
                    $s->delete($n);
                }
            }
        }
    }
}
ensure(! $failed);
