<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$name = new FilterName('diagnostic');
foreach ([[1, 13, 6, 6, 113], [10, 149, 9, 74, 232], [100, 1443, 10, 715, 195], [100000, 1437769, 10, 720425, 202]] as [$n,$m,$k,$occupied,$expected]) {
    $store = new MemoryStore;
    $f = $store->create($name, new FilterOptions(['capacity' => $n]));
    for ($i = 0; $i < $n; $i++) {
        $f->add($i);
    }
    foreach (['creator', 'opened', 'rebuilt'] as $phase) {
        if ($phase === 'rebuilt') {
            $store->rebuild($name, (static function () use ($n): Generator {
                for ($i = 0; $i < $n; $i++) {
                    yield $i;
                }
            })());
        }
        if ($phase !== 'creator') {
            $f = $store->open($name);
        }
        echo $phase.' ';
        $fn = 0;
        for ($i = 0; $i < $n; $i++) {
            if (! $f->mightContain($i)) {
                $fn++;
            }
        }
        $fp = 0;
        for ($i = $n; $i < $n + 200000; $i++) {
            if ($f->mightContain($i)) {
                $fp++;
            }
        }
        $s = $f->statistics();
        $actual = [$s->dimensions->bitCount, $s->dimensions->hashCount, $s->occupiedBitCount, $fp, $fn];
        echo implode(' ', [$n, ...$actual, $fp / 200000, $s->conditionalErrorRate, $s->dimensions->estimatedErrorRate]).PHP_EOL;
        if ($actual !== [$m, $k, $occupied, $expected, 0]) {
            throw new RuntimeException('Production compatibility regression');
        }
    }
}
