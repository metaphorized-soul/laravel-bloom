<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;

require __DIR__.'/../Counting/checks.php';
[, $server,$phase] = $argv;
expectCount(getenv('BLOOM_AUDIT_DISPOSABLE') === 'yes');
$create = $phase === 'save';
if ($create) {
    spl_autoload_register(static function ($class) {
        require '/tmp/previous/src/'.str_replace('\\', '/', substr($class, 16)).'.php';
    }, true, true);
}
expectCount(str_starts_with((new ReflectionClass(DatabaseStore::class))->getFileName(), '/tmp/previous/') === $create);
$dsn = match ($server) {
    'sqlite' => 'sqlite:/tmp/previous/test.db',
    'postgres' => 'pgsql:host=postgres;dbname='.getenv('BLOOM_TEST_USER'),
    'mysql', 'mariadb' => "mysql:host=$server;dbname=".getenv('BLOOM_TEST_USER'),
};
$db = new PDO($dsn, getenv('BLOOM_TEST_USER'), getenv('BLOOM_TEST_PASSWORD'));
$o = new DatabaseStoreOptions('previous', 'prev_');
if ($create) {
    DatabaseSchema::install($db, $o);
}
$s = new DatabaseStore($db, $o);
foreach (['standard', 'scalable', 4, 8, 16] as $type) {
    $n = new FilterName('test'.$type);
    $file = "/tmp/previous/$type";
    if ($create) {
        $f = match ($type) {
            'standard' => $s->create($n, new FilterOptions(['capacity' => 1000])),
            'scalable' => $s->createScalable($n, new ScalableFilterOptions(['capacity' => 1000, 'max_layers' => 2])),
            default => $s->createCounting($n, new CountingFilterOptions(['capacity' => 1000, 'counter_bits' => $type])),
        };
        $f->addMany([1, "a\0", 1]);
        if (is_int($type)) {
            $id = $f->operationId();
            $f->addOnce(2, $id);
            file_put_contents($file, $id);
        }

        continue;
    }
    $f = $s->open($n);
    expectCount($f->mightContain(1) && $f->mightContain("a\0"));
    if (is_int($type)) {
        $f->addOnce(2, file_get_contents($file));
        expectCount($f->countingStatistics()->occurrences === 4);
        $f->removeKnownPresent(1);
        expectCount($f->countingStatistics()->occurrences === 3 && $f->mightContain(1));
        $key = $db->quote($o->key($n->value));
        [$raw,$sum] = $db->query("SELECT payload,checksum FROM prev_pages WHERE page_no=0 AND filter_id=$key")->fetch(PDO::FETCH_NUM);
        $raw = is_resource($raw) ? stream_get_contents($raw) : $raw;
        foreach (['page_no=9000', 'payload=substr(payload,1,8)', "checksum='stale'"] as $damage) {
            $db->exec("UPDATE prev_pages SET $damage WHERE page_no=0 AND filter_id=".$db->quote($o->key($n->value)));
            refused(CorruptFilter::class, fn () => $f->mightContain(1));
            $restore = $db->prepare("UPDATE prev_pages SET page_no=0,payload=?,checksum=? WHERE page_no IN (0,9000) AND filter_id=$key");
            $restore->bindValue(1, $raw, PDO::PARAM_LOB);
            $restore->bindValue(2, $sum);
            $restore->execute();
            $s->verify($n);
        }
    }
    $f->add(3);
    expectCount($s->open($n)->mightContain(3));
    $s->verify($n);
    $s->clear($n);
    $s->rebuild($n, [1, 1]);
    expectCount($s->open($n)->mightContain(1));
    $s->delete($n);
    echo "HISTORY $server $type PASS heap=".memory_get_usage().' allocated='.memory_get_usage(true).' peak='.memory_get_peak_usage().' rss='.getrusage()['ru_maxrss']."\n";
}
