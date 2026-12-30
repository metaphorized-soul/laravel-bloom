<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Redis\RedisStore;
use SunnyNath\Bloom\Drivers\Redis\RedisStoreOptions;

require __DIR__.'/bootstrap.php';

require __DIR__.'/meter.php';
echo "client capacity operation trials median_ms p95 p99 roundtrips request response peak delta\n";
foreach (['phpredis', 'predis'] as $driver) {
    foreach ([1000, 100000, 1000000] as $n) {
        $rows = [];
        for ($trial = 0; $trial < 5; $trial++) {
            $client = sample('connect', function () use ($driver) {
                if ($driver === 'predis') {
                    $c = new TimedPredis(redisClient()->getConnection());
                    $c->connect();
                } else {
                    $c = new TimedNative;
                    $c->connect('127.0.0.1', (int) getenv('BLOOM_REDIS_PORT'));
                    if ($pw = getenv('BLOOM_REDIS_TEST_PASSWORD')) {
                        $c->auth($pw);
                    }
                    $c->setOption(Redis::OPT_MAX_RETRIES, 0);
                }

                return $c;
            });
            $s = new RedisStore($client, new RedisStoreOptions(bin2hex(random_bytes(8))));
            $name = new FilterName('users');
            if ($n === 1000 && $trial === 0) {
                sample('firstScript', fn () => $s->names());
            }
            $f = sample('create', fn () => $s->create($name, new FilterOptions(['capacity' => $n])));
            sample('compatible', fn () => $s->getOrCreate($name, new FilterOptions(['capacity' => $n])));
            if (method_exists($s, 'verifyScope')) {
                sample('scope', fn () => $s->verifyScope());
            }
            sample('insert', fn () => $f->add(0));
            sample('duplicate', fn () => $f->add(0));
            for ($i = 0; $i < 20; $i++) {
                sample('open', fn () => $s->open($name));
                sample('cold', fn () => $s->open($name)->mightContain(0));
                sample('warm', fn () => $f->mightContain(0));
            }
            foreach ([10, 100, 1000] as $size) {
                $values = range($size, 2 * $size - 1);
                sample('add'.$size, fn () => $f->addMany($values));
                sample('check'.$size, fn () => ! in_array(false, $f->mightContainMany($values), true));
            }
            sample('stats', fn () => $f->statistics());
            sample('verify', fn () => $s->verify($name));
            if (! $trial) {
                echo "memory $driver $n ".redisClient()->executeRaw(['MEMORY', 'USAGE', $s->options->key()])."\n";
            }
            sample('rebuild', fn () => $s->rebuild($name, $values));
            sample('clear', fn () => $s->clear($name));
            sample('delete', fn () => $s->delete($name));
        }
        foreach ($rows as $op => $samples) {
            $count = count($samples);
            $fields = [];
            foreach (array_keys($samples[0]) as $col) {
                $a = array_column($samples, $col);
                sort($a);
                $fields[] = round(($a[intdiv($count - 1, 2)] + $a[intdiv($count, 2)]) / 2, 4);
                if (! $col) {
                    foreach ([.95, .99] as $p) {
                        $fields[] = $count >= 100 ? round($a[(int) ceil($count * $p) - 1], 4) : '-';
                    }
                }
            }
            echo "$driver $n $op $count ".implode(' ', $fields)."\n";
        }
    }
}
