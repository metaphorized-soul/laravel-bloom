<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;
use SunnyNath\Bloom\Tests\RedisBloom\Regression;

require __DIR__.'/../Redis/bootstrap.php';
require __DIR__.'/../RedisBloom/Regression.php';
$r = redisClient('phpredis');
$encode = (new TypedValueEncoder)->encode(...);
$n = new FilterName('controlled');
$seed = 15000;
foreach ([10, 25, 50, 100, 200, 500, 1000, 10000] as $cap) {
    foreach ([.01, .001, .0001, .00001] as $p) {
        foreach ([false, true] as $scale) {
            foreach (['integer', 'text', 'binary', 'identifier', 'tuple'] as $family) {
                $seed++;
                $key = 'direct:'.bin2hex(random_bytes(12));
                $mode = $scale ? ['EXPANSION', 2] : ['NONSCALING'];
                $s = new RedisBloomStore(redisClient('phpredis'), new RedisBloomStoreOptions(bin2hex(random_bytes(12)), scaling: $scale, batchSize: 512));
                $f = $s->create($n, new FilterOptions(['capacity' => $cap, 'error_rate' => $p]));
                ensure($r->rawCommand('BF.RESERVE', $key, sprintf('%.17H', $p), $cap, ...$mode) === true);
                try {
                    $value = static fn ($i) => match ($family) {
                        'integer' => $seed * 1000000 + $i,
                        'text' => "row-$seed-$i",
                        'binary' => "\0\xff".pack('NN', $seed, $i),
                        'identifier' => "account.$i@tenant$seed.example",
                        'tuple' => pack('N', $seed).pack('N', strlen((string) $i)).$i,
                    };
                    $size = $scale ? $cap * 2 : $cap;
                    $items = array_map($value, range(1, $size));
                    $f->addMany($items);
                    $reply = $r->rawCommand('BF.INSERT', $key, 'NOCREATE', 'ITEMS', ...array_map($encode, $items));
                    ensure(is_array($reply) && count($reply) === $size);
                    $info = $f->nativeInfo();
                    ensure($info->items === $r->rawCommand('BF.CARD', $key));
                    $fn = $size - array_sum($f->mightContainMany($items));
                    $directMiss = $size - array_sum($r->rawCommand('BF.MEXISTS', $key, ...array_map($encode, $items)));
                    $hits = $direct = $diff = 0;
                    $probes = 20000;
                    for ($offset = 0; $offset < $probes; $offset += 1000) {
                        $batch = array_map($value, range(100000 + $offset, 100999 + $offset));
                        $a = $f->mightContainMany($batch);
                        $b = $r->rawCommand('BF.MEXISTS', $key, ...array_map($encode, $batch));
                        ensure(count($a) === 1000 && count($b) === 1000);
                        $hits += array_sum($a);
                        $direct += array_sum($b);
                        foreach ($a as $i => $bit) {
                            $diff += (int) ((int) $bit !== $b[$i]);
                        }
                    }
                    [$rate,$lo,$hi,$status] = Regression::evaluate($cap, $p, $size, $info->subfilters, $scale, $probes, $hits, $fn);
                    echo implode(',', ['NATIVE', $seed, $family, $cap, $p, (int) $scale, $size, $info->items, $info->capacity, $info->subfilters, $info->expansion, $info->bytes, $probes, $hits, $direct, $diff, $fn, $directMiss, $rate, $lo, $hi, $status])."\n";
                    ensure(! $fn && ! $directMiss && ! $diff);
                } finally {
                    $r->del($key);
                    $s->delete($n);
                }
            }
        }
    }
}
