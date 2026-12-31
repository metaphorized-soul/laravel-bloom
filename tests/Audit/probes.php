<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;

require __DIR__.'/../Counting/checks.php';

[, $root, $driver] = $argv;
if ($driver === 'sqlite') {
    $connect = fn () => new PDO("sqlite:$root/db");
    DatabaseSchema::install($connect());
    $make = fn () => new DatabaseStore($connect());
} elseif ($driver === 'file') {
    $make = fn () => new FileStore(new FileStoreOptions($root));
} else {
    $make = fn () => new MemoryStore;
}
$n = new FilterName('probes');
$s = $make();
foreach ([1501, 1502] as $seed) {
    foreach ([.1, .01, .001, .0001, .00001] as $target) {
        $capacity = $seed === 1501 ? 100 : 1000;
        $count = $driver === 'memory' ? max(10000, (int) round(100 / $target)) : ($target >= .01 ? 10000 : 1000);
        $options = new CountingFilterOptions(['capacity' => $capacity, 'error_rate' => $target, 'counter_bits' => 16]);
        $s->createCounting($n, $options);
        $values = array_map(fn ($i) => "audit/$seed/$i", range(1, $capacity));
        $s->rebuild($n, $values);
        $f = ($driver === 'memory' ? $s : $make())->open($n);
        foreach ($values as $v) {
            expectCount($f->mightContain($v));
        }
        $hits = 0;
        for ($i = 0; $i < $count; $i++) {
            $hits += (int) $f->mightContain("negative/$seed/$i");
        }
        $stats = $f->countingStatistics();
        echo implode(',', [$driver, $seed, $capacity, $target, $count, $hits, $stats->nonzero, $stats->conditionalErrorRate, 0])."\n";
        $s->delete($n);
    }
}
