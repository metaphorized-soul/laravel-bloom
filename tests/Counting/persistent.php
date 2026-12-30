<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Exceptions as E;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;
use SunnyNath\Bloom\Drivers\File\Disk;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
use SunnyNath\Bloom\Drivers\File\Manifest;
use SunnyNath\Bloom\Drivers\File\Pages;

require __DIR__.'/checks.php';
[, $driver,$scope,$root,$action,$width,$id] = $argv;
require __DIR__.'/../Scalable/hooks.php';
$stop = null;
$kill = false;
$groups = 0;
if ($driver === 'file') {
    $make = fn () => new FileStore(new FileStoreOptions($root, maxFilterBytes: 33554432));
} elseif (in_array($driver, ['predis', 'phpredis'], true)) {
    require __DIR__.'/../Redis/bootstrap.php';
    $make = fn () => redisStore($scope);
} else {
    $connect = static function () use ($root) {
        $db = new MultiPDO(getenv('BLOOM_TEST_DSN') ?: "sqlite:$root/test.sqlite", getenv('BLOOM_TEST_USER') ?: null, getenv('BLOOM_TEST_PASSWORD') ?: null);
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MultiStatement::class]);
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $db->exec('PRAGMA busy_timeout=3000');
        }

        return $db;
    };
    $o = new DatabaseStoreOptions('counting', $scope.'_', 33554432);
    if ($action === 'install') {
        DatabaseSchema::install($connect(), $o);
    }
    $make = fn () => new DatabaseStore($connect(), $o);
}
$s = $make();
$n = new FilterName('multi');
if ($action === 'install') {
    return;
}
if ($action === 'finish') {
    if (isset($connect)) {
        foreach (['pages', 'filters', 'guard'] as $t) {
            $connect()->exec("DROP TABLE {$scope}_$t");
        }
    }

    return;
}
$width = (int) $width;
$opt = new CountingFilterOptions(['capacity' => 10001, 'counter_bits' => $width]);
[$inputs,$start,$end] = json_decode(file_get_contents(__DIR__.'/../Fixtures/persistent-counting.json'), true, flags: JSON_THROW_ON_ERROR)[$width];
$values = array_map(fn ($v) => is_int($v) ? $v : hex2bin($v), $inputs);
function compareImage(array $expected): void
{
    global $s,$n;
    $s->verify($n);
    $stats = $s->open($n)->countingStatistics();
    $actual = [hash('sha256', substr(rawImage(), 8192)), $stats->sum, $stats->nonzero, $stats->maximumObserved];
    expectCount($expected === $actual && $stats->saturated === 0);
}
if ($action === 'bench') {
    require __DIR__.'/cost.php';

    return;
}
if (str_starts_with($action, 'X')) {
    require __DIR__.'/races.php';

    return;
}
if ($action === 'init') {
    $f = $s->createCounting($n, $opt);
    mt_srand(1401);
    $bag = [];
    for ($i = 0; $i < 60; $i++) {
        $v = mt_rand(1, 16);
        if ($bag && mt_rand(0, 2) === 0) {
            $index = array_rand($bag);
            $f->removeKnownPresent($bag[$index]);
            unset($bag[$index]);
        } else {
            $f->add($v);
            $bag[] = $v;
        }
        if ($i % 10 === 0) {
            $f = $make()->open($n);
            expectCount($f->countingStatistics()->occurrences === count($bag));
            foreach ($bag as $item) {
                expectCount($f->mightContain($item));
            }
        }
    }
    $s->verify($n);
    foreach ($bag as $item) {
        $f->removeKnownPresent($item);
    }
    expectCount($f->countingStatistics()->sum === 0);
    $s->clear($n);
    $f = $s->open($n);
    refused(E\IncompatibleConfiguration::class, fn () => $s->getOrCreate($n));
    refused(E\StaleFilterHandle::class, fn () => $make()->deleteIfCurrent($f));
    $op = $f->operationId(str_repeat('a', 32));
    $f->addOnce(1, $op);
    $make()->open($n)->addOnce(1, $op);
    refused(E\LifecycleConflict::class, fn () => $f->addOnce('1', $op));
    refused(E\LifecycleConflict::class, fn () => $f->removeKnownPresentOnce(1, $op));
    $del = $f->operationId();
    $f->removeKnownPresentOnce(1, $del);
    $make()->open($n)->removeKnownPresentOnce(1, $del);
    expectCount($f->countingStatistics()->sum === 0);
    $before = rawImage();
    refused(E\CounterUnderflow::class, fn () => $f->removeKnownPresent(1));
    expectCount($before === rawImage());
    if ($width === 4) {
        $f->addMany(array_fill(0, 15, 'heavy'));
        $before = rawImage();
        refused(E\CounterOverflow::class, fn () => $f->add('heavy'));
        expectCount($before === rawImage() && $f->mightContain('heavy'));
        refused(E\CounterOverflow::class, fn () => $s->rebuild($n, array_fill(0, 16, 'heavy')));
        expectCount($before === rawImage());
    }
    $s->clear($n);
    $f = $s->open($n);
    refused(E\StaleFilterHandle::class, fn () => $f->addOnce(1, $op));
    $expired = $f->operationId();
    $f->addOnce('expired', $expired);
    $f->addMany(range(1000, 1031));
    refused(E\IndeterminateMutation::class, fn () => $f->addOnce('expired', $expired));
    $s->rebuild($n, $values);
    refused(E\StaleFilterHandle::class, fn () => $f->add(1));
    compareImage($start);
    file_put_contents("$root/token", $s->open($n)->operationId());

    return;
}
$f = $s->open($n);
$token = file_get_contents("$root/token");
if ($action === 'race') {
    touch("$root/r$id");
    while (! file_exists("$root/go")) {
        usleep(1000);
    }
    if ($id === '6') {
        for ($i = 0; $i < 10; $i++) {
            expectCount($f->mightContain(1));
        }
    } else {
        $f->addOnce(777, $token);
        if ($id === '0' || $id === '1') {
            $f->add(1);
            $f->add(1);
            $f->add(1);
            $f->removeKnownPresent(1);
        } else {
            $f->add(200 + (int) $id);
        }
    }
} elseif ($action === 'verify') {
    compareImage($end);
    expectCount($f->persistence()['revision'] === 13);
    foreach ([...$values, 202, 203, 204, 205, 777] as $v) {
        expectCount($f->mightContain($v));
    }
    file_put_contents("$root/token", $f->operationId());
    echo "CBF $driver w$width multiset race/replay 13 commits PASS\n";
} elseif ($action === 'fault') {
    $writes = $calls = 0;
    $groups = 0;
    $stop = $id;
    if ($id === 'reply') {
        $between = static function ($call) {
            if ($call === 3) {
                point('reply');
            }
        };
    }
    $kill = str_starts_with($id, 'kill');
    if ($kill) {
        $stop = substr($id, 4);
    }
    refused(E\IndeterminateMutation::class, fn () => $f->addOnce('lost', $token));
    if ($id === 'commit') {
        refused(E\StorageFailure::class, fn () => $f->info());
    }
} elseif ($action === 'recover') {
    $old = $id === 'old';
    expectCount($f->persistence()['revision'] === ($old ? 13 : 14));
    if ($old) {
        compareImage($end);
    } else {
        $f->addOnce('lost', $token);
        expectCount($f->persistence()['revision'] === 14 && $f->mightContain('lost'));
    }
    $s->verify($n);
    echo "CBF $driver w$width recovery $id PASS\n";
} elseif ($action === 'drain') {
    $f->removeKnownPresent('lost');
    foreach ([...$values, 1, 1, 1, 1, 202, 203, 204, 205, 777] as $v) {
        $f->removeKnownPresent($v);
    }
    expectCount($f->countingStatistics()->sum === 0);
    $s->deleteIfCurrent($f);
    $f = $s->createCounting($n, new CountingFilterOptions(['capacity' => 1, 'error_rate' => .1, 'counter_bits' => $width]));
    $f->add(1);
    expectCount($f->mightContain(4));
    // Intentional misuse with a never-inserted false positive.
    $f->removeKnownPresent(4);
    expectCount(! $f->mightContain(1));
    $s->delete($n);
} elseif ($action === 'limited') {
    $f->add(88);
    expectCount($f->mightContain(88));
    $f->removeKnownPresent(88);
    echo "CBF limited $driver $width ".memory_get_peak_usage()."\n";
}
function rawImage(): string
{
    global $s,$n,$driver,$connect,$scope;
    if ($driver === 'file') {
        $disk = new Disk($s->options);

        return $disk->locked(false, static function () use ($disk, $n) {
            $m = Manifest::load($disk, $disk->folder($n));

            return Pages::run($disk, $m, false, static fn ($p) => implode('', $p->read(range(0, $m->count() - 1))));
        });
    }
    if (isset($connect)) {
        $q = $connect()->prepare("SELECT payload FROM {$scope}_pages WHERE filter_id=? ORDER BY page_no");
        $q->execute([$s->options->key($n->value)]);
        $image = '';
        while (($data = $q->fetchColumn()) !== false) {
            $image .= is_resource($data) ? stream_get_contents($data, 4097) : $data;
        }

        return $image;
    }
    $c = redisClient();
    $image = '';
    $count = $s->open($n)->persistence()['pages'];
    for ($i = 0; $i < $count; $i++) {
        $image .= substr($c->hget($s->options->key(), "p:multi:$i"), 40);
    }

    return $image;
}
