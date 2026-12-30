<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\IndeterminateMutation;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;

require __DIR__.'/checks.php';
require __DIR__.'/../Scalable/hooks.php';
[, $root, $mode, $task, $boundary] = $argv;
$stop = null;
$store = new FileStore(new FileStoreOptions($root));
$name = new FilterName('interrupted');
if ($mode === 'init') {
    $f = $store->createCounting($name, new CountingFilterOptions(['capacity' => 10000, 'counter_bits' => 16]));
    $first = $f->operationId();
    $f->addOnce(1, $first);
    $f->addMany(range(2, 32));
    file_put_contents("$root/ids", $first."\n".$f->operationId());

    return;
}
[$first, $last] = explode("\n", file_get_contents("$root/ids"));
$f = $store->open($name);
if ($mode === 'kill') {
    $kill = true;
    $stop = $boundary;
    if ($task === 'rebuild') {
        $store->rebuild($name, [44, 44]);
    } else {
        $f->addOnce(33, $last);
    }
    throw new RuntimeException('Missed hook');
}
$store->verify($name);
if ($boundary === 'pending') {
    $f->addOnce(1, $first);
    expectCount($f->countingStatistics()->occurrences === 32);
} elseif ($task === 'rebuild') {
    refused(StaleFilterHandle::class, fn () => $f->addOnce(1, $first));
    expectCount($f->countingStatistics()->occurrences === 2 && $f->mightContain(44));
} else {
    refused(IndeterminateMutation::class, fn () => $f->addOnce(1, $first));
    $f->addOnce(33, $last);
    expectCount($f->countingStatistics()->occurrences === 33 && $f->mightContain(33));
}
$store->verify($name);
