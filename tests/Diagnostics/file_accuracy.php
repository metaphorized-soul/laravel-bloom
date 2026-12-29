<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$name = new FilterName('diagnostic');
foreach ([[1, 13, 6, 6, 113], [10, 149, 9, 74, 232], [100, 1443, 10, 715, 195], [100000, 1437769, 10, 720425, 202]] as [$n,$m,$k,$occupied,$expected]) {
    $phase = $argv[1] ?? '';
    $store = new FileStore(new FileStoreOptions(dirname(__DIR__, 2).'/.build/accuracy', ($argv[2] ?? 'trial').$n));
    if ($phase === 'creator') {
        $f = $store->create($name, new FilterOptions(['capacity' => $n]));
        $f->addMany(range(0, $n - 1));
    } else {
        if ($phase === 'rebuilt') {
            $store->rebuild($name, range(0, $n - 1));
        }
        $f = $store->open($name);
    }
    echo $phase.' ';
    $fn = $fp = 0;
    for ($i = 0; $i < $n; $i += 4096) {
        $fn += count(array_filter($f->mightContainMany(range($i, min($i + 4095, $n - 1))), static fn (bool $v) => ! $v));
    }
    for ($i = $n; $i < $n + 200000; $i += 4096) {
        $fp += count(array_filter($f->mightContainMany(range($i, min($i + 4095, $n + 199999)))));
    }
    $store->verify($name);
    $s = $f->statistics();
    $actual = [$s->dimensions->bitCount, $s->dimensions->hashCount, $s->occupiedBitCount, $fp, $fn];
    echo implode(' ', [$n, ...$actual, $fp / 200000, $s->conditionalErrorRate, $s->dimensions->estimatedErrorRate]).PHP_EOL;
    if ($actual !== [$m, $k, $occupied, $expected, 0]) {
        throw new RuntimeException('Production compatibility regression');
    }
}
