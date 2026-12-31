<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;

require __DIR__.'/../Counting/checks.php';

[, $root, $driver, $mode] = $argv;
if ($driver === 'file') {
    $s = new FileStore(new FileStoreOptions($root));
} else {
    $pdo = new PDO("sqlite:$root/db");
    $pdo->exec('PRAGMA busy_timeout=5000');
    if ($mode === 'setup') {
        DatabaseSchema::install($pdo);
    }
    $s = new DatabaseStore($pdo);
}
$n = new FilterName('serial');
if ($mode === 'setup') {
    $f = $s->createCounting($n, new CountingFilterOptions(['capacity' => 1000]));
    $f->add(10);
    file_put_contents("$root/token", $f->operationId());

    return;
}
$f = $s->open($n);
if ($mode === 'end') {
    $s->verify($n);
    expectCount($f->mightContain(11));
    echo $f->countingStatistics()->occurrences;

    return;
}
$id = file_get_contents("$root/token");
echo "ready\n";
flush();
expectCount(trim(fgets(STDIN)) === 'go');
$start = hrtime(true);
match ($mode) {
    'shared' => $f->addOnce(11, $id),
    'remove' => $f->removeKnownPresent(10),
    'add' => $f->add(12),
    default => null,
};
$end = hrtime(true);
[$meta, $stats] = $f->countingSnapshot();
echo json_encode([$mode, $start, $end, hrtime(true), $meta['generation'], $meta['revision'], $stats->occurrences], JSON_THROW_ON_ERROR);
