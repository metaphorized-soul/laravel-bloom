<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Redis\RedisStore;

require __DIR__.'/bootstrap.php';

$r = redisClient();
$a = new FilterName('A');
$b = new FilterName('B');
$one = new FilterOptions(['capacity' => 1000]);
$many = new FilterOptions(['capacity' => 5000]); // Three pages.
function unchanged(object $r, string $key, callable ...$operations): void
{
    // Only small, private test scopes.
    $before = $r->hgetall($key);
    ksort($before);
    foreach ($operations as $fn) {
        rejects(CorruptFilter::class, $fn);
        $after = $r->hgetall($key);
        ksort($after);
        ensure($after === $before);
    }
}

foreach ([$one, $many] as $from) {
    foreach ([$one, $many] as $to) {
        $s = redisStore();
        $key = $s->options->key();
        $f = $s->create($a, $from);
        $f->add(1);
        $original = $r->hgetall($key);
        foreach (range(0, $from === $one ? 0 : 2) as $i) {
            $id = "p:A:$i";
            $r->hdel($key, $id);
            $orphans = ['p:B:0' => $original[$id], 'p:A:99' => '', 'm:foreign' => 'bad', str_repeat('x', 8192) => 'extra'];
            if ($to === $many) {
                $orphans += ['p:B:1' => '', 'p:B:2' => str_repeat('x', 65536)];
            }
            foreach ($orphans as $dest => $data) {
                $r->hset($key, $dest, $data);
                ensure($r->hlen($key) === count($original));
                ensure($s->names() == [$a]);
                $s->open($a);
                unchanged($r, $key, fn () => $s->create($b, $to), fn () => $s->getOrCreate($b, $to),
                    fn () => $s->verifyScope(), fn () => $s->verify($a), fn () => $f->checkMany(range(1, 50)),
                    fn () => $f->addMany(range(1, 50)), fn () => $s->clear($a), fn () => $s->rebuild($a, [2]), fn () => $s->delete($a));
                $r->hdel($key, $dest);
            }
            $r->hset($key, $id, $original[$id]);
        }
        $s->verifyScope();
        $r->del($key);
    }
}

$s = redisStore();
$key = $s->options->key();
$other = new RedisStore(redisClient('phpredis', 'shared:'), $s->options);
$s = new RedisStore(redisClient('predis', 'shared:'), $s->options);
$key = 'shared:'.$key;
$old = $s->create($a, $one);
$old->add("\0\xff");
$before = $r->hgetall($key);
$peer = $other->open($a);
ensure($peer->mightContain("\0\xff"));
$peer->add("\0\xff");
ensure($before['m:A'] !== $r->hget($key, 'm:A') && $before['p:A:0'] === $r->hget($key, 'p:A:0'));
$other->verify($a);
$other->rebuild($a, [1]);
rejects(StaleFilterHandle::class, fn () => $old->add(2));
ensure(! redisStore($s->options->namespace)->exists($a));
$f = $s->open($a);
$valid = $r->hgetall($key);
foreach ([$before['p:A:0'], str_repeat('x', 40).substr($valid['p:A:0'], 40)] as $bad) {
    $r->hset($key, 'p:A:0', $bad);
    $s->verifyScope(); // Ownership alone cannot validate bytes.
    unchanged($r, $key, fn () => $s->verify($a), fn () => $f->check(1), fn () => $f->add(2));
}
$r->hset($key, 'p:A:0', $valid['p:A:0']);
foreach (['s:0', 'm:A', null] as $remove) {
    if ($remove !== null) {
        $r->hdel($key, $remove);
    }
    $r->hset($key, 's:1', sha1($key."\0s:1\0A").'A');
    unchanged($r, $key, fn () => $s->names(), fn () => $s->open($a), fn () => $s->verifyScope(), fn () => $s->create($b));
    $r->hdel($key, 's:1');
    if ($remove !== null) {
        $r->hset($key, $remove, $valid[$remove]);
    }
}
$r->del($key);
echo "Balanced corruption, ownership, exact images and cross-client fences OK\n";

$s = redisStore();
$max = new FilterOptions(['capacity' => 1166896]);
$f = $s->create($a, $max);
$f->addMany(range(1, 128));
$s->verify($a);
$s->rebuild($a, [1, 2]);
ensure($r->hstrlen($s->options->key(), 'p:A:511') === 4136);
for ($i = 1; $i < 128; $i++) {
    $s->create(new FilterName("n$i"), $one);
}
$s->verifyScope();
ensure(count($s->names()) === 128);
rejects(InvalidConfiguration::class, fn () => $s->create($b, $one));
echo "512 pages, 128 slots OK\n";
$r->del($s->options->key());
