<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/conformance.php';
$db = new PDO('sqlite::memory:');
DatabaseSchema::install($db);
$s = new DatabaseStore($db);
$n = new FilterName('replace');
$o = new ScalableFilterOptions(['capacity' => 10000, 'max_layers' => 2]);
$s->createScalable($n, $o);
$s->rebuild($n, range(1, 10500));
$f = $s->open($n);
ensureScaled(count($f->scalableStatistics()->layers) === 2);
$db->exec('CREATE TEMP TABLE previous AS SELECT * FROM bloom_pages');
$db->exec('UPDATE bloom_pages SET (payload,checksum)=(SELECT payload,checksum FROM previous WHERE page_no=7) WHERE page_no=1');
refusal(CorruptFilter::class, fn () => $s->verify($n));
$db->exec('UPDATE bloom_pages SET (payload,checksum)=(SELECT payload,checksum FROM previous WHERE page_no=1) WHERE page_no=1');
$s->verify($n);
echo "Cross-layer substitution refused\n";
$s->rebuild($n, range(10, 10500));
$db->exec('UPDATE bloom_pages SET (payload,checksum)=(SELECT payload,checksum FROM previous WHERE page_no=0) WHERE page_no=0');
refusal(CorruptFilter::class, fn () => $s->open($n)->check('absent'));
echo "Cross-generation header refused before negative\n";
$db = new PDO('sqlite::memory:');
DatabaseSchema::install($db);
$s = new DatabaseStore($db);
$opt = new ScalableFilterOptions(['capacity' => 1, 'max_layers' => 5]);
foreach (['clear', 'delete', 'rebuild'] as $op) {
    $f = $s->createScalable($n, $opt);
    $f->add(1);
    refusal(LifecycleConflict::class, fn () => $s->rebuild($n, (static function () use ($op, $n, $s, $opt) {
        yield 0;
        yield 1;
        if ($op === 'delete') {
            $s->delete($n);
            $s->createScalable($n, $opt);
        } elseif ($op === 'clear') {
            $s->clear($n);
        } else {
            $s->rebuild($n, [42]);
        }
        $s->open($n)->add('winner');
        yield 2;
    })()));
    refusal(StaleFilterHandle::class, fn () => $f->add(3));
    ensureScaled($s->open($n)->mightContain('winner'));
    $s->delete($n);
    echo "$op during staged expansion preserved winner\n";
}
