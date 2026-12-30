<?php

declare(strict_types=1);

use Predis\Response\ServerException;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;

require __DIR__.'/bootstrap.php';

// Explicit opt-in for a fresh, disposable 32 MiB volatile-ttl test process.
ensure(getenv('BLOOM_REDIS_EVICTION_TEST') === 'private');
$client = redisClient();
$memory = $client->info('memory');
ensure((int) $memory['Memory']['maxmemory'] === 33554432 && $memory['Memory']['maxmemory_policy'] === 'volatile-ttl');
ensure($client->dbsize() === 0);
$native = ($argv[1] ?? '') === 'redisbloom';
$store = $native ? new RedisBloomStore($client, new RedisBloomStoreOptions(bin2hex(random_bytes(8)))) : redisStore();
$name = new FilterName('eviction');
$handle = $store->create($name);
$handle->add('retained');
$key = $native ? $store->options->root.':eviction:data:'.$handle->nativeInfo()->generation : $store->options->key();
$client->expire($key, 3600);
rejects(CorruptFilter::class, fn () => $handle->check('retained'));
$before = (int) $client->info('stats')['Stats']['evicted_keys'];
for ($i = 0; $i < 40 && $client->exists($key); $i++) {
    try {
        $client->set($key.':pressure:'.$i, str_repeat('x', 1048576));
    } catch (ServerException $e) {
        if (! str_starts_with($e->getMessage(), 'OOM ')) {
            throw $e;
        }
        break;
    }
}
for ($j = 0; $j < $i; $j++) {
    $client->del($key.':pressure:'.$j);
}
ensure(! $client->exists($key) && (int) $client->info('stats')['Stats']['evicted_keys'] > $before);
if ($native) {
    rejects(CorruptFilter::class, fn () => $handle->check('retained'));
    rejects(CorruptFilter::class, fn () => $handle->add(1));
    rejects(CorruptFilter::class, fn () => $store->getOrCreate($name));
    ensure(! $client->exists($key));
} else {
    rejects(StaleFilterHandle::class, fn () => $handle->check('retained'));
}
echo "Evictions $before -> ".$client->info('stats')['Stats']['evicted_keys']."\n";
echo "Real isolated eviction detected, stale handle refused\n";
