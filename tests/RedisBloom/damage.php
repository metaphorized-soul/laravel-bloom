<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;

require __DIR__.'/../Redis/bootstrap.php';

$r = redisClient('predis');
$n = new FilterName('users');

foreach (['owner', 'slot', 'catalogue', 'ttl', 'expired', 'config', 'missing'] as $case) {
    $o = new RedisBloomStoreOptions(bin2hex(random_bytes(12)));
    $s = new RedisBloomStore($r, $o);
    $f = $s->create($n);
    $f->add(1);
    $cat = $o->root;
    $key = $cat.':users:data:'.$f->nativeInfo()->generation;
    switch ($case) {
        case 'owner':$r->del($cat.':users:a');
            break;
        case 'slot':$r->hdel($cat, 's:0');
            break;
        case 'catalogue':$r->del($cat);
            break;
        case 'ttl': ensure($r->executeRaw(['HPEXPIRE', $cat, 120000, 'FIELDS', 1, 'm:users']) === [1]);
            break;
        case 'expired':$r->pexpire($key, 1);
            usleep(80000);
            break;
        case 'config':$r->del($key);
            ensure($r->executeRaw(['BF.RESERVE', $key, 0.01, 20, 'NONSCALING']) === 'OK');
            break;
        case 'missing':$r->del($key);
    }
    foreach ([fn () => $s->open($n), fn () => $s->exists($n), fn () => $s->getOrCreate($n), fn () => $f->add(2), fn () => $f->addMany([2]), fn () => $f->check(1), fn () => $f->mightContainMany([1]), fn () => $s->clear($n), fn () => $s->delete($n), fn () => $s->rebuild($n, [1]), fn () => $s->verify($n)] as $attempt) {
        rejects(CorruptFilter::class, $attempt);
    }
    if (in_array($case, ['missing', 'expired'], true)) {
        ensure(! $r->exists($key));
    }
    echo "$case refused across 11 operations\n";
}
