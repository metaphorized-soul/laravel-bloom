<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;

require __DIR__.'/../Counting/checks.php';

$db = new PDO('sqlite::memory:');
DatabaseSchema::install($db);
$n = new FilterName('heap');
foreach (['sqlite' => new DatabaseStore($db), 'file' => new FileStore(new FileStoreOptions($argv[1]))] as $driver => $s) {
    foreach ([4, 8, 16] as $width) {
        $s->createCounting($n, new CountingFilterOptions(['capacity' => 10000, 'counter_bits' => $width]));
        $handles = [];
        foreach (['open', 'rebuild', 'release'] as $stage) {
            memory_reset_peak_usage();
            if ($stage === 'open') {
                for ($i = 0; $i < 64; $i++) {
                    $handles[] = $s->open($n);
                }
            } elseif ($stage === 'rebuild') {
                $s->rebuild($n, range(1, 1000));
                $s->verify($n);
                expectCount($s->open($n)->countingStatistics()->occurrences === 1000);
            } else {
                $handles = [];
                $s->delete($n);
                gc_collect_cycles();
            }
            echo implode(',', [$driver, $width, $stage, count($handles), memory_get_usage(), memory_get_usage(true), memory_get_peak_usage(), getrusage()['ru_maxrss'] ?? 'unavailable'])."\n";
        }
    }
}
