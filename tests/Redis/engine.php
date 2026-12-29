<?php

declare(strict_types=1);
use Predis\Client;
use Predis\Connection\StreamConnection;
use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Redis\RedisStore;
use SunnyNath\Bloom\Drivers\Redis\RedisStoreOptions;

require __DIR__.'/bootstrap.php';

$n = new FilterName('Demo');
$values = [1, '1', 1, PHP_INT_MIN, PHP_INT_MAX, '', "\0\xff", '🌱', ...range(2, 401)];
$cfg = new FilterOptions(['capacity' => 10000]);
foreach (['phpredis', 'predis'] as $driver) {
    $client = redisClient($driver, 'app:');
    $o = new RedisStoreOptions(bin2hex(random_bytes(8)), batchSize: 7);
    $s = new RedisStore($client, $o);
    $s2 = new RedisStore(redisClient($driver, 'app:'), $o);
    $f = $s->create($n, $cfg);
    $ref = StandardBloomFilter::create($n, $cfg);
    ensure($ref->addMany($values) === $f->addMany($values));
    ensure($s2->open($n)->checkMany($values) === $ref->checkMany($values));
    ensure($f->statistics() == $ref->statistics());
    $s->verify($n);
    ensure($s->names() == [$n]);
    $raw = redisClient();
    $key = 'app:'.$o->key();
    ensure($raw->exists($key) === 1);
    $initial = $raw->hgetall($key);
    $pages = '';
    for ($i = 0; isset($initial["p:Demo:$i"]); $i++) {
        $pages .= substr($initial["p:Demo:$i"], 40);
    }
    ensure($pages === $ref->snapshot());
    $rev = $initial['m:Demo'];
    $f->add(1);
    ensure($rev !== $raw->hget($key, 'm:Demo'));
    rejects(LifecycleConflict::class, fn () => $s->rebuild($n, (function () use ($f) {
        yield 8;
        $f->add(1);
    })()));
    rejects(RuntimeException::class, fn () => $s->rebuild($n, (function () {
        yield 8;
        throw new RuntimeException;
    })()));
    ensure($f->statistics() == $ref->statistics());
    foreach (['s:0', 'm:Demo', 'p:Demo:0'] as $field) {
        $old = $raw->hget($key, $field);
        foreach ([null, '', 'bad', str_repeat('x', 1000000), substr($old, 0, -1), $initial['p:Demo:1']] as $bad) {
            if ($bad === null) {
                $raw->hdel($key, $field);
            } else {
                $raw->hset($key, $field, $bad);
            }
            $meta = $raw->hget($key, 'm:Demo');
            rejects(CorruptFilter::class, fn () => $s->verify($n));
            rejects(CorruptFilter::class, fn () => $f->checkMany($values));
            rejects(CorruptFilter::class, fn () => $f->addMany($values));
            ensure($raw->hget($key, 'm:Demo') === $meta);
            $raw->hset($key, $field, $old);
        }
    }
    $raw->expire($key, 60);
    rejects(CorruptFilter::class, fn () => $f->check(1));
    $raw->persist($key);
    $s->verify($n);
    $s->rebuild($n, $values);
    rejects(StaleFilterHandle::class, fn () => $f->info());
    $s->clear($n);
    $s->delete($n);
    $raw->set($key, 'wrong');
    rejects(StorageFailure::class, fn () => $s->exists($n));
    $raw->del($key);
    echo "$driver binary, prefix, integrity and lifecycle OK\n";
}
foreach ([['prefix' => '{inject}'], ['maxFilters' => 129], ['batchSize' => 0], ['namespace' => ''], ['maxFilterBytes' => 2097153]] as $args) {
    rejects(InvalidConfiguration::class, fn () => new RedisStoreOptions(...$args));
}
rejects(InvalidConfiguration::class, fn () => new RedisStore(new stdClass));
$native = redisClient('phpredis');
$native->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);
rejects(InvalidConfiguration::class, fn () => new RedisStore($native));
$small = new RedisStore(redisClient(), new RedisStoreOptions(maxFilterBytes: 1));
rejects(InvalidConfiguration::class, fn () => $small->create($n));
$native = redisClient('phpredis');
$native->setOption(Redis::OPT_MAX_RETRIES, 1);
rejects(InvalidConfiguration::class, fn () => new RedisStore($native));
rejects(InvalidConfiguration::class, fn () => new RedisStore(redisClient('predis', '{other}')));
$native->setOption(Redis::OPT_MAX_RETRIES, 0);
$native->multi();
rejects(InvalidConfiguration::class, fn () => new RedisStore($native));
$native->discard();
$native->pipeline();
rejects(InvalidConfiguration::class, fn () => new RedisStore($native));
$native->discard();
$store = new RedisStore($native);
$native->setOption(Redis::OPT_PREFIX, 'changed:');
rejects(InvalidConfiguration::class, fn () => $store->names());
$transport = new class(redisClient()->getConnection()->getParameters()) extends StreamConnection {};
rejects(InvalidConfiguration::class, fn () => new RedisStore(new Client($transport)));
echo "options OK\n";
