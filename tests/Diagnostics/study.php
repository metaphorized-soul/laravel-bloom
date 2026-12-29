<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Algorithms\FilterSizer;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Tests\Diagnostics\DoubleHashIndexGenerator;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$encoder = new TypedValueEncoder;

$old = new DoubleHashIndexGenerator;
$new = new IndexedHashGenerator;
$mode = $argv[1] ?? 'study';
$capacities = match ($mode) {
    'baseline' => [1, 10, 100, 100000],
    'bench' => [1000, 100000, 1000000],
    default => [1, 2, 5, 10, 25, 50, 100, 1000, 10000, 100000]
};
$rates = match ($mode) {
    'baseline' => [0.001],
    'bench' => [0.01, 0.001, 0.0001],
    default => [0.1, 0.01, 0.001, 0.0001]
};
foreach ($capacities as $n) {
    foreach ($rates as $p) {
        $d = FilterSizer::calculate(new FilterOptions(['capacity' => $n, 'error_rate' => $p]));
        foreach (['old', 'new'] as $version) {
            [$m,$k,$estimate] = $version === 'old' ? $old::shape($n, $p) : [$d->bitCount, $d->hashCount, $d->estimatedErrorRate];
            $indexes = $version === 'old' ? fn (string $v) => $old->indexes($v, $m, $k) : fn (string $v) => $new->indexes($v, $d);
            if ($mode === 'bench') {
                $frames = [];
                for ($i = 0; $i < 5000; $i++) {
                    $frames[] = $encoder->encode($i);
                }
                $times = [];
                memory_reset_peak_usage();
                $base = memory_get_usage();
                for ($trial = 0; $trial < 5; $trial++) {
                    $start = hrtime(true);
                    foreach ($frames as $frame) {
                        $indexes($frame);
                    }
                    $times[] = (hrtime(true) - $start) / 1e6;
                }
                sort($times);
                echo implode(' ', [$version, $n, $p, $m, $k, $times[2], round(5000000 / $times[2]), memory_get_peak_usage() - $base]).PHP_EOL;

                continue;
            }
            $probes = $mode === 'baseline' ? 200000 : 20000;
            foreach ($mode === 'baseline' ? ['int'] : ['int', 'digits', 'email', 'prefix', 'binary'] as $family) {
                $seen = str_repeat('0', $m);
                $fp = 0;
                for ($i = 0; $i < 2 * $n + $probes; $i++) {
                    $id = $i < $n ? $i : $i - $n;
                    $value = match ($family) {
                        'int' => $id,'digits' => (string) $id,'email' => "user$id@example.org",'prefix' => str_repeat('A', 64).$id,'binary' => pack('N', $id)
                    };
                    $positions = $indexes($encoder->encode($value));
                    if ($i < $n) {
                        foreach ($positions as $j) {
                            $seen[$j] = '1';
                        }
                    } else {
                        foreach ($positions as $j) {
                            if ($seen[$j] === '0') {
                                if ($i < 2 * $n) {
                                    throw new RuntimeException('False negative');
                                }

                                continue 2;
                            }
                        }
                        if ($i >= 2 * $n) {
                            $fp++;
                        }
                    }
                }
                echo implode(' ', [$version, $n, $p, $m, $k, $estimate, $family, substr_count($seen, '1'), $probes, $fp, $fp / $probes]).PHP_EOL;
            }
        }
    }
}
