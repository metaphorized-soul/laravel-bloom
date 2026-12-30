<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Drivers\Redis\RedisStore;
use SunnyNath\Bloom\Drivers\Redis\RedisStoreOptions;

spl_autoload_register(static function (string $type) {
    require 'src/'.str_replace('\\', '/', substr($type, strlen('SunnyNath\\Bloom\\'))).'.php';
});
$client = new Redis;
$client->connect('127.0.0.1');
$client->auth(getenv('BLOOM_UPGRADE_KEY'));
$client->setOption(Redis::OPT_MAX_RETRIES, 0);
$store = new RedisStore($client, new RedisStoreOptions(getenv('BLOOM_UPGRADE_SCOPE')));
$name = new FilterName('old');
if ($argv[1] === 'produce') {
    $store->create($name)->addMany([1, "test\0"]);
} else {
    $new = new FilterName('new');
    $store->createScalable($new, new ScalableFilterOptions(['capacity' => 1, 'max_layers' => 3]))->addMany([1, 2, 3]);
    $store->verify($name);
    if ($store->open($name)->mightContainMany([1, "test\0"]) !== [true, true]) {
        throw new RuntimeException('Redis upgrade failure');
    }
    $store->delete($new);
    $store->delete($name);
}
echo $argv[1]." Redis OK\n";
