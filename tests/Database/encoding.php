<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Exceptions\FilterAlreadyExists;
use SunnyNath\Bloom\Core\Exceptions\IncompatibleConfiguration;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;

require dirname(__DIR__, 2).'/vendor/autoload.php';
require __DIR__.'/measurement.php';

function expectTrue(bool $ok): void
{
    if (! $ok) {
        throw new RuntimeException('Encoding regression');
    }
}
function expectFailure(string $type, callable $work): void
{
    try {
        $work();
    } catch (Throwable $e) {
        if ($e instanceof $type) {
            return;
        }
        throw $e;
    }
    throw new RuntimeException("Missing $type");
}
function legacy(string $dsn, string $encoding, array $record): void
{
    [$body,$digest,$id,$scope,$hex,$page] = $record;
    $db = new PDO($dsn);
    $db->exec("PRAGMA encoding='$encoding'");
    DatabaseSchema::install($db);
    $db->prepare('INSERT INTO bloom_filters (descriptor,checksum,filter_id,scope_id) VALUES (?,?,?,?)')->execute([$body, $digest, $id, $scope]);
    $stmt = $db->prepare('INSERT INTO bloom_pages (filter_id,page_no,payload,checksum) VALUES (?,0,?,?)');
    $stmt->bindValue(1, $id);
    $stmt->bindValue(2, hex2bin($hex), PDO::PARAM_LOB);
    $stmt->bindValue(3, $page);
    $stmt->execute();
    unset($stmt,$db);
    $db = new PDO($dsn);
    expectTrue($db->query('PRAGMA encoding')->fetchColumn() === $encoding);
    $store = new DatabaseStore($db);
    $name = new FilterName('diagnostic');
    $capacity = (int) explode('|', $body)[5];
    $options = new FilterOptions(['capacity' => $capacity]);
    $values = range(0, $capacity - 1);
    $ref = StandardBloomFilter::create($name, $options);
    $ref->addMany($values);
    $filter = $store->open($name);
    $store->verify($name);
    expectTrue($filter->info()->options == $options && $filter->statistics() == $ref->statistics());
    expectTrue($ref->snapshot() === hex2bin($hex) && $filter->mightContainMany($values) === array_fill(0, $capacity, true));
    expectTrue($store->getOrCreate($name, $options)->add('next') === $ref->add('next'));
    unset($filter,$store,$db);
    $db = new PDO($dsn);
    $store = new DatabaseStore($db);
    $store->verify($name);
    expectTrue($store->open($name)->mightContain('next') && $store->open($name)->statistics() == $ref->statistics());
    expectTrue($db->query('SELECT payload FROM bloom_pages')->fetchColumn() === $ref->snapshot());
}
function exercise(string $dsn, string $encoding): string
{
    global $rows;
    $rows = [];
    $db = new PDO($dsn);
    $db->exec("PRAGMA encoding='$encoding'");
    $cfg = new DatabaseStoreOptions('App', 'custom_');
    DatabaseSchema::install($db, $cfg);
    $name = new FilterName('Users');
    $s = new DatabaseStore($db, $cfg);
    $f = $s->create($name);
    $ref = StandardBloomFilter::create($name, new FilterOptions);
    $values = ['', PHP_INT_MIN, PHP_INT_MAX, '0', 0, "\0embedded\0", "\xff\x80", '🌱', ...range(1, 100)];
    expectTrue($f->add(0) === $ref->add(0) && $f->add(0) === $ref->add(0));
    expectTrue($f->addMany($values) === $ref->addMany($values));
    unset($f,$s,$db);
    $db = new MeasuredPDO($dsn);
    expectTrue($db->query('PRAGMA encoding')->fetchColumn() === $encoding);
    $s = new DatabaseStore($db, $cfg);
    $f = bench('open', fn () => $s->open($name));
    bench('warm', fn () => $f->mightContain(0));
    expectTrue(bench('batch', fn () => $f->checkMany($values)) === $ref->checkMany($values));
    bench('verify', fn () => $s->verify($name));
    expectTrue($f->statistics() == $ref->statistics());
    $pages = $db->query('SELECT payload FROM custom_pages ORDER BY page_no')->fetchAll(PDO::FETCH_COLUMN);
    expectTrue(strlen($pages[0]) === 4096 && strlen(end($pages)) < 4096 && implode('', $pages) === $ref->snapshot());
    expectTrue(bench('add', fn () => $f->add('new')) === $ref->add('new'));
    expectTrue($db->query('SELECT count(*) FROM custom_pages')->fetchColumn() == count($pages));
    expectTrue($s->getOrCreate($name)->info()->options == new FilterOptions);
    expectFailure(FilterAlreadyExists::class, fn () => $s->create($name));
    expectFailure(IncompatibleConfiguration::class, fn () => $s->getOrCreate($name, new FilterOptions(['capacity' => 42])));
    $s->create(new FilterName('users'));
    $other = new DatabaseStore($db, new DatabaseStoreOptions('app', 'custom_'));
    expectTrue(! $other->exists($name));
    $other->create($name);
    expectTrue($s->names() == [$name, new FilterName('users')]);
    $s->clear($name);
    expectFailure(StaleFilterHandle::class, fn () => $f->add(1));
    $f = $s->open($name);
    expectTrue(! $f->mightContain(0));
    $s->rebuild($name, $values);
    expectFailure(StaleFilterHandle::class, fn () => $f->info());
    $f = $s->open($name);
    expectTrue(! in_array(false, $f->mightContainMany($values), true));
    $s->delete($name);
    expectTrue(! $s->exists($name));
    $s->create($name);
    expectFailure(StaleFilterHandle::class, fn () => $f->mightContain(1));
    foreach ($rows as $op => $samples) {
        [$ms,$sql,$tx,$reads,$writes] = $samples[0];
        printf("%s %s %.4f ms SQL %d read %d write %d\n", $encoding, $op, $ms, $sql, $reads, $writes);
    }
    expectTrue($rows['open'][0][1] === 3 && $rows['warm'][0][1] === 4 && $rows['warm'][0][3] < count($pages));

    return implode('', $pages);
}
$fixtures = json_decode(file_get_contents(__DIR__.'/vectors.json'), true, flags: JSON_THROW_ON_ERROR);
$root = dirname(__DIR__, 2).'/.build';
if (! is_dir($root)) {
    mkdir($root, 0700, true);
}
$first = null;
foreach (['UTF-8', 'UTF-16le', 'UTF-16be'] as $encoding) {
    foreach ([...$fixtures, null] as $fixture) {
        $path = tempnam($root, 'bloom') ?: throw new RuntimeException('Temporary file unavailable');
        try {
            if ($fixture !== null) {
                legacy('sqlite:'.$path, $encoding, $fixture);
            } else {
                $image = exercise('sqlite:'.$path, $encoding);
                $first ??= $image;
                expectTrue($first === $image);
                echo "$encoding 3 fixtures OK, ".strlen($image).' bytes '.hash('sha256', $image)."\n";
            }
        } finally {
            unlink($path);
        }
    }
}
