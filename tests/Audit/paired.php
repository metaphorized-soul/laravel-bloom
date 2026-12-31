<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\IndeterminateMutation;
use SunnyNath\Bloom\Core\Exceptions\LockTimeout;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
use SunnyNath\Bloom\Drivers\File\Trace;

[, $src, $root, $round, $version] = $argv;
spl_autoload_register(static function ($class) use ($src) {
    require $src.'/'.str_replace('\\', '/', substr($class, 16)).'.php';
});
$make = fn () => new FileStore(new FileStoreOptions($root));
$s = $make();
$n = new FilterName('paired');
if (isset($argv[5])) {
    $role = $argv[5];
    if ($role === 'setup') {
        $s->createCounting($n, new CountingFilterOptions(['capacity' => 10000, 'counter_bits' => (int) $round]))->add(1);
    } elseif ($role === 'verify') {
        $s->verify($n);
        if ($s->open($n)->countingStatistics()->occurrences !== 1 + (int) $argv[6]) {
            throw new RuntimeException;
        }
    } else {
        $f = $s->open($n);
        echo "ready\n";
        flush();
        if (trim(fgets(STDIN)) !== 'go') {
            throw new RuntimeException;
        }
        for ($j = 0; $j < 16; $j++) {
            try {
                $f->add("$role-$j");
                echo 'a';
            } catch (IndeterminateMutation) {
                echo 'i';
            } catch (LockTimeout) {
                echo 't';
            }
        }
    }

    return;
}
$action = 'profile';
require __DIR__.'/../Scalable/trace.php';
foreach (['standard', 'scalable', 4, 8, 16] as $type) {
    $opts = ['capacity' => 10000];
    $f = match ($type) {
        'standard' => $s->create($n, new FilterOptions($opts)),
        'scalable' => $s->createScalable($n, new ScalableFilterOptions($opts + ['max_layers' => 2])),
        default => $s->createCounting($n, new CountingFilterOptions($opts + ['counter_bits' => $type])),
    };
    $measure = function ($op, $call) use (&$i, $round, $version, $type) {
        Trace::$samples = [];
        memory_reset_peak_usage();
        $timeout = 0;
        $start = hrtime(true);
        try {
            $result = $call();
        } catch (LockTimeout $e) {
            $timeout = 1;
            throw $e;
        } finally {
            $elapsed = hrtime(true) - $start;
            if ($i >= 0) {
                echo implode(',', [$round, $version, $type, $op, $i, $elapsed, memory_get_peak_usage(), $timeout, ...array_map(fn ($key) => array_sum(array_column(Trace::$samples, $key)), ['wait', 'hold', 'flush', 'publish', 'read', 'write'])])."\n";
            }
        }

        return $result;
    };
    $values = range(0, 199);
    for ($i = -1; $i < 3; $i++) {
        $measure('rebuild', fn () => $s->rebuild($n, $values));
    }
    $f = $s->open($n);
    for ($i = -5; $i < 167; $i++) {
        $v = is_int($type) ? $i + 5 : $i + 1000;
        if (is_int($type)) {
            $measure('convenience', fn () => $f->add($v));
            $measure('refresh', fn () => $f->removeKnownPresent($v));
            $id = $measure('token', fn () => $f->operationId());
            $measure('insert', fn () => $f->addOnce($v, $id));
            $measure('replay', fn () => $f->addOnce($v, $id));
            $measure('remove', fn () => $f->removeKnownPresent($v));
        } else {
            $measure('insert', fn () => $f->add($v));
        }
        if (! $measure('hit', fn () => $f->mightContain($v))) {
            throw new RuntimeException;
        }
        $measure('negative-query', fn () => $f->mightContain(-1000 - $i));
        $measure('cold', fn () => $make()->open($n));
        $measure('warm', fn () => $s->open($n));
    }
    $s->verify($n);
    if (is_int($type) && $f->countingStatistics()->occurrences !== 200) {
        throw new RuntimeException;
    }
    $s->delete($n);
}
