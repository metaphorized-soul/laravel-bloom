<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

require __DIR__.'/bootstrap.php';

// Dedicated server only. INFO counters include other clients if the endpoint is shared.
$r = redisClient();
$s = redisStore();
$n = new FilterName('maximum');
$f = $s->create($n, new FilterOptions(['capacity' => 1166896]));
function counters(object $r): array
{
    $stats = $r->executeRaw(['INFO', 'commandstats']);
    preg_match_all('/cmdstat_(\w+):calls=(\d+),usec=(\d+)/', $stats, $matches, PREG_SET_ORDER);
    $calls = $time = 0;
    foreach ($matches as [, $op, $count, $us]) {
        $calls += (int) $count;
        if ($op === 'evalsha') {
            $time = (int) $us;
        }
    }

    return [$calls, $time];
}
foreach (['add' => fn () => $f->add(1), 'lookup' => fn () => $f->check(1), 'scope' => fn () => $s->verifyScope(), 'replace' => fn () => $s->rebuild($n, [1])] as $label => $fn) {
    [$c, $t] = counters($r);
    $fn();
    [$next, $elapsed] = counters($r);
    echo $label.' commands including script '.($next - $c - 1).' evalsha_us '.($elapsed - $t)."\n";
    $memory = $r->info('memory')['Memory'];
    echo 'server used '.$memory['used_memory'].' high water '.$memory['used_memory_peak']."\n";
}
$s->delete($n);
