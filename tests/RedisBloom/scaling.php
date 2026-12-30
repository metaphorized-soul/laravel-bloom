<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\RedisBloom\NativeCapacityExceeded;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;

require __DIR__.'/../Redis/bootstrap.php';

$r = redisClient('predis');
$n = new FilterName('users');

foreach ([null, 1, 2, 4, 8] as $factor) {
    $o = new RedisBloomStoreOptions(bin2hex(random_bytes(10)), expansion: $factor);
    $s = new RedisBloomStore($r, $o);
    $cfg = new FilterOptions(['capacity' => 1, 'error_rate' => 0.00001]);
    $f = $s->create($n, $cfg);
    $last = $f->nativeInfo();
    foreach (range(1, 20) as $i) {
        $f->add($i);
        $now = $s->verify($n);
        if ($now->subfilters > $last->subfilters) {
            ensure($now->expansion === ($factor ?? 2) && $now->requested == $cfg && $now->capacity > $last->capacity && $now->bytes > $last->bytes);
            ensure(! in_array(false, $f->mightContainMany(range(1, $i)), true));
            echo json_encode([$factor, $i, $now->capacity, $now->bytes, $now->subfilters, $now->items])."\n";
        }
        $last = $now;
    }
    ensure($last->subfilters >= 3);
    $s->clear($n);
    ensure($s->verify($n)->expansion === ($factor ?? 2));
    $s->rebuild($n, range(1, 20));
    ensure($s->verify($n)->expansion === ($factor ?? 2));
    $s->delete($n);
}
ensure($s->create($n, new FilterOptions(['capacity' => 1000000]))->nativeInfo()->capacity >= 1000000);
$s->delete($n);
rejects(InvalidConfiguration::class, fn () => $s->create($n, new FilterOptions(['error_rate' => 0.6])));
foreach ([2, 5, 8] as $cap) {
    $s = new RedisBloomStore($r, new RedisBloomStoreOptions(bin2hex(random_bytes(10)), scaling: false, batchSize: 3));
    $f = $s->create($n, new FilterOptions(['capacity' => $cap, 'error_rate' => 0.000001]));
    $seen = 0;
    $stream = (function () use (&$seen) {
        foreach (range(1, 9) as $i) {
            $seen++;
            yield $i;
        }
    })();
    rejects(NativeCapacityExceeded::class, fn () => $f->addMany($stream));
    ensure($seen === $cap + 1 && $f->nativeInfo()->items === $cap && ! in_array(false, $f->mightContainMany(range(1, $cap)), true));
    rejects(NativeCapacityExceeded::class, fn () => $f->add(10));
    $f->add(1);
    $s->rebuild($n, [1]);
    ensure($s->open($n)->mightContain(1));
    $s->clear($n);
    ensure($s->verify($n)->items === 0);
    $s->delete($n);
    echo "fixed $cap retained, consumed $seen OK\n";
}
