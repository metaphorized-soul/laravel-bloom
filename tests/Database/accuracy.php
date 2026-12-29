<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\File\Disk;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
use SunnyNath\Bloom\Drivers\File\Manifest;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$name = new FilterName('diagnostic');
foreach ([[1, 13, 6, 6, 113], [10, 149, 9, 74, 232], [100, 1443, 10, 715, 195], [100000, 1437769, 10, 720425, 202]] as [$n,$m,$k,$occupied,$expected]) {
    $phase = $argv[1] ?? '';
    $root = dirname(__DIR__, 2).'/.build/dbaccuracy';
    if (! is_dir($root)) {
        mkdir($root, 0700, true);
    }
    if (! preg_match('/^[a-z0-9]+$/i', $argv[2])) {
        throw new RuntimeException;
    }
    $path = $root.'/'.$argv[2].'-'.$n;
    $db = new PDO('sqlite:'.$path.'.sqlite');
    if ($phase === 'creator') {
        DatabaseSchema::install($db);
    }
    $store = new DatabaseStore($db);
    if ($phase === 'creator') {
        $f = $store->create($name, new FilterOptions(['capacity' => $n]));
        $values = range(0, $n - 1);
        $memory = new MemoryStore;
        $file = new FileStore(new FileStoreOptions($root, $argv[2].$n));
        $a = $memory->create($name, $f->info()->options);
        $b = $file->create($name, $f->info()->options);
        $result = $f->addMany($values);
        $standard = StandardBloomFilter::create($name, $f->info()->options);
        if ($standard->addMany($values) !== $result || $standard->statistics() != $f->statistics()) {
            throw new RuntimeException('Standard filter mismatch');
        }
        if ($result !== $a->addMany($values) || $result !== $b->addMany($values) || $a->statistics() != $f->statistics() || $b->statistics() != $f->statistics()) {
            throw new RuntimeException('Cross-store insertion or stats');
        }
        $probes = range(0, $n + 99);
        if ($a->checkMany($probes) !== $f->checkMany($probes) || $b->checkMany($probes) !== $f->checkMany($probes)) {
            throw new RuntimeException('Cross-store membership');
        }
        $mem = (new ReflectionProperty($a, 'generation'))->getValue($a)->get()->engine->snapshot();
        $disk = new Disk($file->options);
        $folder = $disk->folder($name);
        $head = Manifest::load($disk, $folder);
        $data = file_get_contents($folder.'/'.$head->bank);
        $image = '';
        for ($i = 0; $i < $head->count(); $i++) {
            $len = min(4096, $head->dimensions->byteCount - 4096 * $i);
            $image .= substr($data, 16 + 8192 * $i + ord($head->table[$i * 33]) * $len, $len);
        }
        if ($image !== $mem || $standard->snapshot() !== $image) {
            throw new RuntimeException('Cross-store payload');
        }
        file_put_contents($path.'.expected', $image);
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
    $actualBytes = implode('', $db->query('SELECT payload FROM bloom_pages ORDER BY page_no')->fetchAll(PDO::FETCH_COLUMN));
    if ($actualBytes !== file_get_contents($path.'.expected')) {
        throw new RuntimeException('Database byte mismatch');
    }
    $s = $f->statistics();
    $actual = [$s->dimensions->bitCount, $s->dimensions->hashCount, $s->occupiedBitCount, $fp, $fn];
    echo implode(' ', [$n, ...$actual, $fp / 200000, $s->conditionalErrorRate, $s->dimensions->estimatedErrorRate]).PHP_EOL;
    if ($actual !== [$m, $k, $occupied, $expected, 0]) {
        throw new RuntimeException('Production compatibility regression');
    }
}
