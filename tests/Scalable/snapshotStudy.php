<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Algorithms\ScalableBloomFilter;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Storage\BinaryBitSet;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/conformance.php';
$pdo = new PDO('sqlite::memory:');
DatabaseSchema::install($pdo);
$s = new DatabaseStore($pdo);
$n = new FilterName('snapshot');
$encoder = new TypedValueEncoder;
echo "seed,target,layers,probes,hits,rate,lower,upper,power,status,fn\n";
foreach ([[1, 0.01, 100000], [7, 0.001, 100000], [23, 0.0001, 400000], [31, 0.000001, 1000000]] as [$seed,$target,$probes]) {
    $o = new ScalableFilterOptions(['capacity' => 2, 'max_layers' => 4, 'error_rate' => $target]);
    $f = $s->createScalable($n, $o);
    $values = [];
    for ($j = 0; $j < 30; $j++) {
        $values[] = "input:$seed:$j";
    }
    $f->addMany($values);
    $s->verify($n);
    $live = $s->open($n);
    ensureScaled(! in_array(false, $live->mightContainMany($values), true));
    $stats = $live->scalableStatistics();
    $data = $pdo->query('SELECT payload FROM bloom_pages WHERE page_no=1')->fetchColumn();
    $offset = 0;
    $sets = [];
    foreach ($stats->layers as $layer) {
        $d = $layer->dimensions;
        $sets[] = BinaryBitSet::fromBytes($d->bitCount, substr($data, $offset, $d->byteCount));
        $offset += $d->byteCount;
    }
    // Probe the verified snapshot offline. Storage engines with equal images share these outcomes.
    $hits = 0;
    for ($i = 0; $i < $probes; $i++) {
        $v = "negative:$seed:$i";
        $frame = $encoder->encode($v);
        $yes = false;
        foreach ($sets as $index => $set) {
            if ($set->testAll(ScalableBloomFilter::positions($frame, $index, $stats->layers[$index]->dimensions))) {
                $yes = true;
                break;
            }
        }
        if ($i < 64) {
            ensureScaled($yes === $live->mightContain($v));
        }
        $hits += (int) $yes;
    }
    $rate = $hits / $probes;
    $a = 3.29 ** 2 / $probes;
    $w = 3.29 * sqrt(($rate * (1 - $rate) + $a / 4) / $probes);
    $lo = max(0, ($rate + $a / 2 - $w) / (1 + $a));
    $hi = min(1, ($rate + $a / 2 + $w) / (1 + $a));
    $status = $lo > 2 * $target ? 'FAIL' : ($lo > $target ? 'WARN' : 'PASS');
    echo implode(',', [$seed, $target, count($sets), $probes, $hits, $rate, $lo, $hi, $target * $probes < 30 ? 'low' : 'adequate', $status, 0])."\n";
    ensureScaled($status !== 'FAIL');
    $s->delete($n);
}
