<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\UnsupportedCapability;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Redis\RedisStore;
use SunnyNath\Bloom\Drivers\Redis\RedisStoreOptions;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;

require __DIR__.'/../Redis/bootstrap.php';

foreach (['predis', 'phpredis'] as $driver) {
    rejects(UnsupportedCapability::class, fn () => new RedisBloomStore(redisClient($driver)));
    $s = new RedisStore(redisClient($driver), new RedisStoreOptions(bin2hex(random_bytes(10))));
    $n = new FilterName('portable');
    $s->create($n)->add(1);
    ensure($s->open($n)->mightContain(1));
    $s->delete($n);
    echo "$driver unsupported native endpoint refused, redis available\n";
}
