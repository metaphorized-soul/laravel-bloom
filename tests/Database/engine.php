<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;
use SunnyNath\Bloom\Tests\Contract\GenerationCases;

require dirname(__DIR__, 2).'/vendor/autoload.php';
function check(bool $value): void
{
    if (! $value) {
        throw new RuntimeException('Engine check failed');
    }
}
function rejects(string $class, callable $fn): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return;
        }throw $e;
    }
    throw new RuntimeException('Expected '.$class);
}
if (! is_dir(dirname(__DIR__, 2).'/.build')) {
    mkdir(dirname(__DIR__, 2).'/.build', 0700, true);
}
$dsn = getenv('BLOOM_TEST_DSN') ?: 'sqlite:'.dirname(__DIR__, 2).'/.build/test'.bin2hex(random_bytes(6)).'.sqlite';
$connect = fn () => new PDO($dsn, getenv('BLOOM_TEST_USER') ?: null, getenv('BLOOM_TEST_PASSWORD') ?: null);
$db = $connect();
echo PHP_VERSION.' '.$db->getAttribute(PDO::ATTR_DRIVER_NAME).' '.$db->getAttribute(PDO::ATTR_SERVER_VERSION).PHP_EOL;
$p = 'b'.bin2hex(random_bytes(6)).'_';
$o = new DatabaseStoreOptions('App', $p);
DatabaseSchema::install($db, $o);
rejects(StorageFailure::class, fn () => DatabaseSchema::install($db, $o));
$s = new DatabaseStore($db, $o);
require_once __DIR__.'/../Contract/GenerationCases.php';
GenerationCases::run($s, new DatabaseStore($connect(), $o));
echo "Conditional lifecycle OK\n";
$n = new FilterName('Users');
$f = $s->create($n);
$values = [1, '1', PHP_INT_MAX, PHP_INT_MIN, '', "\x00\xff", '🌱', 1, ...range(10, 509)];
$reference = StandardBloomFilter::create($n);
check($reference->addMany($values) === $f->addMany($values));
check($f->statistics() == $reference->statistics());
$other = new DatabaseStore($connect(), $o);
check($other->open($n)->checkMany($values) === $reference->checkMany($values));
$data = '';
foreach ($db->query("SELECT payload FROM {$p}pages ORDER BY page_no") as $row) {
    $data .= is_resource($row[0]) ? stream_get_contents($row[0]) : $row[0];
}
check($data === $reference->snapshot());
foreach (['users', '1', '01', '0'] as $key) {
    $s->create(new FilterName($key));
}
check(array_map(fn ($v) => $v->value, $s->names()) === ['0', '01', '1', 'Users', 'users']);
check(! (new DatabaseStore($db, new DatabaseStoreOptions('app', $p)))->exists($n));
rejects(InvalidArgumentException::class, fn () => $f->add(false));
$db->beginTransaction();
rejects(StorageFailure::class, fn () => $f->add(99));
check($db->inTransaction());
$db->rollBack();
rejects(LifecycleConflict::class, fn () => $s->rebuild($n, (function () use ($f) {
    yield 5;
    $f->add(1);
})()));
rejects(DomainException::class, fn () => $s->rebuild($n, (function () {
    yield 5;
    throw new DomainException;
})()));
check($f->mightContain(1));
$s->rebuild($n, ['replaced']);
rejects(StaleFilterHandle::class, fn () => $f->add(1));
$f = $s->open($n);
check($f->mightContain('replaced'));
$s->clear($n);
rejects(StaleFilterHandle::class, fn () => $f->check(1));
$f = $s->open($n);
$s->delete($n);
$s->create($n);
rejects(StaleFilterHandle::class, fn () => $f->add(1));
$s->verify($n);
require __DIR__.'/retries.php';
if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
    $db->exec("ALTER TABLE {$p}guard ENGINE=MyISAM");
    rejects(StorageFailure::class, fn () => $s->open($n));
}
echo "engine OK\n";
