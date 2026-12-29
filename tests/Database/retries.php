<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;

// Included by engine.php. Exercise real transactions with controlled failures.
final class FaultPDO extends PDO
{
    public string $fault = '';

    public int $rollbacks = 0;

    public int $writes = 0;

    public int $failures = 0;

    public string $state = '';

    public int $native = 0;

    public function commit(): bool
    {
        $ok = parent::commit();
        if ($this->fault === 'commit' && $this->writes > 0) {
            $e = new PDOException('After real commit');
            $e->errorInfo = [$this->state, $this->native];
            throw $e;
        }

        return $ok;
    }

    public function inTransaction(): bool
    {
        if ($this->fault === 'inspect' || ($this->fault === 'cleanup' && parent::inTransaction())) {
            throw new RuntimeException('State unavailable');
        }

        return parent::inTransaction();
    }

    public function rollBack(): bool
    {
        $this->rollbacks++;

        return match ($this->fault) {
            'rollbackFalse' => false,
            'rollbackThrow' => throw new RuntimeException('Rollback unavailable'),
            default => parent::rollBack()
        };
    }
}

final class FaultStatement extends PDOStatement
{
    protected function __construct(private FaultPDO $db) {}

    public function execute(?array $params = null): bool
    {
        $ok = parent::execute($params);
        $db = $this->db;
        if (str_contains($this->queryString, 'filters SET')) {
            $db->writes++;
            if ($db->failures > 0) {
                $db->failures--;
                if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' && in_array($db->state, ['40001', '40P01'], true)) {
                    // Force the engine into a real aborted transaction using a test SQLSTATE.
                    $db->exec("DO \$\$ BEGIN RAISE EXCEPTION USING ERRCODE = '{$db->state}'; END \$\$");
                }
                $e = new class($db->state) extends PDOException
                {
                    public function __construct(string $state)
                    {
                        parent::__construct('Injected failure');
                        $this->code = $state;
                    }
                };
                $e->errorInfo = [$db->state, $db->native];
                throw $e;
            }
        }

        return $ok;
    }
}
$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
$cases = match ($driver) {
    'mysql' => [['HY000', 1205], ['40001', 1213]],
    'pgsql' => [['40001', 0], ['40P01', 0]],
    'sqlite' => [['HY000', 5], ['HY000', 6]]
};
$make = function () use ($dsn) {
    $pdo = new FaultPDO($dsn, getenv('BLOOM_TEST_USER') ?: null, getenv('BLOOM_TEST_PASSWORD') ?: null);
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [FaultStatement::class, [$pdo]]);

    return $pdo;
};
$verify = function () use ($connect, $o, $n, $p) {
    $fresh = $connect();
    $store = new DatabaseStore($fresh, $o);
    $store->verify($n);
    $id = $o->key($n->value);
    $image = '';
    foreach ($fresh->query("SELECT payload FROM {$p}pages WHERE filter_id='$id' ORDER BY page_no") as $row) {
        $image .= is_resource($row[0]) ? stream_get_contents($row[0]) : $row[0];
    }

    return [$image, $store->open($n)->statistics(), $fresh->query("SELECT descriptor FROM {$p}filters WHERE filter_id='$id'")->fetchColumn()];
};
foreach ([...$cases, ['ZZ999', 999]] as [$state,$code]) {
    foreach ($state === 'ZZ999' ? [1] : [1, 3] as $count) {
        $pdo = $make();
        $pdo->state = $state;
        $pdo->native = $code;
        $pdo->failures = $count;
        $handle = (new DatabaseStore($pdo, $o))->open($n);
        $before = $verify();
        $calls = 0;
        $value = random_int(1, PHP_INT_MAX);
        $input = (function () use (&$calls, $value) {
            $calls++;
            yield $value;
        })();
        $success = $count === 1 && $state !== 'ZZ999';
        try {
            check(count($handle->addMany($input)) === 1 && $success);
        } catch (StorageFailure $e) {
            check(! $success && $e->getPrevious()?->getCode() === $state);
        }
        check($calls === 1 && $pdo->rollbacks === $count && $pdo->writes === $count + (int) $success && ! $pdo->inTransaction());
        $after = $verify();
        if (! $success) {
            check($before == $after);
        }
        $pdo->failures = 0;
        $handle->add($value);
        $again = $verify();
        check($handle->mightContain($value) && $again[1] == $handle->statistics());
        if ($success) {
            check($again[0] === $after[0]);
        }
    }
}
$pdo = $make();
[$pdo->state,$pdo->native] = $cases[0];
$handle = (new DatabaseStore($pdo, $o))->open($n);
$pdo->fault = 'commit';
rejects(StorageFailure::class, fn () => $handle->add('reported-late'));
check($pdo->writes === 1 && $pdo->rollbacks === 0 && ! $pdo->inTransaction());
$after = $verify();
$other = (new DatabaseStore($connect(), $o))->open($n);
check($other->mightContain('reported-late'));
$other->add('reported-late');
check($verify()[0] === $after[0]);

foreach (['inspect', 'cleanup', 'rollbackFalse', 'rollbackThrow'] as $fault) {
    $pdo = $make();
    $handle = (new DatabaseStore($pdo, $o))->open($n);
    $before = $verify();
    $pdo->fault = $fault;
    $pdo->failures = 1;
    rejects(StorageFailure::class, fn () => $handle->add('uncertain'));
    $pdo->fault = '';
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    rejects(StorageFailure::class, fn () => $handle->info());
    check($before == $verify());
    (new DatabaseStore($connect(), $o))->open($n)->add('recovered');
    $verify();
}
if ($driver === 'mysql') {
    $held = $connect();
    $held->beginTransaction();
    $held->exec("UPDATE {$p}guard SET token=1-token");
    $pdo = $make();
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
    $store = new DatabaseStore($pdo, $o);
    try {
        $store->create(new FilterName('timeout'));
        throw new RuntimeException('Expected lock timeout');
    } catch (StorageFailure $e) {
        check($e->getPrevious()->errorInfo[1] === 1205 && $pdo->rollbacks === 3);
    } finally {
        $held->rollBack();
    }
    $store->verify($n);
    echo "real InnoDB timeout x3 OK\n";
}
echo "injected retries, exhaustion, rollback, refusal OK\n";
