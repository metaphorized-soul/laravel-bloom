<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Drivers\Redis\RedisStoreOptions;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;
use SunnyNath\Bloom\Laravel\Facades\Bloom;

[, $major,$client] = $argv;
$driver = $argv[3] ?? 'redis';
$port = (int) getenv('BLOOM_REDIS_PORT');
if (! $port || ! in_array($major, ['10', '11', '12', '13'], true)) {
    throw new InvalidArgumentException;
}
chdir(__DIR__.'/../../.build/consumer-'.$major);
require 'vendor/autoload.php';
if ($path = getenv('BLOOM_REDIS_AUTOLOAD')) {
    require_once $path;
}
$app = require 'bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$fail = static function (Throwable $e): void {
    fwrite(STDERR, $e::class.' '.$e->getMessage().PHP_EOL);
    exit(1);
};
set_exception_handler($fail);
if ($app->resolved('redis')) {
    throw new RuntimeException('Eager Redis connection');
}
if ($kernel->call('config:cache') !== 0) {
    throw new RuntimeException('Cache failed');
}
try {
    $app = require 'bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    set_exception_handler($fail);
    if (! $app->configurationIsCached() || config('bloom.default') !== 'memory' || config("bloom.drivers.$driver.driver") !== $driver) {
        throw new RuntimeException('Unexpected defaults');
    }
    $scope = bin2hex(random_bytes(8));
    $params = ['host' => '127.0.0.1', 'port' => $port, 'prefix' => 'laravel:', 'max_retries' => 0];
    if ($password = getenv('BLOOM_REDIS_TEST_PASSWORD')) {
        $params['password'] = $password;
    }
    config(['database.redis' => ['client' => $client, 'primary' => $params, 'secondary' => ['prefix' => 'second:'] + $params],
        "bloom.drivers.$driver.connection" => 'primary', "bloom.drivers.$driver.namespace" => $scope,
        'bloom.drivers.separate' => ['driver' => $driver, 'connection' => 'secondary', 'namespace' => $scope]]);
    config(['bloom.drivers.redis.connection' => 'primary', 'bloom.drivers.redis.namespace' => $scope]);
    // Older Laravel connectors ignore max_retries. Configure only these private test clients.
    if ($client === 'phpredis' && (int) $major <= 11) {
        foreach (['primary', 'secondary'] as $connection) {
            $app->make('redis')->connection($connection)->client()->setOption(Redis::OPT_MAX_RETRIES, 0);
        }
    }
    Bloom::driver($driver)->create('sample')->add("hi\0🌱");
    if (Bloom::driver('separate')->exists('sample')) {
        throw new RuntimeException('Prefix leak');
    }
    if ($driver === 'redisbloom') {
        if (Bloom::driver('redis')->exists('sample')) {
            throw new RuntimeException('Bitmap namespace leak');
        }
        Bloom::driver('redis')->create('sample')->add(42);
        Bloom::driver('redis')->delete('sample');
    }
    $app->forgetScopedInstances();
    if (! Bloom::driver($driver)->filter('sample')->mightContain("hi\0🌱")) {
        throw new RuntimeException('Scope lost');
    }
    // Simulate an unavailable secondary scope without touching the primary.
    $manager = $app->make('redis');
    $secondary = $manager->connection('secondary')->client();
    $key = 'second:'.($driver === 'redis' ? (new RedisStoreOptions($scope))->key() : (new RedisBloomStoreOptions($scope))->root);
    $raw = static fn (...$args) => $client === 'phpredis' ? $secondary->rawCommand(...$args) : $secondary->executeRaw($args);
    $raw('SET', $key, 'wrong');
    try {
        Bloom::driver('separate')->exists('sample');
        throw new RuntimeException('Wrong type accepted');
    } catch (StorageFailure) {
        $raw('DEL', $key);
    }
    $manager->purge('secondary');
    $app->forgetScopedInstances();
    $fresh = $manager->connection('secondary')->client();
    if ($client === 'phpredis' && (int) $major <= 11) {
        $fresh->setOption(Redis::OPT_MAX_RETRIES, 0);
    }
    if ($fresh === $secondary || Bloom::driver('separate')->exists('sample')) {
        throw new RuntimeException('Worker reconnection failed');
    }
    Bloom::driver($driver)->delete('sample');
    echo "Laravel $major $client $driver OK\n";
} finally {
    $kernel->call('config:clear');
}
