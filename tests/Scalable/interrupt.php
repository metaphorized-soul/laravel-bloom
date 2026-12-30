<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File;

use PDO;
use PDOStatement;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/conformance.php';

[, $root,$driver,$job] = $argv;
$sql = $reads = $readBytes = 0;
$armed = false;
function interruptPublication(): void
{
    global $armed,$root,$job;
    if (! $armed) {
        return;
    }
    if ($job === 'fail') {
        throw new StorageFailure('Injected before commit');
    }
    touch("$root/paused");
    sleep(60);
    throw new \RuntimeException('Expected termination');
}
function rename(string $source, string $destination): bool
{
    if (str_ends_with($destination, '/head')) {
        interruptPublication();
    }

    return \rename($source, $destination);
}
function fread($h, int $length): string|false
{
    global $reads,$readBytes;
    if ($length <= 4096 && $length > 16) {
        $reads++;
        $readBytes += $length;
    }

    return \fread($h, $length);
}
final class TraceStatement extends PDOStatement
{
    public function execute(?array $params = null): bool
    {
        global $sql,$reads;
        $sql++;
        $ok = parent::execute($params);
        if (str_contains($this->queryString, 'page_no IN') && str_starts_with($this->queryString, 'SELECT')) {
            $reads += substr_count($this->queryString, '?') - 1;
        }
        if (str_contains($this->queryString, 'filters SET')) {
            interruptPublication();
        }

        return $ok;
    }
}
if ($driver === 'file') {
    $s = new FileStore(new FileStoreOptions($root, maxFilterBytes: 33554432));
} else {
    $db = new PDO("sqlite:$root/test");
    $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [TraceStatement::class]);
    if ($job === 'init') {
        DatabaseSchema::install($db);
    }
    $s = new DatabaseStore($db, new DatabaseStoreOptions(maxFilterBytes: 33554432));
}
$n = new FilterName('interrupt');
if ($job === 'init') {
    $s->createScalable($n, new ScalableFilterOptions(['capacity' => 1, 'max_layers' => 4]))->add('first');
    $s->createScalable(new FilterName('large'), new ScalableFilterOptions(['capacity' => 8000000, 'max_layer_bytes' => 30000000, 'max_bytes' => 30000000]))->add('large');

    return;
}
if ($job === 'limited') {
    $large = new FilterName('large');
    $l = $s->open($large);
    ensureScaled($l->mightContain('large'));
    $bytes = $l->scalableStatistics()->bytes;
    ensureScaled($bytes > 12582912 && $reads < 50);
    if (isset($db)) {
        $storage = $db->query('SELECT SUM(length(payload)) FROM bloom_pages WHERE filter_id=(SELECT filter_id FROM bloom_pages GROUP BY filter_id ORDER BY COUNT(*) DESC LIMIT 1)')->fetchColumn();
    } else {
        $folder = (new Disk($s->options))->folder($large);
        $storage = filesize($folder.'/head') + filesize($folder.'/0');
    }
    echo "SBFio,$driver,$bytes,$storage,$reads,$sql,".memory_get_peak_usage()."\n";

    return;
}
$f = $s->open($n);
if ($job === 'fail' || $job === 'kill') {
    $armed = true;
    refusal(StorageFailure::class, fn () => $f->add('second'));
    $armed = false;
}
if ($job === 'corrupt') {
    $db->exec('UPDATE bloom_pages SET payload=zeroblob(16777216) WHERE page_no=0');
    refusal(CorruptFilter::class, fn () => $f->mightContain('first'));
    echo "SBFfault,$driver,oversized,PASS\n";

    return;
}
$s->verify($n);
ensureScaled($f->mightContain('first') && count($f->scalableStatistics()->layers) === 1);
if ($job === 'recover') {
    $f->add('second');
    ensureScaled($f->mightContain('first') && $f->mightContain('second') && count($f->scalableStatistics()->layers) === 2);
}
echo "SBFfault,$driver,$job,PASS\n";
