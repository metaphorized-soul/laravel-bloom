<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Algorithms\ScalableBloomFilter;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\ScalableReservation;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\File\Disk;
use SunnyNath\Bloom\Drivers\File\Manifest;
use SunnyNath\Bloom\Drivers\File\Pages;
use SunnyNath\Bloom\Drivers\File\Trace;

$n = new FilterName('multi');
$other = new FilterName('unrelated');
$opt = new ScalableFilterOptions(['capacity' => 2701, 'error_rate' => 0.000001, 'max_layers' => 3]);
$plan = ScalableReservation::plan($opt, 2097152);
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
    $count = (int) ceil($s->open($n)->scalableStatistics()->reservation->imageBytes / 4096);
    for ($i = 0; $i < $count; $i++) {
        $image .= substr($c->hget($s->options->key(), "p:multi:$i"), 40);
    }

    return $image;
}
function maskPages($plan, int $layer, mixed $v): array
{
    $pages = [];
    $offset = 4096;
    for ($i = 0; $i <= $layer; $i++) {
        $d = $plan->layers[$i];
        foreach (ScalableBloomFilter::positions((new TypedValueEncoder)->encode($v), $i, $d) as $bit) {
            $pages[$i][intdiv($offset + intdiv($bit, 8), 4096)] = true;
        }
        $offset += $d->byteCount;
    }

    return array_map('array_keys', $pages);
}
function sameImage($f, $ref): void
{
    global $s,$n;
    $s->verify($n);
    $stats = $f->scalableStatistics();
    compareScaled($stats, $ref->statistics());
    $image = rawImage();
    ensureScaled(strlen($image) === $stats->reservation->imageBytes && substr($image, 4096) === str_pad($ref->bitmapBytes(), $stats->reservation->bitmapBytes, "\0"));
}
function boundary(int $index): int
{
    return [2701, 8103][$index];
}
function ready(): void
{
    global $root,$id;
    touch("$root/mp$id");
    $until = time() + 90;
    while (! file_exists("$root/start")) {
        ensureScaled(time() < $until);
        usleep(1000);
    }
}
if ($driver === 'file' && in_array($action, ['mpInspect', 'mpVerify'], true)) {
    $disk = new Disk($s->options);
    ensureScaled(file_get_contents("$root/generation") === bin2hex(Manifest::load($disk, $disk->folder($n))->generation));
}
if ($action === 'mpInit') {
    $s->create($other)->add('anchor');
    $s->createScalable($n, $opt);
    $offset = 4096;
    foreach ($plan->layers as $i => $d) {
        $end = $offset + $d->byteCount;
        echo "MPplan,$driver,$i,{$d->options->capacity},{$d->options->errorRate},$d->bitCount,$d->hashCount,$offset,$end,".intdiv($offset, 4096).','.intdiv($end - 1, 4096).','.($end % 4096)."\n";
        $offset = $end;
    }
    foreach ([6213 => 12288, 8284 => 16383] as $cap => $expected) {
        $config = new ScalableFilterOptions(['capacity' => $cap, 'max_layers' => 2]);
        $b = new FilterName('boundary');
        $s->createScalable($b, $config);
        $s->rebuild($b, range(1, $cap + 20));
        $stats = $s->open($b)->scalableStatistics();
        ensureScaled($stats->layers[0]->dimensions->byteCount === $expected && $stats->activeLayer === 1);
        $s->verify($b);
        $s->delete($b);
        echo "MPboundary,$driver,$cap,$expected,".($expected % 4096)."\n";
    }
    $s->rebuild($n, range(1, 2701));
} elseif ($action === 'mpSequence' || $action === 'mpReopen') {
    $f = $s->open($n);
    $ref = ScalableBloomFilter::create($n, $opt);
    $ref->addMany(range(1, 2701));
    foreach ([0, 1] as $i) {
        $value = boundary($i) + 1;
        if ($i === 1) {
            $more = range(2703, 8103);
            $ref->addMany($more);
            if ($action === 'mpSequence') {
                $s->rebuild($n, range(1, 8103));
                $f = $s->open($n);
            }
        }
        if ($action === 'mpSequence') {
            sameImage($f, $ref);
            $old = rawImage();
            $before = $f->scalableStatistics();
            ensureScaled($before->rolloverRequired && $before->canExpand);
            ensureScaled($f->add($value) === $ref->add($value));
            sameImage($f, $ref);
            $after = $f->scalableStatistics();
            $masks = maskPages($plan, $i + 1, $value);
            $dirty = [];
            foreach (str_split(rawImage(), 4096) as $j => $page) {
                if (substr($old, $j * 4096, 4096) !== $page) {
                    $dirty[] = $j;
                }
            }
            $expected = [0, ...$masks[$i + 1]];
            sort($expected);
            ensureScaled($expected === $dirty && count($dirty) >= 4);
            echo 'MPdelta,'.json_encode(compact('driver', 'value', 'masks', 'dirty') + ['changes' => [$before->changes, $after->changes], 'occupied' => [$before->occupied, $after->occupied]])."\n";
            ensureScaled($f->mightContain(1) && $f->mightContain($value));
        } else {
            $ref->add($value);
        }
    }
    sameImage($f, $ref);
    ensureScaled(! $f->scalableStatistics()->canExpand);
    $checks = [1, 2, 2701, 2702, 8103, 8104, 'absent', "\0"];
    ensureScaled($f->checkMany($checks) === $ref->checkMany($checks));
    echo "MPcheck,$driver,$action,PASS\n";
} elseif ($action === 'mpPrepare') {
    $s->rebuild($n, range(1, boundary((int) $id)));
    ensureScaled($s->open($n)->scalableStatistics()->rolloverRequired);
    if ($driver === 'file') {
        $disk = new Disk($s->options);
        file_put_contents("$root/generation", bin2hex(Manifest::load($disk, $disk->folder($n))->generation));
    }
} elseif ($action === 'mpWrite' || $action === 'mpReader') {
    require __DIR__.'/trace.php';
    $operation = 'open';
    $f = $s->open($n);
    $operation = 'stats';
    $old = $f->scalableStatistics()->activeLayer;
    ready();
    if ($action === 'mpReader') {
        $until = time() + 60;
        do {
            $operation = 'reader';
            ensureScaled($f->mightContain(1) && time() < $until);
        } while ($f->scalableStatistics()->activeLayer === $old);
        ensureScaled($f->scalableStatistics()->activeLayer === $old + 1);

        return;
    }
    foreach (range(0, 3) as $j) {
        $v = "writer-$id-$j";
        $operation = 'duplicate';
        ensureScaled($f->add(1) === Insertion::Unchanged);
        $operation = $v;
        Trace::log(['begin' => $v, 'at' => hrtime(true)]);
        $result = $f->add($v);
        ensureScaled($result === Insertion::Changed);
        Trace::log(['ack' => $v, 'at' => hrtime(true)]);
        echo "$v\n";
    }
} elseif ($action === 'mpInspect') {
    $s->verify($n);
    $f = $s->open($n);
    $acks = file("$root/ackMP", FILE_IGNORE_NEW_LINES);
    ensureScaled(! in_array(false, $f->mightContainMany([1, 2701, boundary((int) $id), ...$acks]), true));
    ensureScaled($s->open($other)->mightContain('anchor'));
    echo 'MPinspection retained='.count($acks)." PASS\n";
} elseif ($action === 'mpVerify') {
    $s->verify($n);
    $f = $s->open($n);
    $acks = file("$root/ackMP", FILE_IGNORE_NEW_LINES);
    $stats = $f->scalableStatistics();
    ensureScaled($stats->activeLayer === (int) $id + 1 && $stats->changes[$stats->activeLayer] === count($acks));
    ensureScaled(! in_array(false, $f->mightContainMany([1, 2701, boundary((int) $id), ...$acks]), true));
    ensureScaled($s->open($other)->mightContain('anchor'));
    $ref = ScalableBloomFilter::create($n, $opt);
    $ref->addMany(range(1, boundary((int) $id)));
    $ref->addMany($acks);
    sameImage($f, $ref);
    echo "MPrace,$driver,$id,".count($acks).",$stats->activeLayer,$stats->occupied,PASS\n";
} elseif ($action === 'mpCost') {
    $times = [];
    $time = static function ($key, $fn) use (&$times) {
        $start = hrtime(true);
        $ans = $fn();
        $times[$key][] = (hrtime(true) - $start) / 1000;

        return $ans;
    };
    $f = $s->open($n);
    $stats = $f->scalableStatistics();
    for ($j = 0; $j < 30; $j++) {
        $time('cold', fn () => $make()->open($n));
        $time('warm', fn () => $s->open($n));
        $time('positive', fn () => $f->check(2701));
        $time('negative', fn () => $f->check(-100 - $j));
        $time('add', fn () => $f->add(-100 - $j));
        $time('addBatch', fn () => $f->addMany(["a$j", "b$j", "c$j"]));
        $time('checkBatch', fn () => $f->checkMany([1, 2, 3]));
        $time('verify', fn () => $s->verify($n));
    }
    foreach ([0, 1] as $layer) {
        $count = boundary($layer);
        for ($j = 0; $j < 3; $j++) {
            $time('clear', fn () => $s->clear($n));
            $time('rebuild'.$layer, fn () => $s->rebuild($n, range(1, $count)));
            $f = $s->open($n);
            $time('roll'.$layer, fn () => $f->add($count + 1));
            ensureScaled($f->scalableStatistics()->activeLayer === $layer + 1);
        }
    }
    foreach ($times as $key => $samples) {
        sort($samples);
        $size = count($samples);
        echo implode(',', ['MPcost', $driver, $key, $size, $samples[(int) ceil(.5 * $size) - 1], $samples[(int) ceil(.95 * $size) - 1], max($samples), memory_get_peak_usage(), $stats->bytes, $plan->imageBytes])."\n";
    }
    $s->delete($n);
    $s->delete($other);
} elseif ($action === 'mpFault') {
    if ($driver === 'file') {
        [$mode,$step] = explode('-', $id);
        $kill = $mode === 'kill';
        $f = $s->open($n);
        if ($mode === 'inspect') {
            $ref = ScalableBloomFilter::create($n, $opt);
            $ref->addMany(range(1, in_array($step, ['published', 'retired'], true) ? 2702 : 2701));
            sameImage($f, $ref);
            echo "MPfault,file,$step,complete\n";
        } elseif ($mode === 'resume') {
            $f->add(2702);
            $f->add(2703);
            ensureScaled($f->mightContain(1) && $f->mightContain(2703));
            $s->verify($n);
        } else {
            $stop = $step;
            $writes = 0;
            refusal(StorageFailure::class, fn () => $step === 'retired' ? $s->rebuild($n, range(1, 2702)) : $f->add(2702));
            ensureScaled($stop === null);
        }
    } elseif (isset($connect)) {
        $s->delete($n);
        $config = new ScalableFilterOptions(['capacity' => 2701, 'error_rate' => 0.000001, 'growth_factor' => 7, 'max_layers' => 2]);
        $wide = ScalableReservation::plan($config, 2097152);
        $value = 2702;
        while (count(maskPages($wide, 1, $value)[1]) < 12) {
            $value++;
            ensureScaled($value < 3000);
        }
        $s->createScalable($n, $config);
        $s->rebuild($n, range(1, 2701));
        $old = rawImage();
        foreach (['group1', 'group2', 'descriptor', 'updated', 'rollback', 'retry', 'commit'] as $step) {
            $db = $connect();
            $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MultiStatement::class]);
            $store = new DatabaseStore($db, $o);
            $f = $store->open($n);
            $groups = 0;
            $stop = $step;
            if ($step === 'retry') {
                ensureScaled($f->add($value) === Insertion::Changed && $groups === 3);
            } else {
                refusal(StorageFailure::class, fn () => $f->add($value));
            }
            ensureScaled($stop === null);
            $s->verify($n);
            if (in_array($step, ['retry', 'commit'], true)) {
                $ref = ScalableBloomFilter::create($n, $config);
                $ref->addMany(range(1, 2701));
                $ref->add($value);
                sameImage($s->open($n), $ref);
                $s->rebuild($n, range(1, 2701));
            } else {
                ensureScaled(rawImage() === $old);
                if ($step !== 'rollback') {
                    ensureScaled($f->mightContain(1));
                }
            }
            echo "MPfault,$driver,$step,$groups,PASS\n";
        }
        $s->delete($n);
        $s->createScalable($n, $opt);
    } else {
        $alt = $make();
        foreach ([1, 2] as $phase) {
            foreach (['race', 'clear', 'delete', 'rebuild'] as $event) {
                $s->rebuild($n, range(1, 2701));
                $f = $s->open($n);
                $calls = 0;
                $between = static function ($call) use ($phase, $event, $alt, $n) {
                    if ($phase !== $call) {
                        return;
                    }
                    match ($event) {
                        'race' => $alt->open($n)->add(2703),
                        'clear' => $alt->clear($n),
                        'delete' => $alt->delete($n),
                        'rebuild' => $alt->rebuild($n, [55])
                    };
                };
                try {
                    if ($event === 'race') {
                        ensureScaled($f->add(2702) === Insertion::Changed);
                    } else {
                        refusal(StaleFilterHandle::class, fn () => $f->add(2702));
                    }
                } finally {
                    $between = null;
                }
                if ($event === 'race') {
                    ensureScaled($calls === $phase + 4 && $f->mightContain(2703) && $f->mightContain(2702));
                }
                if ($event === 'delete') {
                    $s->createScalable($n, $opt);
                }
                $s->verify($n);
                echo "MPfault,$driver,phase$phase-$event,$calls,PASS\n";
            }
        }
        $s->rebuild($n, range(1, 8104));
        $f = $s->open($n);
        $c = redisClient('predis');
        $key = $s->options->key();
        $all = $c->hgetall($key);
        $slot = array_search('multi', array_map(static fn ($v) => substr($v, 40), $all), true);
        ensureScaled(is_string($slot));
        foreach (['p:multi:0', 'p:multi:1', 'p:multi:3', 'p:multi:8', 'p:multi:11', 'p:multi:19', $slot, 'm:multi'] as $field) {
            $data = $all[$field];
            $c->hdel($key, $field);
            refusal(CorruptFilter::class, fn () => $f->check(8104));
            $c->hset($key, $field, ~$data);
            refusal(CorruptFilter::class, fn () => $s->verify($n));
            $c->hset($key, $field, $data);
            if (version_compare($c->info('server')['Server']['redis_version'], '7.4', '>=')) {
                ensureScaled($c->executeRaw(['HPEXPIRE', $key, 60000, 'FIELDS', 1, $field]) === [1]);
                refusal(CorruptFilter::class, fn () => $f->check(8104));
                $c->hset($key, $field, $data);
            }
            $s->verify($n);
            echo "MPfault,$driver,$field,restored,PASS\n";
        }
    }
}
