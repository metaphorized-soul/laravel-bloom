<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\File\Disk;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
use SunnyNath\Bloom\Drivers\File\Manifest;
use SunnyNath\Bloom\Drivers\File\Pages;
use SunnyNath\Bloom\Drivers\File\Trace;

require __DIR__.'/../Counting/checks.php';
[, $driver, $type, $root, $action, $id] = $argv;
putenv("BLOOM_TRACE_TYPE=$type");
require __DIR__.'/trace.php';
$s = new FileStore(new FileStoreOptions($root));
$n = new FilterName('target');
$other = new FilterName('other');
$opts = new CountingFilterOptions(['capacity' => 1000, 'counter_bits' => 8]);
if ($action === 'mpPrepare') {
    $s->create($other, new FilterOptions(['capacity' => 100]))->add(1);
    $f = $type === 'standard' ? $s->create($n, new FilterOptions(['capacity' => 1000])) : $s->createCounting($n, $opts);
    $f->add(1);
    $disk = new Disk($s->options);
    file_put_contents("$root/expected", Manifest::load($disk, $disk->folder($n))->generation);

    return;
}
$f = $s->open($n);
if ($action === 'mpVerify' || $action === 'mpInspect') {
    $acks = file("$root/ackMP", FILE_IGNORE_NEW_LINES);
    $s->verify($n);
    expectCount(! in_array(false, $f->mightContainMany([1, ...$acks]), true));
    $disk = new Disk($s->options);
    $head = Manifest::load($disk, $disk->folder($n));
    expectCount($head->generation === file_get_contents("$root/expected"));
    if ($type === 'standard') {
        $reference = StandardBloomFilter::create($n, new FilterOptions(['capacity' => 1000]));
        $reference->addMany([1, ...$acks]);
        $raw = Pages::run($disk, $head, false, fn ($pages) => implode('', $pages->read(range(0, $head->count() - 1))));
        expectCount($raw === $reference->snapshot());
    } else {
        $expected = str_repeat("\0", $opts->byteCount);
        foreach ([1, ...$acks] as $v) {
            foreach ((new IndexedHashGenerator)->indexes((new TypedValueEncoder)->encode($v), $opts->dimensions) as $pos) {
                $expected[$pos] = chr(ord($expected[$pos]) + 1);
            }
        }
        $raw = Pages::run($disk, $head, false, fn ($pages) => implode('', $pages->read(range(2, $head->count() - 1))));
        expectCount($expected === $raw && $f->countingStatistics()->occurrences === count($acks) + 1);
    }
    echo "Family $type ".count($acks)." PASS\n";

    return;
}
touch("$root/mp$id");
while (! file_exists("$root/start")) {
    usleep(1000);
}
if ($action === 'mpReader') {
    $g = $s->open($other);
    for ($i = 0; $i < 12; $i++) {
        $operation = 'target';
        expectCount($f->mightContain(1));
        $operation = 'other';
        expectCount($g->mightContain(1));
    }

    return;
}
for ($j = 0; $j < 4; $j++) {
    $operation = "writer-$id-$j";
    Trace::log(['begin' => $operation, 'at' => hrtime(true)]);
    $f->add($operation);
    Trace::log(['ack' => $operation, 'at' => hrtime(true)]);
    echo "$operation\n";
}
