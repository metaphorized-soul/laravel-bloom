<?php

declare(strict_types=1);
use Predis\Client;
use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Exceptions\BloomException;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Redis\RedisStore;
use SunnyNath\Bloom\Drivers\Redis\RedisStoreOptions;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;

require __DIR__.'/bootstrap.php';
[, $root,$prefix,$job,$id] = $argv;

function gate(string $phase): void
{
    global $root,$id;
    touch("$root/$phase$id");
    $start = hrtime(true);
    while (! file_exists("$root/go$phase")) {
        ensure(hrtime(true) - $start < 20000000000);
        usleep(2000);
    }
}

final class FaultClient extends Client
{
    public string $target = '';

    public string $event = '';

    public int $calls = 0;

    public function executeRaw(array $arguments, &$error = null)
    {
        if ($arguments[3 + (int) $arguments[2]] !== $this->target || ($this->target === 'delete' && $arguments[2] === '7' && $arguments[12] === '')) {
            return parent::executeRaw($arguments, $error);
        }
        if ($this->event === 'killBefore') {
            gate('kill');
        }
        if ($this->event === 'throwBefore') {
            throw new RuntimeException('Before dispatch');
        }
        if ($this->event === 'script') {
            // Exercise a server error immediately before the sole write.
            $arguments[0] = 'EVAL';
            $script = file_get_contents(__DIR__.'/../../src/Drivers/Redis/bitmap.lua');
            $arguments[1] = str_replace(["call('HSET',key", "call('HDEL',key"], ["error('injected'); call('HSET',key", "error('injected'); call('HDEL',key"], $script);
        }
        $result = parent::executeRaw($arguments, $error);
        if ($error && str_starts_with($result, 'NOSCRIPT ')) {
            return $result;
        }
        if ($this->event === 'script' && (! $error || ! str_contains($result, 'injected'))) {
            throw new LogicException('Expected runtime failure before publication');
        }
        $this->calls++;
        if ($this->event === 'killAfter') {
            gate('kill');
        }
        if ($this->event === 'throwAfter') {
            throw new RuntimeException('Lost reply');
        }

        return $result;
    }
}

$client = str_contains($job, '_') && ! str_starts_with($job, 'check_')
    ? new FaultClient(redisClient('predis')->getConnection(), ['prefix' => 'workers:'])
    : redisClient($argv[5], 'workers:');
$native = ($argv[6] ?? '') === 'native';
$s = $native ? new RedisBloomStore($client, new RedisBloomStoreOptions($prefix, maxFilters: $job === 'quota' ? 1 : 128)) : new RedisStore($client, new RedisStoreOptions($prefix, maxFilters: $job === 'quota' ? 1 : 128));
$n = new FilterName('users');
$cfg = new FilterOptions(['capacity' => 30000 + ($job === 'mixed' ? $id % 2 : 0)]);
$seed = range(2000, 2049);
$new = range(3000, 3049);
$more = range(4000, 4009);
gate('ready');
try {
    if ($job === 'create') {
        $s->create($n, $cfg);
    } elseif ($job === 'mixed' || $job === 'compatible') {
        $s->getOrCreate($n, $cfg)->add((int) $id);
    } elseif ($job === 'quota') {
        $s->create(new FilterName("u$id"), $cfg);
    } elseif ($job === 'seed') {
        $s->getOrCreate($n, $cfg)->addMany($seed);
    } elseif ($job === 'extra') {
        $s->getOrCreate($n, $cfg)->addMany($more);
    } elseif ($job === 'different') {
        $s->create(new FilterName('other'), $cfg)->addMany(range(1, 400));
    } elseif ($job === 'writer' || $job === 'duplicate') {
        $f = $s->open($n);
        for ($i = 0; $i < 8; $i++) {
            $lo = $id * 400 + $i * 50;
            $f->addMany($job === 'writer' ? range($lo, $lo + 49) : $seed);
            if ($job === 'writer') {
                touch("$root/ack$lo");
            }
        }
    } elseif ($job === 'reader') {
        $f = $s->open($n);
        $start = hrtime(true);
        for ($i = 0; $i < 1600; $i += 50) {
            while (! file_exists("$root/ack$i")) {
                ensure($f->mightContain(2000) && hrtime(true) - $start < (getenv('BLOOM_REDIS_EMULATED') ? 90000000000 : 18000000000));
                usleep(3000);
            }
            ensure(! in_array(false, $f->mightContainMany(range($i, $i + 49)), true));
        }
    } elseif ($job === 'contend') {
        $s->rebuild($n, $new);
    } elseif ($job === 'race') {
        $s->rebuild($n, (function () use ($new) {
            gate('held');
            yield from $new;
        })());
    } elseif ($job === 'watch') {
        $f = $s->open($n);
        gate('held');
        $f->add(42);
    } elseif ($job === 'add') {
        $s->open($n)->addMany($new);
    } elseif ($job === 'clear') {
        $s->clear($n);
    } elseif ($job === 'delete') {
        $s->delete($n);
    } elseif ($job === 'recreate') {
        $s->delete($n);
        $s->create($n, $cfg);
    } elseif (str_starts_with($job, 'check_')) {
        $state = explode('_', $job)[1];
        if ($state === 'absent') {
            ensure(! $s->exists($n));
        } else {
            $values = match ($state) {
                'empty' => [],'old' => $seed,'both' => [...$seed, ...$new],'new' => $new,'compatible' => range(0, 3),'union' => [...$seed, ...range(0, 1599)]
            };
            if (str_ends_with($job, '_extra')) {
                array_push($values, ...$more);
            }
            if (! $native) {
                $s->verifyScope();
            }
            $s->verify($n);
            $f = $s->open($n);
            ensure(! in_array(false, $f->mightContainMany($values), true));
            if ($native) {
                $info = $f->nativeInfo();
                ensure($info->requested == $cfg && $info->items <= count($values) && ($values === [] ? $info->items === 0 : $info->items > 0));
                $physical = 'workers:'.$s->options->root.':users:data:'.$info->generation;
                ensure(redisClient()->executeRaw(['BF.CARD', $physical]) === $info->items);
                if ($state === 'union') {
                    file_put_contents("$root/counters", json_encode(['items' => $info->items, 'capacity' => $info->capacity, 'filters' => $info->subfilters], JSON_THROW_ON_ERROR));
                    ensure(! in_array(false, $s->open(new FilterName('other'))->mightContainMany(range(1, 400)), true));
                }
                exit('ok');
            }
            $ref = StandardBloomFilter::create($n, $cfg);
            $ref->addMany($values);
            ensure($f->info()->options == $cfg);
            $fields = redisClient()->hgetall('workers:'.$s->options->key());
            $image = '';
            for ($i = 0; isset($fields["p:users:$i"]); $i++) {
                $image .= substr($fields["p:users:$i"], 40);
            }
            ensure($ref->snapshot() === $image && $ref->statistics() == $f->statistics());
        }
    } else {
        [$op,$event] = explode('_', $job);
        $client->target = $native && $op === 'replace' ? 'commit' : $op;
        $client->event = $event;
        try {
            match ($op) {
                'create' => $s->create($n, $cfg),'add' => $s->open($n)->addMany($new),'begin','fill','replace' => $s->rebuild($n, $new),'delete' => $s->delete($n)
            };
            ensure(false);
        } catch (StorageFailure $e) {
            ensure($client->calls === ($event === 'throwBefore' ? 0 : 1));
        }
    }
    echo 'ok';
} catch (BloomException $e) {
    if ($e instanceof StorageFailure) {
        fwrite(STDERR, $e->getMessage());
    }
    echo (new ReflectionClass($e))->getShortName();
}
