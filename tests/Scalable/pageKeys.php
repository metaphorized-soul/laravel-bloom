<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\ScalableReservation;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/conformance.php';
$db = new PDO('sqlite::memory:');
DatabaseSchema::install($db);
$s = new DatabaseStore($db);
$n = new FilterName('keys');
$f = $s->createScalable($n, new ScalableFilterOptions(['capacity' => 18000, 'max_layers' => 1]));
$f->add('retained');
$db->exec('CREATE TEMP TABLE valid AS SELECT * FROM bloom_pages');
$actions = [fn () => $s->open($n), fn () => $f->info(), fn () => $f->check(0), fn () => $f->mightContain('retained'), fn () => $f->checkMany([0]), fn () => $f->add(1), fn () => $f->addMany([1]), fn () => $f->scalableStatistics(), fn () => $s->verify($n), fn () => $s->clear($n), fn () => $s->delete($n), fn () => $s->rebuild($n, [1]), fn () => $s->clearIfCurrent($f), fn () => $s->deleteIfCurrent($f)];
echo 'SQLite '.$db->query('SELECT sqlite_version()')->fetchColumn()."\n";
foreach ([[4, '4.5', 'real'], [1, '1.25', 'real'], [5, '5.125', 'real'], [9, '8.999', 'real'], [4, '0.75', 'real'], [2, '-1', 'integer'], [4, "'page'", 'text'], [4, "'4.0e+'", 'text'], [4, "x'34'", 'blob'], [4, '1e99', 'real'], [4, '9223372036854775807', 'integer'], [4, 'zeroblob(16777216)', 'blob'], [0, null, null], [4, null, null], [9, null, null], [10, '10', 'integer'], [10, '4.25', 'real']] as [$i,$expr,$expected]) {
    $db->exec($i === 10 ? "INSERT INTO bloom_pages SELECT filter_id,$expr,payload,checksum FROM valid WHERE page_no=0" : (($expr === null ? 'DELETE FROM bloom_pages' : "UPDATE bloom_pages SET page_no=$expr")." WHERE page_no=$i"));
    $type = $db->query("SELECT typeof(page_no) FROM bloom_pages WHERE typeof(page_no)<>'integer' OR page_no NOT BETWEEN 0 AND 9")->fetchColumn() ?: null;
    ensureScaled($type === $expected);
    $db->exec('CREATE TEMP TABLE damaged AS SELECT * FROM bloom_pages');
    foreach ($actions as $action) {
        refusal(CorruptFilter::class, $action);
    }
    foreach (['bloom_pages EXCEPT SELECT * FROM damaged', 'damaged EXCEPT SELECT * FROM bloom_pages'] as $comparison) {
        ensureScaled($db->query("SELECT COUNT(*) FROM (SELECT * FROM $comparison)")->fetchColumn() === 0);
    }
    $db->exec('DROP TABLE damaged');
    $db->exec('DELETE FROM bloom_pages; INSERT INTO bloom_pages SELECT * FROM valid');
    $s->verify($n);
    ensureScaled($f->mightContain('retained'));
    echo "Keys,$i,".($expr ?? 'deleted').','.($type ?? 'missing').','.count($actions).",restored\n";
}
$db->exec("UPDATE bloom_pages SET page_no='4.00' WHERE page_no=4");
ensureScaled($db->query('SELECT typeof(page_no) FROM bloom_pages WHERE page_no=4')->fetchColumn() === 'integer');
$s->verify($n);
echo "Integer affinity valid\n";
$old = 'SELECT COUNT(*) FROM bloom_pages WHERE filter_id=? AND page_no BETWEEN 0 AND 9';
$new = 'SELECT COUNT(*),COUNT(CASE WHEN valid_page=1 THEN 1 END) FROM (SELECT CASE WHEN typeof(page_no)=\'integer\' AND page_no BETWEEN 0 AND 9 THEN 1 ELSE 0 END AS valid_page FROM bloom_pages WHERE filter_id=? LIMIT 11) page_keys';
foreach (['old' => $old, 'new' => $new] as $label => $q) {
    $stmt = $db->prepare($q);
    $times = [];
    for ($j = 0; $j < 100; $j++) {
        $start = hrtime(true);
        $stmt->execute([$s->options->key('keys')]);
        ensureScaled((int) $stmt->fetchColumn() === 10);
        $times[] = (hrtime(true) - $start) / 1000;
    }
    sort($times);
    echo "PageCost,$label,100,$times[49],$times[94],$times[99]\n";
}
foreach ([['max_layers' => 1], ['max_layer_bytes' => 100], ['max_bytes' => 100], ['error_rate' => 2e-9]] as $over) {
    $r = ScalableReservation::plan(new ScalableFilterOptions($over + ['capacity' => 40]), 65536);
    ensureScaled($r->layerCount === 1 && $r->stopReason === (isset($over['error_rate']) ? 'mathematical_limit' : array_key_first($over)));
}
$r = ScalableReservation::plan(new ScalableFilterOptions(['capacity' => 1000000]), 2097152);
ensureScaled($r->layerCount === 1 && $r->stopReason === 'store_limit' && $r->bitmapBytes === 1977542);
$small = new DatabaseStore($db, new DatabaseStoreOptions(maxFilterBytes: 4196));
$a = new FilterName('small');
$small->createScalable($a, new ScalableFilterOptions(['capacity' => 40]));
foreach (['reopen', 'rebuild', 'clear'] as $job) {
    if ($job === 'rebuild') {
        $s->rebuild($a, [1]);
    }
    if ($job === 'clear') {
        $s->clear($a);
    }
    $stats = $s->open($a)->scalableStatistics();
    ensureScaled(! $stats->canExpand && ! $stats->rolloverRequired && $stats->reservation->layerCount === 1 && $stats->remainingBytes > 6000000);
}
refusal(CorruptFilter::class, fn () => (new DatabaseStore($db, new DatabaseStoreOptions(maxFilterBytes: 4096)))->open($a));
echo "Reservation ceilings and lifecycle OK\n";
