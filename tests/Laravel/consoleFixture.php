<?php

declare(strict_types=1);

use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;
use SunnyNath\Bloom\Drivers\Redis\RedisStoreOptions;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;
use SunnyNath\Bloom\Laravel\DriverRegistry;

require_once __DIR__.'/consoleStores.php';

if (getenv('CLI_CLIENT') && ($path = getenv('BLOOM_REDIS_AUTOLOAD'))) {
    require_once $path;
}
$app->booted(static function () use ($app): void {
    $scope = getenv('CLI_SCOPE');
    $registry = $app->make(DriverRegistry::class);
    $registry->extend('broken', static function (): never {
        throw new RuntimeException('redis://secret-canary@invalid');
    });
    $registry->extend('example', static fn () => new MemoryStore);
    $registry->extend('Test_1-X', static function (): never {
        touch(base_path('invoked'));
        throw new RuntimeException('secret-canary');
    });
    $file = static fn () => new FileStore(new FileStoreOptions(storage_path($scope)));
    $registry->extend('legacy', static fn () => new LegacyConsoleStore($file()));
    $registry->extend('race', static fn () => new RacingConsoleStore($file()));
    $client = getenv('CLI_CLIENT');
    if ($client) {
        config(['database.redis' => ['client' => $client, 'primary' => ['host' => '127.0.0.1', 'port' => (int) getenv('BLOOM_REDIS_PORT'), 'password' => getenv('BLOOM_REDIS_TEST_PASSWORD'), 'max_retries' => 0]]]);
        foreach (['redis', 'redisbloom'] as $type) {
            config(["bloom.drivers.$type.connection" => 'primary', "bloom.drivers.$type.namespace" => $scope]);
        }
        if ($client === 'phpredis' && (int) $app->version() <= 11) {
            $app->make('redis')->connection('primary')->client()->setOption(Redis::OPT_MAX_RETRIES, 0);
        }

        $damage = getenv('CLI_DAMAGE');
        if (in_array($damage, ['redis', 'redisbloom'], true)) {
            $key = $damage === 'redis' ? (new RedisStoreOptions($scope))->key() : (new RedisBloomStoreOptions($scope))->root;
            $app->make('redis')->connection('primary')->hdel($key, $damage === 'redis' ? 'p:users:0' : 'm:users');
        }

        return;
    }
    $user = getenv('BLOOM_TEST_USER');
    foreach (['sqlite', 'postgres', 'mysql', 'mariadb'] as $host) {
        $prefix = $scope.'_';
        config(["database.connections.$host" => $host === 'sqlite' ? ['driver' => 'sqlite', 'database' => base_path('cli.sqlite')] : [
            'driver' => $host === 'postgres' ? 'pgsql' : 'mysql', 'host' => $host, 'database' => $user, 'username' => $user, 'password' => getenv('BLOOM_TEST_PASSWORD')],
            "bloom.drivers.$host" => ['driver' => 'database', 'connection' => $host, 'namespace' => 'integration', 'table_prefix' => $prefix]]);
        if (getenv('CLI_DAMAGE') === $host && preg_match('/^c[a-f0-9]{10}$/D', $scope)) {
            $options = new DatabaseStoreOptions('integration', $prefix);
            $app->make('db')->connection($host)->table($prefix.'filters')->where('filter_id', $options->key('users'))->update(['checksum' => str_repeat('0', 64)]);
        }
        if (getenv('CLI_INSTALL') === $host) {
            DatabaseSchema::install($app->make('db')->connection($host)->getPdo(), new DatabaseStoreOptions('integration', $prefix));
        }
    }
});
