<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedStorageFormat;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$db = new PDO('sqlite::memory:');
$encoding = $argv[1] ?? 'UTF-8';
if (! in_array($encoding, ['UTF-8', 'UTF-16le', 'UTF-16be'], true)) {
    throw new InvalidArgumentException;
}
$db->exec("PRAGMA encoding='$encoding'");
DatabaseSchema::install($db);
if ($db->query('PRAGMA encoding')->fetchColumn() !== $encoding) {
    throw new RuntimeException('Wrong encoding');
}
$s = new DatabaseStore($db);
$n = new FilterName('bounded');
$f = $s->create($n, new FilterOptions(['capacity' => 10000]));
$f->addMany(["\0", "x\0y", "\xff"]);
$s->verify($n);
if ((int) $db->query('SELECT max(length(payload)) FROM bloom_pages')->fetchColumn() !== 4096 || ! $f->mightContain("\xff")) {
    throw new RuntimeException('Expected valid full and partial pages');
}
$large = 'CAST(zeroblob(16777216) AS TEXT)';
$count = 0;
function damaged(string $set, callable $action): void
{
    global $db,$count;
    // Save only valid rows in a separate database snapshot using SQL.
    $table = explode(' ', $set)[0];
    $db->exec("CREATE TEMP TABLE backup AS SELECT * FROM bloom_$table");
    $db->exec("UPDATE bloom_$set");
    try {
        $action();
        throw new RuntimeException("Accepted $set");
    } catch (CorruptFilter|UnsupportedStorageFormat) {
        if ($db->inTransaction()) {
            throw new RuntimeException('Leaked transaction');
        }
        $count++;
    }
    $db->exec("DELETE FROM bloom_$table; INSERT INTO bloom_$table SELECT * FROM backup; DROP TABLE backup");
}
$db->exec('PRAGMA foreign_keys=OFF');
foreach ([$large, "'abc'||char(0)||$large", 'hex(zeroblob(8388608))', "replace(hex(zeroblob(2097152)),'0','界')", 'zeroblob(16777216)', '42', '0.5', "x'01'", "x''", 'CAST(payload AS TEXT)'] as $bad) {
    damaged("pages SET payload=$bad", fn () => $f->mightContain('missing'));
}
foreach (['filters SET descriptor', 'filters SET checksum', 'filters SET scope_id', 'pages SET checksum', 'guard SET version_tag', 'guard SET token'] as $field) {
    foreach ([$large, 'zeroblob(16777216)'] as $value) {
        damaged("$field=$value", fn () => $f->mightContain('missing'));
    }
}
foreach (['descriptor', 'checksum', 'filter_id'] as $column) {
    damaged("filters SET $column=$large", fn () => $s->names());
    damaged("filters SET $column=CAST($column AS BLOB)", fn () => $s->names());
}
damaged("pages SET page_no=$large WHERE page_no=0", fn () => $s->verify($n));
damaged('pages SET checksum=CAST(checksum AS BLOB)', fn () => $s->verify($n));
$s->verify($n);
$limit = $encoding === 'UTF-8' ? 128 : 64;
$before = $db->query('SELECT descriptor FROM bloom_filters')->fetchColumn();
$token = $db->query('SELECT token FROM bloom_guard')->fetchColumn();
foreach (['filters', 'pages'] as $table) {
    foreach (["substr(checksum,1,63)||'Z'", 'substr(checksum,1,63)', "checksum||'a'", 'checksum||char(0)', 'char(0)||checksum', 'substr(checksum,1,63)||char(233)', "printf('%0{$limit}d',0)", "printf('%0{$limit}d',0)||'a'"] as $bad) {
        damaged("$table SET checksum=$bad", fn () => $f->add('blocked'));
    }
}
damaged('filters SET descriptor=descriptor||char(0)', fn () => $f->mightContain('missing'));
damaged('guard SET version_tag=version_tag||char(0)', fn () => $f->mightContain('missing'));
if ($before !== $db->query('SELECT descriptor FROM bloom_filters')->fetchColumn() || $token !== $db->query('SELECT token FROM bloom_guard')->fetchColumn()) {
    throw new RuntimeException('Corruption committed a write');
}
$s->verify($n);
echo "$encoding $count corruptions rejected, peak PHP bytes ".memory_get_peak_usage()."\n";
