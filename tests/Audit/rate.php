<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\IndeterminateMutation;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;

require __DIR__.'/../Counting/checks.php';

$db = new PDO('sqlite::memory:');
DatabaseSchema::install($db);
$s = new DatabaseStore($db);
$n = new FilterName('rates');
echo "target_per_s,observed_per_s,issue_ns,dispatch_to_commit_ns,elapsed32_ns,earliest_revision\n";
foreach ([1, 10, 100, 1000, 10000] as $rate) {
    $f = $s->createCounting($n, new CountingFilterOptions(['capacity' => 100]));
    $start = hrtime(true);
    $token = $f->operationId();
    $issued = hrtime(true);
    $f->addOnce(0, $token);
    $t = hrtime(true);
    for ($i = 1; $i <= 32; $i++) {
        $delay = (int) (($t + $i * 1e9 / $rate - hrtime(true)) / 1000);
        if ($delay > 0) {
            usleep($delay);
        }
        $f->add($i);
        if ($i === 31) {
            $f->addOnce(0, $token);
            expectCount($f->persistence()['revision'] === 32);
        }
    }
    $elapsed = hrtime(true) - $t;
    refused(IndeterminateMutation::class, fn () => $f->addOnce(0, $token));
    [$meta, $stats] = $f->countingSnapshot();
    expectCount($stats->occurrences === 33 && $meta['oldest_eligible_issue'] === 2);
    echo implode(',', [$rate, 32e9 / $elapsed, $issued - $start, $t - $issued, $elapsed, $meta['oldest_eligible_issue']])."\n";
    $s->delete($n);
}
