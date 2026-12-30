<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\IncompatibleConfiguration;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\RedisBloom\NativeCapacityExceeded;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;

require __DIR__.'/../Redis/bootstrap.php';

$r = redisClient();

$n = new FilterName('test');
$cfg = new FilterOptions(['capacity' => 20, 'error_rate' => 0.0001]);
$values = [123, '123', 0, '0', '', '🌱', "\x00\xff", PHP_INT_MIN, PHP_INT_MAX];
$frames = ['6900000003313233', '7300000003313233', '690000000130', '730000000130', '7300000000', '7300000004f09f8cb1', '730000000200ff', '6900000014'.bin2hex('-9223372036854775808'), '6900000013'.bin2hex('9223372036854775807')];
foreach (['predis', 'phpredis'] as $driver) {
    $ns = bin2hex(random_bytes(10));
    $o = new RedisBloomStoreOptions($ns, batchSize: 7);
    $s = new RedisBloomStore(redisClient($driver, 'native:'), $o);
    $peer = new RedisBloomStore(redisClient($driver === 'predis' ? 'phpredis' : 'predis', 'native:'), $o);
    $cat = 'native:'.$o->root;
    $base = $cat.':test';
    $f = $s->create($n, $cfg);
    $info = $f->nativeInfo();
    $key = $base.':data:'.$info->generation;
    ensure($s->names() == [$n] && $info->items === 0);
    $f->addMany($values);
    foreach ($frames as $hex) {
        ensure($r->executeRaw(['BF.EXISTS', $key, hex2bin($hex)]) === 1);
    }
    ensure($r->executeRaw(['BF.CARD', $key]) === $f->nativeInfo()->items);
    ensure(! in_array(false, $peer->open($n)->mightContainMany($values), true));
    $rev = $f->nativeInfo()->revision;
    ensure($f->add(123) === Insertion::Unchanged && $f->nativeInfo()->revision !== $rev);
    $peer->open($n)->addMany(range(1, 180));
    ensure($f->nativeInfo()->subfilters >= 3 && $f->nativeInfo()->bytes > $info->bytes);
    rejects(InvalidArgumentException::class, fn () => $f->add(str_repeat('x', 65532)));
    rejects(InvalidConfiguration::class, fn () => $s->create(new FilterName('big'), new FilterOptions(['capacity' => 1000001])));
    foreach ([null, 4] as $growth) {
        $different = new RedisBloomStore(redisClient($driver, 'native:'), new RedisBloomStoreOptions($ns, scaling: $growth !== null, expansion: $growth));
        rejects(IncompatibleConfiguration::class, fn () => $different->getOrCreate($n, $cfg));
    }
    $peer->rebuild($n, $values);
    rejects(StaleFilterHandle::class, fn () => $f->add(4));
    $f = $s->open($n);
    ensure(! in_array(false, $f->mightContainMany($values), true));
    rejects(LifecycleConflict::class, fn () => $s->rebuild($n, (function () use ($f) {
        yield 1;
        $f->add(123);
        yield 2;
    })()));
    $key = $base.':data:'.$f->nativeInfo()->generation;
    foreach ([$key, $cat, $base.':b'] as $id) {
        $r->expire($id, 120);
        rejects(CorruptFilter::class, fn () => $f->check(123));
        $r->persist($id);
    }
    $metadata = $r->hget($cat, 'm:test');
    $r->hdel($cat, 'm:test');
    rejects(CorruptFilter::class, fn () => $s->getOrCreate($n, $cfg));
    $r->hset($cat, 'm:test', 'bad');
    rejects(CorruptFilter::class, fn () => $f->check(123));
    $r->hset($cat, 'm:test', $metadata);
    $r->del($key);
    foreach ([fn () => $f->check(1), fn () => $f->add(2), fn () => $peer->getOrCreate($n, $cfg)] as $fn) {
        rejects(CorruptFilter::class, $fn);
    }
    ensure(! $r->exists($key));
    $r->set($key, 'wrong');
    rejects(CorruptFilter::class, fn () => $f->check(1));
    $r->del($cat);
    rejects(CorruptFilter::class, fn () => $s->getOrCreate($n, $cfg));
    $r->del($key, $base.':b', $base.':stage', $base.':lease');
    ensure($r->executeRaw(['BF.RESERVE', $base.':a', '0.01', 10]) === 'OK');
    rejects(CorruptFilter::class, fn () => $s->create($n, $cfg));
    $r->del($base.':a');
    $fixed = new RedisBloomStore(redisClient($driver), new RedisBloomStoreOptions($ns, scaling: false));
    $f = $fixed->create($n, $cfg);
    rejects(NativeCapacityExceeded::class, fn () => $f->addMany(range(1, 100)));
    ensure($f->mightContain(1) && $f->nativeInfo()->subfilters === 1 && $f->nativeInfo()->items === 20);
    ensure($f->add(1) === Insertion::Unchanged);
    $fixed->delete($n);
    echo "$driver lifecycle, saturation, typed frames, scaling and loss OK\n";
}
