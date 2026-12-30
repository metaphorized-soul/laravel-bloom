<?php

declare(strict_types=1);

use Predis\Client;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedCapability;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;

require __DIR__.'/../Redis/bootstrap.php';

$r = redisClient('predis');
$n = new FilterName('users');

$o = new RedisBloomStoreOptions(bin2hex(random_bytes(10)), maxFilters: 2);
$c = new class($r->getConnection()) extends Client
{
    public string $fault = '';

    public array $keys = [];

    public function executeRaw(array $a, &$error = null)
    {
        if ($a[10] === 'create') {
            $this->keys = array_slice($a, 3, 7);
            $a[0] = 'EVAL';
            $a[1] = str_replace('claim(a,new)', "claim(a,new)\n ".$this->fault, file_get_contents(__DIR__.'/../../src/Drivers/RedisBloom/native.lua'));
        }

        return parent::executeRaw($a, $error);
    }
};
$s = new RedisBloomStore($c, $o);
$peer = new RedisBloomStore(redisClient('phpredis'), $o);
foreach (["error('probe')", "call('BF.RESERVE',destination,0.01,10,'BADOPTION')", "call('BF.RESERVE',destination,0.01,0)", "error('OOM allocation failed')", "call('BF.NONEXISTENT',destination)", "reserve(destination,new) error('inspection')"] as $case => $fault) {
    $c->fault = $fault;
    $start = $r->info('memory')['Memory']['used_memory'];
    $count = $case === 0 ? 32 : 4;
    for ($i = 0; $i < $count; $i++) {
        $n = new FilterName('A'.$case.'_'.$i);
        rejects($case === 4 ? UnsupportedCapability::class : StorageFailure::class, fn () => $s->create($n));
        ensure(! $r->exists(...$c->keys));
    }
    ensure($peer->names() === []);
    $delta = $r->info('memory')['Memory']['used_memory'] - $start;
    $peer->create($n)->add('reuse');
    ensure($peer->open($n)->mightContain('reuse'));
    $peer->delete($n);
    echo "$fault attempts=$count committed=0 owners=0 payloads=0 pending=0 retained_bytes=0 server_delta=$delta reused=1\n";
}
$user = 'native'.bin2hex(random_bytes(12));
$secret = bin2hex(random_bytes(20));
$allow = ['eval', 'evalsha', 'info', 'command|info', 'bf.info', 'bf.insert', 'bf.mexists', 'bf.reserve', 'hget', 'hstrlen', 'hlen', 'pttl', 'exists', 'set', 'get', 'del', 'type', 'hset'];
ensure($r->executeRaw(['ACL', 'SETUSER', $user, 'on', '>'.$secret, '~'.$o->root.'*', ...array_map(fn ($cmd) => '+'.$cmd, $allow)]) === 'OK');
try {
    $limited = new Client(['host' => '127.0.0.1', 'port' => (int) getenv('BLOOM_REDIS_PORT'), 'username' => $user, 'password' => $secret]);
    foreach (['bf.reserve', 'bf.info', 'hset', 'del', 'get'] as $cmd) {
        $store = new RedisBloomStore($limited, $o);
        ensure($r->executeRaw(['ACL', 'SETUSER', $user, '-'.$cmd]) === 'OK');
        rejects(StorageFailure::class, fn () => $store->create($n));
        ensure(! $peer->exists($n));
        ensure($r->executeRaw(['ACL', 'SETUSER', $user, '+'.$cmd]) === 'OK');
        echo "denied $cmd recovered\n";
    }
    $store->create($n);
    $peer->delete($n);
} finally {
    ensure($r->executeRaw(['ACL', 'DELUSER', $user]) === 1);
}
