<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;

require __DIR__.'/../Redis/bootstrap.php';

$r = redisClient('predis');
$n = new FilterName('users');

foreach (['before', 'between', 'commit', 'slow', 'exception', 'lease', 'stage', 'stolen', 'reentrant', 'mismatch'] as $case) {
    $o = new RedisBloomStoreOptions(bin2hex(random_bytes(12)), batchSize: 1);
    $s = new RedisBloomStore($r, $o);
    $other = new RedisBloomStore(redisClient('phpredis'), $o);
    $base = $o->root.':users';
    $stage = $base.':stage';
    $lease = $base.':lease';
    $f = $s->create($n);
    $f->add('old');
    $stream = (function () use ($r, $stage, $lease, $other, $n, $case) {
        if ($case === 'slow') {
            $r->executeRaw(['EVAL', "redis.call('PEXPIRE',KEYS[1],5000); return redis.call('PEXPIRE',KEYS[2],5000)", 2, $lease, $stage]);
            usleep(200000);
        }
        if ($case !== 'before') {
            yield 'new';
        }
        if ($case === 'slow') {
            ensure($r->pttl($lease) > 250000 && $r->pttl($stage) > 250000);
        } elseif ($case === 'exception') {
            throw new DomainException;
        } elseif ($case === 'reentrant') {
            rejects(LifecycleConflict::class, fn () => $other->rebuild($n, []));
        } elseif ($case === 'stolen') {
            $r->executeRaw(['SET', $lease, 'foreign', 'KEEPTTL']);
        } elseif ($case === 'mismatch') {
            $r->pexpire($stage, 30000);
        } elseif ($case === 'lease') {
            $r->del($lease);
        } elseif ($case === 'stage') {
            $r->del($stage);
        } else {
            $r->pexpire($stage, 1);
            $r->pexpire($lease, 1);
            usleep(60000);
            if ($case === 'commit') {
                return;
            }
        }
        yield 'next';
    })();
    $run = fn () => $s->rebuild($n, $stream);
    if (in_array($case, ['slow', 'reentrant'], true)) {
        $run();
        ensure($other->open($n)->mightContain('new'));
        ensure(! $r->exists($lease, $stage));
    } else {
        rejects($case === 'exception' ? DomainException::class : LifecycleConflict::class, $run);
        ensure($other->open($n)->mightContain('old'));
        if ($case === 'stolen') {
            ensure($r->get($lease) === 'foreign');
        }
        if (! $r->exists($stage, $lease)) {
            $other->rebuild($n, ['old']);
        }
    }
    ensure($r->pttl($base.':data:'.$other->verify($n)->generation) === -1);
    $s->delete($n);
    echo "$case OK\n";
}
