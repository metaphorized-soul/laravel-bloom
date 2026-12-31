<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions as E;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;

require __DIR__.'/../Counting/checks.php';
[, $root, $driver, $phase] = $argv;
if ($driver === 'file') {
    $make = fn () => new FileStore(new FileStoreOptions($root));
} else {
    $connect = fn () => new PDO("sqlite:$root/data");
    if ($phase !== 'open') {
        DatabaseSchema::install($connect());
    }
    $make = fn () => new DatabaseStore($connect());
}
$s = $make();
$n = new FilterName('history');
if ($phase === 'issue') {
    $f = $s->createCounting($n, new CountingFilterOptions(['capacity' => 1000]));
    foreach ([false, true] as $remove) {
        foreach ([31, 32, 33] as $gap) {
            $s->clear($n);
            $f = $s->open($n);
            if ($remove) {
                $f->add(1);
            }
            $begin = hrtime(true);
            $token = $f->operationId();
            $delayed = $f->operationId();
            $dispatch = hrtime(true);
            $apply = fn () => $remove ? $f->removeKnownPresentOnce(1, $token) : $f->addOnce(1, $token);
            $apply();
            refused(E\LifecycleConflict::class, fn () => $f->addOnce('1', $token));
            refused(E\LifecycleConflict::class, fn () => $remove ? $f->addOnce(1, $token) : $f->removeKnownPresentOnce(1, $token));
            $f->addMany(range(10, 9 + $gap));
            $elapsed = hrtime(true) - $dispatch;
            $f = $make()->open($n);
            $revision = $f->persistence()['revision'];
            $apply = fn () => $remove ? $f->removeKnownPresentOnce(1, $token) : $f->addOnce(1, $token);
            if ($gap === 31) {
                $apply();
            } else {
                refused(E\IndeterminateMutation::class, $apply);
            }
            refused(E\IndeterminateMutation::class, fn () => $f->addOnce(3, $delayed));
            expectCount($revision === $f->persistence()['revision'] && $f->countingStatistics()->occurrences === $gap + (int) ! $remove);
            echo implode(',', ['window', $driver, (int) $remove, $gap, $dispatch - $begin, $elapsed, $revision])."\n";
        }
    }
    $s->delete($n);

    return;
}
foreach (['standard', 'scalable', 'counting'] as $type) {
    $n = new FilterName($type);
    if ($phase !== 'open') {
        $f = match ($type) {
            'standard' => $s->create($n, new FilterOptions(['capacity' => 1000])),
            'scalable' => $s->createScalable($n, new ScalableFilterOptions(['capacity' => 1000, 'max_layers' => 3])),
            'counting' => $s->createCounting($n, new CountingFilterOptions(['capacity' => 1000])),
        };
        $f->addMany(["a\0b", 1, 1]);
        if ($phase === 'save') {
            continue;
        }
    }
    $f = $make()->open($n);
    expectCount($f->mightContain("a\0b") && $f->mightContain(1));
    $f->add(-1);
    if ($type === 'counting') {
        $f->removeKnownPresent(1);
        expectCount($f->countingStatistics()->occurrences === 3);
    }
    $s->verify($n);
    expectCount($s->open($n)->mightContain(-1) && $s->open($n)->mightContain(1));
    $s->clear($n);
    refused(E\StaleFilterHandle::class, fn () => $f->add(1));
    $s->rebuild($n, [1, 1]);
    expectCount($s->open($n)->mightContain(1));
    $s->delete($n);
    echo implode(',', ['lifecycle', $type, $driver, ini_get('memory_limit'), memory_get_usage(), memory_get_peak_usage()])."\n";
}
