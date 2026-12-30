<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;
use SunnyNath\Bloom\Drivers\Redis\RedisStore;
use SunnyNath\Bloom\Drivers\Redis\RedisStoreOptions;
use SunnyNath\Bloom\Drivers\RedisBloom\NativeCapacityExceeded;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;

require __DIR__.'/../Redis/bootstrap.php';
require __DIR__.'/../Redis/meter.php';

function connectMeter(string $driver): object
{
    if (str_ends_with($driver, 'predis')) {
        $c = new TimedPredis(redisClient('predis')->getConnection());
        $c->connect();

        return $c;
    }
    $c = new TimedNative;
    $c->connect('127.0.0.1', (int) getenv('BLOOM_REDIS_PORT'));
    if ($pw = getenv('BLOOM_REDIS_TEST_PASSWORD')) {
        $c->auth($pw);
    }
    $c->setOption(Redis::OPT_MAX_RETRIES, 0);

    return $c;
}
function commandCount(object $monitor): array
{
    $text = $monitor->executeRaw(['INFO', 'stats', 'commandstats']);
    ensure(preg_match('/total_commands_processed:(\d+)/', $text, $total) === 1);
    preg_match_all('/cmdstat_bf\.[^:]+:calls=(\d+)/i', $text, $bf);

    return [(int) $total[1], array_sum($bf[1])];
}
function measure(string $op, callable $fn): mixed
{
    global $monitor,$rows,$network;
    [$before,$bf] = $network ? commandCount($monitor) : [0, 0];
    $result = sample($op, $fn);
    [$after,$native] = $network ? commandCount($monitor) : [0, 0];
    $rows[$op][count($rows[$op]) - 1][] = $network ? $after - $before - 1 : 0;
    $rows[$op][count($rows[$op]) - 1][] = $native - $bf;

    return $result;
}

$monitor = redisClient();
$n = new FilterName('measure');
$drivers = ['memory', 'file', 'sqlite', 'redis-phpredis', 'redis-predis'];
if (! in_array('--portable', $argv, true)) {
    array_push($drivers, 'native-phpredis', 'native-predis');
}
if (in_array('--native', $argv, true)) {
    $drivers = ['native-phpredis', 'native-predis'];
}
if (in_array('--servers', $argv, true)) {
    array_push($drivers, 'postgres', 'mysql', 'mariadb');
}
echo "driver capacity op trials median_ms p95 p99 scripts logical_request logical_reply peak delta server_commands bf_commands\n";
foreach ($drivers as $driver) {
    $network = str_contains($driver, '-');
    foreach ([1000, 100000, 1000000] as $capacity) {
        $rows = [];
        $cfg = new FilterOptions(['capacity' => $capacity]);
        for ($trial = 0; $trial < 3; $trial++) {
            $scope = bin2hex(random_bytes(8));
            if ($network) {
                $client = measure('connect', fn () => connectMeter($driver));
                $s = str_starts_with($driver, 'native') ? measure('probe', fn () => new RedisBloomStore($client, new RedisBloomStoreOptions($scope))) : new RedisStore($client, new RedisStoreOptions($scope));
            } elseif (in_array($driver, ['postgres', 'mysql', 'mariadb'], true)) {
                $user = getenv('BLOOM_TEST_USER');
                $type = $driver === 'postgres' ? 'pgsql' : 'mysql';
                $db = new PDO("$type:host=$driver;dbname=$user", $user, getenv('BLOOM_TEST_PASSWORD'));
                $options = new DatabaseStoreOptions('performance', 'perf'.$scope.'_');
                DatabaseSchema::install($db, $options);
                $s = new DatabaseStore($db, $options);
            } elseif ($driver === 'sqlite') {
                $db = new PDO('sqlite::memory:');
                DatabaseSchema::install($db);
                $s = new DatabaseStore($db);
            } else {
                $s = $driver === 'memory' ? new MemoryStore : new FileStore(new FileStoreOptions(dirname(__DIR__, 2).'/.build', $scope));
            }
            $f = measure('reserve', fn () => $s->create($n, $cfg));
            measure('insert', fn () => $f->add(1));
            measure('duplicate', fn () => $f->add(1));
            for ($i = 0; $i < 34; $i++) {
                measure('open', fn () => $s->open($n));
                measure('cold', fn () => $s->open($n)->mightContain(1));
                measure('warm', fn () => $f->mightContain(1));
            }
            foreach ([1, 10, 100, 1000] as $size) {
                $values = range($size + 1, 2 * $size);
                measure("add$size", fn () => $f->addMany($values));
                measure("check$size", fn () => ! in_array(false, $f->mightContainMany($values), true));
            }
            if ($s instanceof RedisBloomStore) {
                $info = measure('info', fn () => $f->nativeInfo());
                echo "# $driver $capacity bytes $info->bytes subfilters $info->subfilters\n";
            }
            if (! $s instanceof RedisBloomStore) {
                measure('statistics', fn () => $f->statistics());
            }
            measure('rebuild', fn () => $s->rebuild($n, $values));
            if ($s instanceof RedisBloomStore) {
                $stage = $s->options->root.':measure:stage';
                $active = $s->options->root.':measure:data:'.$s->verify($n)->generation;
                $s->rebuild($n, (function () use ($values, $monitor, $stage, $active) {
                    yield from $values;
                    $pair = $monitor->executeRaw(['MEMORY', 'USAGE', $stage]) + $monitor->executeRaw(['MEMORY', 'USAGE', $active]);
                    echo "# overlapping payload bytes $pair\n";
                })());
                ensure(! $monitor->exists($stage, $s->options->root.':measure:lease', $active));
                echo '# server high water '.$monitor->info('memory')['Memory']['used_memory_peak']."\n";
            }
            measure('clear', fn () => $s->clear($n));
            measure('delete', fn () => $s->delete($n));
            if ($s instanceof RedisBloomStore) {
                foreach ([true, false] as $growth) {
                    $small = new RedisBloomStore($client, new RedisBloomStoreOptions($scope, scaling: $growth));
                    $g = $small->create($n, new FilterOptions(['capacity' => 10, 'error_rate' => 1e-6]));
                    $g->addMany(range(1, 10));
                    ensure($g->nativeInfo()->items === 10);
                    measure($growth ? 'expand' : 'full', function () use ($growth, $g) {
                        try {
                            $g->addMany(range(11, 20));
                            ensure($growth);
                        } catch (NativeCapacityExceeded) {
                            ensure(! $growth);
                        }
                    });
                    $small->delete($n);
                }
            }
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
            echo "$driver $capacity $op $count ".implode(' ', $fields)."\n";
        }
    }
}
