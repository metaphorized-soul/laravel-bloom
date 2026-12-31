<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File;

use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;

require __DIR__.'/../Counting/checks.php';

function flock($handle, int $mode, &$blocked = null): bool
{
    global $after;
    $ok = \flock($handle, $mode, $blocked);
    if ($mode === LOCK_UN && isset($after)) {
        $hook = $after;
        $after = null;
        $hook();
    }

    return $ok;
}

$s = new FileStore(new FileStoreOptions($argv[1]));
$n = new FilterName('sample');
$f = $s->createCounting($n, new CountingFilterOptions(['capacity' => 1000]));
$after = fn () => $f->add(1);
if (method_exists($f, 'countingSnapshot')) {
    [$meta, $stats] = $f->countingSnapshot();
} else {
    $meta = $f->persistence();
    $stats = $f->countingStatistics();
}
echo "snapshot revision={$meta['revision']} occurrences=$stats->occurrences\n";
expectCount($meta['revision'] === $stats->occurrences && $f->countingStatistics()->occurrences === 1);
foreach (['clear', 'rebuild', 'replace'] as $task) {
    $f = $s->open($n);
    $before = $f->persistence();
    $after = function () use ($task, $s, $n) {
        if ($task === 'clear') {
            $s->clear($n);
        } elseif ($task === 'rebuild') {
            $s->rebuild($n, [1, 1]);
        } else {
            $s->delete($n);
            $s->createCounting($n, new CountingFilterOptions(['capacity' => 1000]));
        }
    };
    [$meta,$stats] = $f->countingSnapshot();
    expectCount($meta === $before && $s->open($n)->persistence()['generation'] !== $before['generation']);
    refused(StaleFilterHandle::class, fn () => $f->countingSnapshot());
    echo "snapshot $task stale PASS\n";
}
$s->delete($n);
