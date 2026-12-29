<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

require __DIR__.'/bootstrap.php';

$r = redisClient();
if ($r->executeRaw(['EVAL', 'return redis.REDIS_VERSION_NUM', 0]) < 0x070400) {
    echo "No hash field deadlines before Redis 7.4\n";
    exit;
}
$a = new FilterName('A');
$b = new FilterName('B');
foreach (['s:0', 'm:A', 'p:A:0', 'p:B:0'] as $id) {
    $s = redisStore();
    $key = $s->options->key();
    $cfg = new FilterOptions(['capacity' => 100]);
    $f = $s->create($a, $cfg);
    $f->add(7);
    $s->create($b, $cfg);
    $before = $r->hgetall($key);
    ensure($r->executeRaw(['HPEXPIRE', $key, 60000, 'FIELDS', 1, $id]) === [1]);
    $target = $id === 'p:B:0' ? $b : $a;
    foreach ([true, false] as $pending) {
        if (! $pending) {
            ensure($r->executeRaw(['HPEXPIRE', $key, 0, 'FIELDS', 1, $id]) === [2]);
            unset($before[$id]);
            rejects(CorruptFilter::class, fn () => $s->open($target));
        }
        rejects(CorruptFilter::class, fn () => $s->verifyScope());
        rejects(CorruptFilter::class, fn () => $s->rebuild($target, [3]));
        rejects(CorruptFilter::class, fn () => $s->delete($target));
        if ($target === $a) {
            rejects(CorruptFilter::class, fn () => $f->check(7));
            rejects(CorruptFilter::class, fn () => $f->add(7));
        } else {
            ensure($f->mightContain(7));
        }
        $after = $r->hgetall($key);
        ksort($after);
        ksort($before);
        ensure($after === $before);
        if ($pending) {
            ensure($r->executeRaw(['HPTTL', $key, 'FIELDS', 1, $id])[0] > 0);
        }
    }
    $r->del($key);
}
echo "Field deadlines and expired slot, metadata and pages OK\n";
