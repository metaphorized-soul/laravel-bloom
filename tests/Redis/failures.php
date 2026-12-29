<?php

declare(strict_types=1);
use Predis\Client;
use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedStorageFormat;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Redis\RedisStore;
use SunnyNath\Bloom\Drivers\Redis\RedisStoreOptions;

require __DIR__.'/bootstrap.php';

final class CacheMiss extends Client
{
    public array $attempts = [];

    public bool $reject = false;

    public function executeRaw(array $arguments, &$error = null)
    {
        $this->attempts[] = $arguments[0];
        if ($arguments[0] === 'EVALSHA') {
            $arguments[1] = bin2hex(random_bytes(20));
        } elseif ($this->reject) {
            $arguments[1] = 'not valid lua!';
        }

        return parent::executeRaw($arguments, $error);
    }
}
// No socket exists at this random test path.
$offline = new Client(['scheme' => 'unix', 'path' => __DIR__.'/missing-'.bin2hex(random_bytes(10))]);
rejects(StorageFailure::class, fn () => (new RedisStore($offline))->names());
if (defined('Redis::OPT_COMPRESSION')) {
    $compressed = new class extends Redis
    {
        public function getOption(int $option): mixed
        {
            return $option === Redis::OPT_COMPRESSION ? 1 : 0;
        }
    };
    rejects(InvalidConfiguration::class, fn () => new RedisStore($compressed));
}
$o = new RedisStoreOptions(bin2hex(random_bytes(10)));
$n = new FilterName('users');
$cfg = new FilterOptions(['capacity' => 1]);
$key = $o->key();
$raw = redisClient();
$c = new CacheMiss(redisClient()->getConnection());
$s = new RedisStore($c, $o);
$f = $s->create($n, $cfg);
ensure($c->attempts === ['EVALSHA', 'EVAL']);
$original = $raw->hgetall($key);
$c->reject = true;
rejects(StorageFailure::class, fn () => $f->add(7));
ensure(redisClient()->hgetall($key) === $original);
$s = new RedisStore(redisClient(), $o);
$f = $s->open($n);
$meta = $original['m:users'];
$body = substr(substr($meta, 40), 0, -35);
foreach (['redis-v1' => 'other-v1', '|users|' => '|other|', '|13|6|2' => '|14|6|2'] as $a => $b) {
    $record = str_replace($a, $b, substr($meta, 40));
    $raw->hset($key, 'm:users', sha1($key."\0m:users\0".$record).$record);
    rejects($a === 'redis-v1' ? UnsupportedStorageFormat::class : CorruptFilter::class, fn () => $s->open($n));
}
$raw->hset($key, 'm:users', $meta);
$bad = "\0\1";
$raw->hset($key, 'p:users:0', sha1($body."\0".'0'."\0".$bad).$bad);
rejects(CorruptFilter::class, fn () => $f->add(0));
$raw->hset($key, 'p:users:0', $original['p:users:0']);
$removed = $raw->hdel($key, 'p:users:0');
ensure($removed === 1);
rejects(CorruptFilter::class, fn () => $s->getOrCreate($n, $cfg));
$raw->hset($key, 'p:users:0', $original['p:users:0']);
$verify = function (array $values) use ($n, $cfg, $o, $key) {
    $fresh = redisClient();
    $store = new RedisStore($fresh, $o);
    $store->verify($n);
    $ref = StandardBloomFilter::create($n, $cfg);
    $ref->addMany($values);
    ensure($ref->snapshot() === substr($fresh->hget($key, 'p:users:0'), 40));
    ensure($ref->statistics() == $store->open($n)->statistics());
};
$verify([]);
$f->add(7);
$verify([7]);
echo "NOSCRIPT, script rejection, descriptor, padding, missing page and fresh recovery OK\n";

// Only run this script on a private disposable server.
$user = 'bloomtest'.bin2hex(random_bytes(8));
$secret = bin2hex(random_bytes(16));
$raw->executeRaw(['ACL', 'SETUSER', $user, 'on', '>'.$secret, '~'.$key, '+eval', '+evalsha', '+info', '+pttl', '+hlen', '+hget', '+hstrlen', ...($raw->executeRaw(['EVAL', 'return redis.REDIS_VERSION_NUM', 0]) >= 0x070400 ? ['+hpttl'] : [])], $error);
ensure(! $error);
try {
    $limited = new Client(['host' => '127.0.0.1', 'port' => (int) getenv('BLOOM_REDIS_PORT'), 'username' => $user, 'password' => $secret]);
    // Deny HEXISTS in a valid scope. No destination field may be published.
    $snapshot = $raw->hgetall($key);
    rejects(StorageFailure::class, fn () => (new RedisStore($limited, $o))->create(new FilterName('denied'), $cfg));
    ensure($snapshot === $raw->hgetall($key));
    $reader = (new RedisStore($limited, $o))->open($n);
    ensure($reader->mightContain(7));
    rejects(StorageFailure::class, fn () => $reader->add(8));
    $verify([7]);
} finally {
    ensure($raw->executeRaw(['ACL', 'DELUSER', $user]) === 1);
}
$f->add(8);
$verify([7, 8]);
$lost = redisClient();
$handle = (new RedisStore($lost, $o))->open($n);
$id = $lost->executeRaw(['CLIENT', 'ID']);
ensure($raw->executeRaw(['CLIENT', 'KILL', 'ID', (string) $id]) === 1);
rejects(StorageFailure::class, fn () => $handle->add(9));
rejects(StorageFailure::class, fn () => $handle->info());
$verify([7, 8]);
$f->add(9);
$verify([7, 8, 9]);
$raw->del($key);
rejects(StaleFilterHandle::class, fn () => $f->mightContain(7));
ensure(! $s->exists($n));
$preflight = new class(redisClient()->getConnection()) extends Client
{
    public bool $injected = false;

    public function executeRaw(array $arguments, &$error = null)
    {
        $arguments[0] = 'EVAL';
        $arguments[1] = str_replace("requireValid(call('HEXISTS',key,pageId(i))", "if i==1 then error('destination failure') end; requireValid(call('HEXISTS',key,pageId(i))", file_get_contents(__DIR__.'/../../src/Drivers/Redis/bitmap.lua'));
        $reply = parent::executeRaw($arguments, $error);
        if (! $error || ! str_contains($reply, 'destination failure')) {
            throw new LogicException('Missing injected destination failure');
        }
        $this->injected = true;

        return $reply;
    }
};
$s->create($n, $cfg);
$snapshot = $raw->hgetall($key);
rejects(StorageFailure::class, fn () => (new RedisStore($preflight, $o))->create(new FilterName('other')));
ensure($preflight->injected && $raw->hgetall($key) === $snapshot);
$s->delete($n);
foreach (['NOSCRIPT No matching script. Please use EVAL.', 'NOSCRIPT unexpected', 'MOVED 1 host', 'ASK 1 host', 'BUSY', 'READONLY', 'OOM', 3, [false]] as $reply) {
    $fake = new class(redisClient()->getConnection()) extends Client
    {
        public int $calls = 0;

        public mixed $reply;

        public function executeRaw(array $arguments, &$error = null)
        {
            $this->calls++;
            $error = is_string($this->reply) && $this->reply !== 'NOSCRIPT No matching script. Please use EVAL.';

            return $this->reply;
        }
    };
    $fake->reply = $reply;
    rejects(StorageFailure::class, fn () => (new RedisStore($fake, $o))->names());
    ensure($fake->calls === 1);
}
echo "ACL denial, client disconnect, whole-key loss and stale refusal OK\n";
