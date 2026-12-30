<?php

declare(strict_types=1);

use Predis\Client;
use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\RedisBloom\NativeCapacityExceeded;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;

require __DIR__.'/../Redis/bootstrap.php';

$r = redisClient('predis');
$n = new FilterName('users');

foreach (['before', 'denied', 'lost', 'partial', 'duplicate', 'success'] as $case) {
    $o = new RedisBloomStoreOptions(bin2hex(random_bytes(12)), scaling: false);
    $peer = new RedisBloomStore(redisClient('phpredis'), $o);
    $c = new class($r->getConnection()) extends Client
    {
        public string $mode = '';

        public function executeRaw(array $a, &$error = null)
        {
            if ($a[10] !== 'add') {
                return parent::executeRaw($a, $error);
            }
            $script = file_get_contents(__DIR__.'/../../src/Drivers/RedisBloom/native.lua');
            $a[0] = 'EVAL';
            $a[1] = match ($this->mode) {
                'before' => str_replace('h.rev=nonce', "error('failed fence')", $script),
                'denied' => str_replace("values=redis.pcall('BF.INSERT'", "values=redis.pcall('BF.INVALID'", $script),
                default => $script
            };
            $reply = parent::executeRaw($a, $error);
            if ($this->mode === 'lost') {
                ensure($reply === ['ok', '1']);
                throw new RuntimeException('lost reply');
            }

            return $reply;
        }
    };
    $store = new RedisBloomStore($c, $o);
    $f = $store->create($n, new FilterOptions(['capacity' => 3, 'error_rate' => 0.000001]));
    $f->add('old');
    $before = $f->nativeInfo();
    $c->mode = $case;
    $stream = (function () use ($f, $case, $before, $n, $o) {
        yield 'old';
        if ($case === 'partial') {
            rejects(NativeCapacityExceeded::class, fn () => $f->addMany(['x', 'y', 'z', 'w']));
        } elseif (in_array($case, ['lost', 'before', 'denied'], true)) {
            rejects(StorageFailure::class, fn () => $f->add('x'));
        } else {
            $f->add($case === 'duplicate' ? 'old' : 'x');
        }
        $fresh = (new RedisBloomStore(redisClient('phpredis'), $o))->open($n);
        $after = $fresh->nativeInfo();
        ensure($before->generation === $after->generation && ($before->revision === $after->revision) === ($case === 'before'));
        ensure($fresh->mightContain('old'));
        if (in_array($case, ['success', 'partial', 'lost'], true)) {
            ensure($fresh->mightContain('x'));
        }
        if ($case === 'partial') {
            ensure($fresh->mightContain('y'));
        }
        echo json_encode([$case, $before->generation, $before->revision, $after->generation, $after->revision, $after->items])."\n";
    })();
    if ($case === 'before') {
        $peer->rebuild($n, $stream);
    } else {
        rejects(LifecycleConflict::class, fn () => $peer->rebuild($n, $stream));
    }
    $live = $peer->open($n);
    $live->add('old');
    ensure($live->mightContain('old'));
    if (in_array($case, ['success', 'partial', 'lost'], true)) {
        ensure($live->mightContain('x'));
    }
    $peer->delete($n);
}
