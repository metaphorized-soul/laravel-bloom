<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Algorithms\ScalableBloomFilter;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\MemoryLimitExceeded;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;
use SunnyNath\Bloom\Drivers\File\Disk;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
use SunnyNath\Bloom\Drivers\File\Manifest;
use SunnyNath\Bloom\Drivers\File\Pages;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/conformance.php';
[, $driver,$scope,$root,$action,$id] = $argv;
if ($action === 'mpFault') {
    require __DIR__.'/hooks.php';
}
if ($driver === 'file') {
    $make = fn () => new FileStore(new FileStoreOptions($root));
} elseif (in_array($driver, ['predis', 'phpredis'], true)) {
    require __DIR__.'/../Redis/bootstrap.php';
    $make = fn () => redisStore($scope);
} else {
    $connect = static function () use ($root) {
        global $action;
        $class = $action === 'mpFault' ? MultiPDO::class : PDO::class;
        $db = new $class(getenv('BLOOM_TEST_DSN') ?: "sqlite:$root/test.sqlite", getenv('BLOOM_TEST_USER') ?: null, getenv('BLOOM_TEST_PASSWORD') ?: null);
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $db->exec('PRAGMA busy_timeout=3000');
        }

        return $db;
    };
    $o = new DatabaseStoreOptions('scaled', $scope.'_');
    if ($action === 'init') {
        DatabaseSchema::install($connect(), $o);
    }
    $make = fn () => new DatabaseStore($connect(), $o);
}
$s = $make();
if (str_starts_with($action, 'mp')) {
    require __DIR__.'/multi.php';

    return;
}
$n = new FilterName('race');
$opt = new ScalableFilterOptions(['capacity' => 1, 'max_layers' => 10, 'error_rate' => 0.0001]);
if ($action === 'init') {
    conformance($s, $make());
    $f = $s->createScalable($n, $opt);
    $f->add('base');
} elseif ($action === 'write' || $action === 'stage') {
    $f = $s->open($n);
    $gate = static function () use ($root, $id) {
        touch("$root/ready$id");
        $limit = time() + 60;
        while (! file_exists("$root/go")) {
            if (time() > $limit) {
                throw new RuntimeException('Barrier expired');
            }
            usleep(1000);
        }
    };
    if ($action === 'stage') {
        $s->rebuild($n, (static function () use ($gate) {
            yield 0;
            yield 1;
            $gate();
            yield 2;
        })());
        throw new RuntimeException('Expected termination');
    }
    $gate();
    for ($i = 0; $i < 10; $i++) {
        ensureScaled($f->mightContain('base'));
        $f->add("$id-$i");
        $f->add('base');
        echo "$id-$i\n";
    }
} elseif ($action === 'verify') {
    $s->verify($n);
    $f = $s->open($n);
    ensureScaled($f->mightContain('base'));
    foreach (file("$root/acks", FILE_IGNORE_NEW_LINES) as $value) {
        ensureScaled($f->mightContain($value));
    }
    echo 'retained layers '.count($f->scalableStatistics()->layers)."\n";
} elseif ($action === 'limited') {
    ensureScaled($s->open($n)->mightContain('base'));
    echo "SBFfault,$driver,limited_lookup,PASS\n";
} elseif ($action === 'damage') {
    $f = $s->open($n);
    if ($driver === 'file') {
        $disk = new Disk($s->options);
        $folder = $disk->folder($n);
        $m = Manifest::load($disk, $folder);
        $path = $folder.'/'.$m->bank;
        $original = file_get_contents($path);
        file_put_contents($path, substr($original, 0, -1));
        $restore = fn () => file_put_contents($path, $original);
    } elseif (isset($connect)) {
        $db = $connect();
        $db->exec("UPDATE {$scope}_pages SET page_no=9000 WHERE page_no=1");
        $restore = fn () => $db->exec("UPDATE {$scope}_pages SET page_no=1 WHERE page_no=9000");
    } else {
        $client = redisClient();
        $key = $s->options->key();
        $field = 'p:race:1';
        $raw = $client->hget($key, $field);
        $client->hdel($key, $field);
        $restore = fn () => $client->hset($key, $field, $raw);
    }
    try {
        refusal(CorruptFilter::class, fn () => $f->check('base'));
    } finally {
        $restore();
    }
    ensureScaled($f->mightContain('base'));
    echo "SBFfault,$driver,missing_page,PASS\n";
} elseif ($action === 'finish') {
    foreach ([1 => 0.01, 7 => 0.001, 23 => 0.0001, 31 => 0.000001] as $seed => $rate) {
        $o2 = new ScalableFilterOptions(['capacity' => 2, 'max_layers' => 4, 'error_rate' => $rate]);
        $ref = ScalableBloomFilter::create($n, $o2);
        $f = $s->createScalable($n, $o2);
        $kept = [];
        for ($i = 0; $i < 100; $i++) {
            $v = "input:$seed:$i";
            try {
                $result = $ref->add($v);
            } catch (MemoryLimitExceeded) {
                refusal(MemoryLimitExceeded::class, fn () => $f->add($v));
                ensureScaled(! in_array(false, $f->mightContainMany($kept), true));
                break;
            }
            ensureScaled($result === $f->add($v));
            $kept[] = $v;
            if (! in_array($i, [1, 2, 6, 14, 29], true)) {
                continue;
            }
            $f = $make()->open($n);
            compareScaled($f->scalableStatistics(), $ref->statistics());
            ensureScaled(! in_array(false, $f->mightContainMany($kept), true));
            // These small fixtures fit in one data page. Compare the stored bytes before probing.
            if ($driver === 'file') {
                $disk = new Disk($s->options);
                $folder = $disk->folder($n);
                $manifest = Manifest::load($disk, $folder);
                $image = Pages::run($disk, $manifest, false, static fn ($p) => $p->read([1])[1]);
            } elseif (isset($connect)) {
                $image = $connect()->query("SELECT payload FROM {$scope}_pages WHERE page_no=1")->fetchColumn();
                if (is_resource($image)) {
                    $image = stream_get_contents($image, 4097);
                }
            } else {
                $image = substr(redisClient()->hget($s->options->key(), 'p:race:1'), 40);
            }
            ensureScaled($image === str_pad($ref->bitmapBytes(), strlen($image), "\0"));
            $hits = 0;
            for ($j = 0; $j < 64; $j++) {
                $q = "negative:$seed:$j";
                $yes = $f->mightContain($q);
                ensureScaled($yes === $ref->mightContain($q));
                $hits += (int) $yes;
            }
            echo "SBFstudy,$driver,$seed,$rate,$i,".count($ref->statistics()->layers).",64,$hits,0,low\n";
        }
        $s->delete($n);
    }
    if (isset($connect)) {
        $db = $connect();
        foreach (['pages', 'filters', 'guard'] as $table) {
            $db->exec('DROP TABLE '.$scope.'_'.$table);
        }
    }
} elseif ($action === 'bench') {
    $s->delete($n);
    $n = new FilterName('bench');
    foreach ([10000, 100000, 1000000] as $capacity) {
        foreach (['standard', 'scalable'] as $type) {
            $times = [];
            $measure = static function ($op, $fn) use (&$times) {
                $start = hrtime(true);
                $result = $fn();
                $times[$op][] = (hrtime(true) - $start) / 1000;

                return $result;
            };
            for ($trial = 0; $trial < 3; $trial++) {
                $opts = ['capacity' => $capacity, 'error_rate' => 0.001];
                $type === 'standard' ? $s->create($n, new FilterOptions($opts)) : $s->createScalable($n, new ScalableFilterOptions($opts + ['max_layers' => 2]));
                $f = $measure('cold', fn () => $make()->open($n));
                $measure('warm', fn () => $s->open($n));
                $measure('insert', fn () => $f->add(1));
                $measure('positive', fn () => $f->mightContain(1));
                $measure('negative', fn () => $f->mightContain(0));
                if ($trial === 0 && in_array($driver, ['phpredis', 'predis'], true)) {
                    $monitor = redisClient('predis');
                    $counter = static function () use ($monitor) {
                        for ($attempt = 0; $attempt < 3; $attempt++) {
                            $stats = $monitor->executeRaw(['INFO', 'commandstats']);
                            if (preg_match('/^cmdstat_evalsha:(.*)$/mi', $stats, $line)
                                && preg_match('/\bcalls=(\d+)/', $line[1], $calls)
                                && preg_match('/\busec=(-?\d+)/', $line[1], $time)) {
                                if ((int) $time[1] < 0) {
                                    echo "Negative Redis cumulative timing $line[0]\n";
                                }

                                return [(int) $calls[1], (int) $time[1]];
                            }
                            echo 'Unexpected command statistics '.json_encode($stats)."\n";
                        }
                        throw new RuntimeException('Missing Redis EVALSHA command counters');
                    };
                    [$calls,$us] = $counter();
                    for ($probe = 0; $probe < 20; $probe++) {
                        $f->check(-$probe);
                    }
                    [$after,$end] = $counter();
                    ensureScaled($after - $calls === ($type === 'standard' ? 20 : 40) && $end >= $us);
                    $memory = $monitor->executeRaw(['MEMORY', 'USAGE', $s->options->key(), 'SAMPLES', '0']);
                    echo "SBFredis,$driver,$capacity,$type,20,".($after - $calls).','.($end - $us).",$memory\n";
                }
                $measure('batch10', fn () => $f->addMany(range(2, 11)));
                $measure('lookup10', fn () => $f->checkMany(range(2, 11)));
                $measure('clear', fn () => $s->clear($n));
                $measure('rebuild', fn () => $s->rebuild($n, range(1, 10)));
                $s->delete($n);
            }
            if ($type === 'scalable' && $capacity === 10000) {
                $s->createScalable($n, new ScalableFilterOptions(['capacity' => 1, 'max_layers' => 5]));
                for ($j = 0; $j < 10; $j++) {
                    $s->rebuild($n, ['base']);
                    $f = $s->open($n);
                    $measure('rollover1', fn () => $f->add('new'));
                    ensureScaled(count($f->scalableStatistics()->layers) === 2);
                }
                $s->delete($n);
            }
            foreach ($times as $op => $samples) {
                sort($samples);
                $count = count($samples);
                echo implode(',', ['SBFbench', $driver, $op === 'rollover1' ? 1 : $capacity, $type, $op, $count, $samples[intdiv($count, 2)], $samples[(int) ceil(.95 * $count) - 1], max($samples), memory_get_peak_usage()])."\n";
            }
        }
    }
}
