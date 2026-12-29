<?php

declare(strict_types=1);
use Predis\Client;
use SunnyNath\Bloom\Drivers\Redis\RedisStore;
use SunnyNath\Bloom\Drivers\Redis\RedisStoreOptions;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';
if ($path = getenv('BLOOM_REDIS_AUTOLOAD')) {
    require_once $path;
}
function redisClient(?string $client = null, string $prefix = ''): object
{
    $port = (int) getenv('BLOOM_REDIS_PORT');
    if ($port < 1) {
        throw new RuntimeException('Set a disposable BLOOM_REDIS_PORT.');
    }
    $password = getenv('BLOOM_REDIS_TEST_PASSWORD');
    if (($client ?? (getenv('BLOOM_REDIS_CLIENT') ?: 'predis')) === 'predis') {
        $parameters = ['host' => '127.0.0.1', 'port' => $port];
        if ($password) {
            $parameters['password'] = $password;
        }

        return new Client($parameters, ['prefix' => $prefix]);
    }
    $r = new Redis;
    $r->connect('127.0.0.1', $port, 3);
    if ($password) {
        $r->auth($password);
    }
    $r->setOption(Redis::OPT_MAX_RETRIES, 0);
    $r->setOption(Redis::OPT_PREFIX, $prefix);

    return $r;
}
function redisStore(?string $scope = null, int $max = 128): RedisStore
{
    return new RedisStore(redisClient(), new RedisStoreOptions($scope ?? bin2hex(random_bytes(10)), maxFilters: $max));
}
function ensure(bool $ok): void
{
    if (! $ok) {
        throw new RuntimeException('Redis assertion failed');
    }
}
function rejects(string $type, callable $fn): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $type) {
            return;
        }throw $e;
    }
    throw new RuntimeException("Expected $type");
}
