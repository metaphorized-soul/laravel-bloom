<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\IndeterminateMutation;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;

require __DIR__.'/../Counting/checks.php';

final class CutConnection extends PDO
{
    public ?Closure $cut = null;

    public function commit(): bool
    {
        if ($this->cut === null) {
            return parent::commit();
        }
        $callback = $this->cut;
        $this->cut = null;
        $callback(false);
        $ok = parent::commit();
        $callback(true);

        return $ok;
    }
}

$server = $argv[1];
$pg = $server === 'postgres';
$dsn = ($pg ? 'pgsql' : 'mysql').":host=$server;dbname=".getenv('BLOOM_TEST_USER');
expectCount(getenv('BLOOM_AUDIT_DISPOSABLE') === 'yes' && in_array($server, ['mysql', 'mariadb', 'postgres'], true) && $dsn === getenv('BLOOM_TEST_DSN'));
$connect = fn () => new CutConnection($dsn, getenv('BLOOM_TEST_USER'), getenv('BLOOM_TEST_PASSWORD'));
$observer = $connect();
$p = 'audit'.bin2hex(random_bytes(6)).'_';
$o = new DatabaseStoreOptions('audit', $p, transactionAttempts: 1);
DatabaseSchema::install($observer, $o);
$name = new FilterName('test');
$make = fn () => new DatabaseStore($connect(), $o);
foreach ([false, true] as $after) {
    $victim = $connect();
    $id = (int) $victim->query($pg ? 'SELECT pg_backend_pid()' : 'SELECT CONNECTION_ID()')->fetchColumn();
    expectCount($id > 0);
    $store = new DatabaseStore($victim, $o);
    $f = $store->createCounting($name, new CountingFilterOptions(['capacity' => 1000]));
    $token = $f->operationId();
    $victim->cut = function ($committed) use ($after, $observer, $pg, $id, $victim) {
        if ($committed !== $after) {
            return;
        }
        if ($pg) {
            expectCount((bool) $observer->query("SELECT pg_terminate_backend($id, 5000)")->fetchColumn());
        } else {
            $observer->exec("KILL CONNECTION $id");
        }
        $victim->query('SELECT 1');
        throw new LogicException('Connection survived');
    };
    refused(IndeterminateMutation::class, fn () => $f->addOnce(123, $token));
    $fresh = $make()->open($name);
    expectCount($fresh->persistence()['revision'] === (int) $after);
    $fresh->addOnce(123, $token);
    $fresh->addOnce(123, $token);
    expectCount($fresh->countingStatistics()->occurrences === 1 && $fresh->mightContain(123));
    $make()->verify($name);
    $make()->delete($name);
    echo "AUDIT connection $server committed=".(int) $after." replay=1 PASS\n";
}
$observer->beginTransaction();
$observer->exec("UPDATE {$p}guard SET token=1-token WHERE id=1");
try {
    $other = $connect();
    $other->exec($pg ? "SET lock_timeout='250ms'" : 'SET SESSION innodb_lock_wait_timeout=1');
    $candidate = new DatabaseStore($other, $o);
    refused(StorageFailure::class, fn () => $candidate->createCounting($name, new CountingFilterOptions(['capacity' => 1000])));
    expectCount(! $other->inTransaction());
} finally {
    $observer->rollBack();
}
expectCount(! $make()->exists($name));
echo "AUDIT lock timeout $server PASS\n";
foreach (['pages', 'filters', 'guard'] as $suffix) {
    $observer->exec("DROP TABLE $p$suffix");
}
