<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Exceptions as E;
use SunnyNath\Bloom\Core\Storage\CountingLayout;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;

require __DIR__.'/checks.php';
$db = new PDO('sqlite::memory:');
DatabaseSchema::install($db);
$store = new DatabaseStore($db);
$n = new FilterName('c');
foreach ([4, 8, 16] as $width) {
    $o = new CountingFilterOptions(['capacity' => 100000, 'counter_bits' => $width]);
    $limit = ini_get('memory_limit');
    if ($width === 16) {
        ini_set('memory_limit', '14M');
        refused(E\MemoryLimitExceeded::class, fn () => $store->createCounting($n, $o));
        ini_set('memory_limit', $limit);
    }
    $f = $store->createCounting($n, $o);
    ini_set('memory_limit', '14M');
    $db->exec('CREATE TEMP TABLE prior AS SELECT * FROM bloom_pages');
    $token = $f->operationId();
    $f->addOnce(1, $token);
    $db->exec('CREATE TEMP TABLE good AS SELECT * FROM bloom_pages');
    foreach (['UPDATE bloom_pages SET page_no=2.5 WHERE page_no=2', 'UPDATE bloom_pages SET page_no=zeroblob(16000000) WHERE page_no=1', 'DELETE FROM bloom_pages WHERE page_no=2', 'UPDATE bloom_pages SET payload=zeroblob(16000000) WHERE page_no=0', 'UPDATE bloom_pages SET payload=CAST(payload AS TEXT) WHERE page_no=0', 'UPDATE bloom_pages SET payload=zeroblob(4096) WHERE page_no=0', 'UPDATE bloom_pages SET payload=zeroblob(4096) WHERE page_no=1', 'DELETE FROM bloom_pages WHERE page_no=0;INSERT INTO bloom_pages SELECT * FROM prior WHERE page_no=0', 'DELETE FROM bloom_pages WHERE page_no=1;INSERT INTO bloom_pages SELECT * FROM prior WHERE page_no=1'] as $damage) {
        $db->exec($damage);
        refused(E\StorageFailure::class, fn () => $f->check(1));
        refused(E\StorageFailure::class, fn () => $f->add(1));
        $db->exec('DELETE FROM bloom_pages;INSERT INTO bloom_pages SELECT * FROM good');
        $f->addOnce(1, $token);
        expectCount($f->countingStatistics()->occurrences === 1);
    }
    $db->exec('DROP TABLE prior;DROP TABLE good');
    $store->verify($n);
    $store->delete($n);
    ini_set('memory_limit', $limit);
    echo "CBFintegrity SQLite width $width 9 damaged sets PASS\n";
}
$stores = [];
$handles = [];
foreach ([4, 8, 16] as $w) {
    $db = new PDO('sqlite::memory:');
    DatabaseSchema::install($db);
    $stores[$w] = new DatabaseStore($db);
    $handles[$w] = $stores[$w]->createCounting($n, new CountingFilterOptions(['capacity' => 100, 'counter_bits' => $w]));
}
mt_srand(142);
$bag = [];
for ($i = 0; $i < 300; $i++) {
    $add = ! $bag || mt_rand(0, 1);
    if ($add) {
        $v = mt_rand(1, 90);
        $bag[] = $v;
    } else {
        $index = array_rand($bag);
        $v = $bag[$index];
        unset($bag[$index]);
    }
    $compare = [];
    foreach ($handles as $w => $h) {
        if ($add) {
            $h->add($v);
        } else {
            $h->removeKnownPresent($v);
        }
        $stats = $h->countingStatistics();
        expectCount($stats->occurrences === count($bag));
        $compare[$w] = [$stats->sum, $stats->maximumObserved, $stats->nonzero, $h->mightContainMany([1, 2, 3, 4, 5, 1000 + $i])];
    }
    expectCount($compare[4] === $compare[8] && $compare[4] === $compare[16]);
}
foreach ($handles as $w => $h) {
    foreach ($bag as $v) {
        expectCount($h->mightContain($v));
        $h->removeKnownPresent($v);
    }
    expectCount($h->countingStatistics()->sum === 0);
    $stores[$w]->verify($n);
}
echo 'CBF controlled widths seed 142 steps 300 drain PASS peak '.memory_get_peak_usage()."\n";
refused(E\MemoryLimitExceeded::class, fn () => new CountingLayout(new CountingFilterOptions(['capacity' => 1000000000, 'max_bytes' => PHP_INT_MAX]), PHP_INT_MAX));
