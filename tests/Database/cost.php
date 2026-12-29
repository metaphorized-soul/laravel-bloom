<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;

require dirname(__DIR__, 2).'/vendor/autoload.php';

require __DIR__.'/measurement.php';

echo "capacity driver operation median_ms p95_ms sql tx pages_read pages_written payload_in payload_out rollback peak delta\n";
$root = dirname(__DIR__, 2).'/.build/cost7';
if (! is_dir($root)) {
    mkdir($root, 0700, true);
}
$server = getenv('BLOOM_TEST_DSN');
foreach ([1000, 100000, 1000000] as $n) {
    $name = new FilterName('users');
    $options = new FilterOptions(['capacity' => $n]);
    $values = range(1, 100);
    foreach (($server ? ['server'] : ['sqlite', 'file', 'memory']) as $driver) {
        $rows = [];
        for ($i = 0; $i < 5; $i++) {
            $path = $root.'/'.bin2hex(random_bytes(8));
            $dsn = $server ?: 'sqlite:'.$path;
            $prefix = 'b'.bin2hex(random_bytes(6)).'_';
            $optionsDb = new DatabaseStoreOptions(tablePrefix: $prefix);
            $fo = new FileStoreOptions($path.'-files');
            if (in_array($driver, ['sqlite', 'server'], true)) {
                $db = bench('connect', fn () => new MeasuredPDO($dsn));
                bench('schema', fn () => DatabaseSchema::install($db, $optionsDb));
                if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                    for ($j = 0; $j < 5; $j++) {
                        bench('engineCheck', function () use ($db, $prefix) {
                            $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN (?,?,?) AND engine='InnoDB'");
                            $stmt->execute([$prefix.'guard', $prefix.'filters', $prefix.'pages']);

                            return (int) $stmt->fetchColumn() === 3;
                        });
                    }
                }
            }
            $store = match ($driver) {
                'server','sqlite' => new DatabaseStore($db, $optionsDb),'memory' => new MemoryStore,'file' => new FileStore($fo)
            };
            $f = bench('create', fn () => $store->create($name, $options));
            bench('insert', fn () => $f->add(0));
            bench('duplicate', fn () => $f->add(0));
            for ($trial = 0; $trial < 5; $trial++) {
                bench('warm', fn () => $f->mightContain(0));
                bench('cold', fn () => $store->open($name)->mightContain(0));
                if (in_array($driver, ['sqlite', 'server'], true)) {
                    bench('newPDO', fn () => (new DatabaseStore(new MeasuredPDO($dsn), $optionsDb))->open($name)->mightContain(0));
                    bench('newStore', fn () => (new DatabaseStore($db, $optionsDb))->open($name)->mightContain(0));
                } elseif ($driver === 'file') {
                    bench('newStore', fn () => (new FileStore($fo))->open($name)->mightContain(0));
                }
            }
            bench('add100', fn () => $f->addMany($values));
            bench('check100', fn () => ! in_array(false, $f->mightContainMany($values), true));
            if ($driver !== 'memory') {
                bench('verify', fn () => $store->verify($name));
            }
            $stats = bench('stats', fn () => $f->statistics());
            if ($driver === 'sqlite' && $i === 0) {
                echo "# $n payload ".$stats->dimensions->byteCount.' sqlite_file '.filesize($path)."\n";
            }
            bench('rebuild', fn () => $store->rebuild($name, $values));
            bench('clear', fn () => $store->clear($name));
            bench('delete', fn () => $store->delete($name));
        }
        foreach ($rows as $label => $samples) {
            $fields = [];
            foreach (array_keys($samples[0]) as $col) {
                $a = array_column($samples, $col);
                sort($a);
                $fields[] = round($a[intdiv(count($a), 2)], 4);
                if (! $col) {
                    $fields[] = count($a) >= 20 ? round($a[(int) ceil(.95 * count($a)) - 1], 4) : '-';
                }
            }
            echo "$n $driver $label ".implode(' ', $fields)."\n";
        }
    }
}
