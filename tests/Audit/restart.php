<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;

require __DIR__.'/../Redis/bootstrap.php';

$r = redisClient('phpredis');
ensure(getenv('BLOOM_AUDIT_DISPOSABLE') === 'yes' && $r->info('server')['run_id'] === $argv[2]);
$n = new FilterName('restart');
$s = redisStore('bloom015');
if ($argv[1] === 'empty') {
    rejects(FilterNotFound::class, fn () => $s->open($n));
    echo "AUDIT restart without data refused missing filter PASS\n";

    return;
}
$native = new RedisBloomStore(redisClient('phpredis'), new RedisBloomStoreOptions('bloom015native'));
if ($argv[1] === 'save') {
    ensure($r->dbSize() === 0);
    $s->create(new FilterName('standard'))->add(1);
    $s->createScalable(new FilterName('scalable'), new ScalableFilterOptions(['capacity' => 100, 'max_layers' => 3]))->add(1);
    $native->create(new FilterName('native'))->add(1);
    $f = $s->createCounting($n, new CountingFilterOptions(['capacity' => 1000]));
    $id = $f->operationId();
    $f->addOnce(1, $id);
    $r->set('first', $id);
    $r->script('flush');
    $f->addOnce(1, $id);
    $pending = $f->operationId();
    $r->set('next', $pending);
    ensure($r->config('SET', 'maxmemory', '1'));
    try {
        rejects(StorageFailure::class, fn () => $f->addOnce(2, $pending));
    } finally {
        ensure($r->config('SET', 'maxmemory', '0'));
    }
    rejects(StorageFailure::class, fn () => $s->verify($n));
    $s = redisStore('bloom015');
    $f = $s->open($n);
    $s->verify($n);
    ensure($f->countingStatistics()->occurrences === 1 && $r->save());
    echo "AUDIT script flush and noeviction pressure PASS\n";

    return;
}
$f = $s->open($n);
$f->addOnce(1, $r->get('first'));
$f->addOnce(2, $r->get('next'));
$s->verify($n);
ensure($f->mightContain(1) && $f->mightContain(2) && $f->countingStatistics()->occurrences === 2);
echo "AUDIT restored checkpoint replay PASS\n";
foreach (['standard', 'scalable', 'native'] as $type) {
    $owner = $type === 'native' ? $native : $s;
    $name = new FilterName($type);
    $h = $owner->open($name);
    ensure($h->mightContain(1));
    $h->add(2);
    ensure($owner->open($name)->mightContain(2));
    $owner->clear($name);
    $owner->rebuild($name, [3]);
    ensure($owner->open($name)->mightContain(3));
    $owner->delete($name);
    echo "AUDIT historical Redis $type PASS\n";
}
$key = $s->options->key();
$fields = $r->hGetAll($key);
foreach (['p:restart:0', 'p:restart:1', 'p:restart:2', 'm:restart'] as $field) {
    ensure($r->hDel($key, $field) === 1);
    rejects(CorruptFilter::class, fn () => $f->add(4));
    $r->hSet($key, $field, $fields[$field]);
    $r->rawCommand('HEXPIRE', $key, 300, 'FIELDS', 1, $field);
    rejects(CorruptFilter::class, fn () => $s->verify($n));
    $r->hSet($key, $field, $fields[$field]);
    $bad = $fields[$field];
    $bad[128] = chr(ord($bad[128]) ^ 1);
    $r->hSet($key, $field, $bad);
    rejects(CorruptFilter::class, fn () => $s->verify($n));
    $r->hSet($key, $field, $fields[$field]);
    $s->verify($n);
    ensure($f->countingStatistics()->occurrences === 2);
    echo "AUDIT Redis missing expiry damage $field PASS\n";
}
$f->removeKnownPresent(2);
ensure($f->countingStatistics()->occurrences === 1);
$s->clear($n);
$s->rebuild($n, [4, 4]);
ensure($s->open($n)->countingStatistics()->occurrences === 2);
$s->delete($n);
