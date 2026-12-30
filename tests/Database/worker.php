<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Exceptions\BloomException;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;

require dirname(__DIR__, 2).'/vendor/autoload.php';
[$script,$root,$prefix,$job,$id] = $argv;
function gate(string $phase): void
{
    global $root,$id;
    touch("$root/$phase$id");
    $start = hrtime(true);
    while (! file_exists("$root/go$phase")) {
        if (hrtime(true) - $start > 20000000000) {
            throw new RuntimeException("timeout $phase");
        }
        usleep(2000);
    }
}
function ensure(bool $ok): void
{
    if (! $ok) {
        throw new RuntimeException('Database worker assertion failed');
    }
}

final class WorkerStatement extends PDOStatement
{
    protected function __construct() {}

    public function execute(?array $params = null): bool
    {
        global $fault;
        if (str_contains($this->queryString, 'guard SET')) {
            $GLOBALS['writing'] = true;
        }
        $result = parent::execute($params);
        if ($fault === 'guard' && str_contains($this->queryString, 'guard SET')) {
            throw new StorageFailure('After guard');
        }
        if ($fault === 'page' && str_contains($this->queryString, 'pages SET')) {
            gate('kill');
        }
        if ($fault === 'abortPage' && str_contains($this->queryString, 'pages SET')) {
            throw new StorageFailure('After page write');
        }
        if ($fault === 'abortMeta' && str_contains($this->queryString, 'filters SET')) {
            throw new StorageFailure('After metadata');
        }
        if ($fault === 'abortSelect' && str_contains($this->queryString, 'FROM') && str_contains($this->queryString, 'filters WHERE')) {
            throw new StorageFailure('After select');
        }

        return $result;
    }
}
final class WorkerConnection extends PDO
{
    public int $starts = 0;

    public function beginTransaction(): bool
    {
        global $fault;
        $this->starts++;
        if ($fault === 'start') {
            throw new StorageFailure('Before start');
        }

        $started = parent::beginTransaction();
        if ($fault === 'startThrow') {
            throw new RuntimeException('Failure after successful begin');
        }

        return $fault === 'startFalse' ? false : $started;
    }

    public function commit(): bool
    {
        global $fault;
        if (empty($GLOBALS['writing'])) {
            return parent::commit();
        }
        if ($fault === 'before') {
            gate('kill');
        }
        if ($fault === 'abort') {
            throw new StorageFailure('Before commit');
        }
        $ok = parent::commit();
        if ($fault === 'after') {
            gate('kill');
        }
        if ($fault === 'throw') {
            throw new StorageFailure('After real commit');
        }

        return $ok;
    }
}
$fault = '';
$db = new WorkerConnection(getenv('BLOOM_TEST_DSN') ?: "sqlite:$root/test.sqlite", getenv('BLOOM_TEST_USER') ?: null, getenv('BLOOM_TEST_PASSWORD') ?: null);
$db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [WorkerStatement::class]);
$sqlite = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
if ($sqlite) {
    $db->exec('PRAGMA busy_timeout='.($job === 'timeout' ? 5 : 3000));
}
$options = new DatabaseStoreOptions('test', $prefix, maxFilters: $job === 'limit' ? 1 : 10);
$s = new DatabaseStore($db, $options);
$n = new FilterName('users');
$cfg = new FilterOptions(['capacity' => 30000 + ($job === 'mixed' ? $id % 2 : 0)]);
$seed = range(2000, 2049);
$new = range(3000, 3049);
$more = range(4000, 4009);
$started = hrtime(true);
$diagnose = static function (BloomException $e) use ($job, $id, $db, $started, $sqlite): void {
    $previous = $e->getPrevious();
    $detail = $previous instanceof PDOException ? $previous->errorInfo : null;
    fwrite(STDERR, json_encode(['worker' => (int) $id, 'operation' => $job, 'exception' => $e::class, 'previous' => $previous ? $previous::class : null, 'state' => $detail[0] ?? null, 'driver_code' => $detail[1] ?? null, 'elapsed_ms' => (hrtime(true) - $started) / 1e6, 'starts' => $db->starts, 'transaction' => $db->inTransaction(), 'busy_ms' => $sqlite ? ($job === 'timeout' ? 5 : 3000) : null], JSON_THROW_ON_ERROR).PHP_EOL);
};
try {
    gate('ready');
    if ($job === 'install') {
        DatabaseSchema::install($db, $options);
    } elseif ($job === 'create') {
        $s->create($n, $cfg);
    } elseif ($job === 'limit') {
        $s->create(new FilterName("name$id"), $cfg);
    } elseif ($job === 'compatible' || $job === 'mixed') {
        $s->getOrCreate($n, $cfg)->add((int) $id);
    } elseif ($job === 'update') {
        $s->open($n)->addMany($new);
    } elseif ($job === 'seed') {
        $s->getOrCreate($n, $cfg)->addMany($seed);
    } elseif ($job === 'extra') {
        $s->getOrCreate($n, $cfg)->addMany($more);
    } elseif ($job === 'writer' || $job === 'duplicate') {
        $f = $s->open($n);
        for ($i = 0; $i < 8; $i++) {
            $lo = $id * 400 + $i * 50;
            $f->addMany($job === 'duplicate' ? $seed : [...range($lo, $lo + 49), 2000]);
            if ($job === 'writer') {
                touch("$root/ack$lo");
            }
        }
    } elseif ($job === 'reader') {
        $f = $s->open($n);
        $start = hrtime(true);
        for ($i = 0; $i < 1600; $i += 50) {
            while (! file_exists("$root/ack$i")) {
                ensure(hrtime(true) - $start < 18000000000);
                ensure($f->mightContain(2000));
                usleep(3000);
            }
            ensure(! in_array(false, $f->mightContainMany(range($i, $i + 49)), true));
        }
    } elseif ($job === 'race') {
        $s->rebuild($n, (function () use ($new) {
            gate('held');
            yield from $new;
        })());
    } elseif ($job === 'watch') {
        $f = $s->open($n);
        gate('held');
        try {
            $f->add(99);
            ensure(false);
        } catch (StaleFilterHandle) {
        }
    } elseif ($job === 'clear') {
        $s->clear($n);
    } elseif ($job === 'recreate') {
        $s->delete($n);
        $s->create($n, $cfg);
    } elseif (str_starts_with($job, 'bench')) {
        if ($job === 'benchSeparate') {
            $s = new DatabaseStore($db, new DatabaseStoreOptions('test', $prefix.'s'.$id.'_'));
        }
        $target = $job === 'benchDifferent' ? new FilterName('users'.$id) : $n;
        $handle = $s->open($target);
        gate('timed');
        $start = hrtime(true);
        for ($i = 0; $i < 50; $i++) {
            $handle->add($id * 50 + $i);
        }
        file_put_contents("$root/ms$id", (string) ((hrtime(true) - $start) / 1e6));
    } elseif ($job === 'verifyDifferent') {
        for ($i = 0; $i < 4; $i++) {
            $target = new FilterName('users'.$i);
            $s->verify($target);
            ensure(! in_array(false, $s->open($target)->mightContainMany(range($i * 50, $i * 50 + 49)), true));
        }
    } elseif ($job === 'prepareBench') {
        $s->create($n, $cfg);
        for ($i = 0; $i < 4; $i++) {
            $s->create(new FilterName('users'.$i), $cfg);
            $own = new DatabaseStoreOptions('test', $prefix.'s'.$i.'_');
            DatabaseSchema::install($db, $own);
            (new DatabaseStore($db, $own))->create($n, $cfg);
        }
    } elseif ($job === 'hold') {
        $db->beginTransaction();
        $db->exec("UPDATE {$prefix}guard SET token=1-token");
        gate('held');
        $db->rollBack();
    } elseif ($job === 'timeout') {
        try {
            $s->create(new FilterName('other'), $cfg);
            ensure(false);
        } catch (StorageFailure $error) {
            $diagnose($error);
            ensure(! $db->inTransaction() && $db->starts === 3);
            gate('retry');
            $s->open($n)->add(2000);
        }
    } elseif (str_starts_with($job, 'check')) {
        $state = explode('_', $job)[1];
        if ($state === 'absent') {
            ensure(! $s->exists($n));
        } else {
            $values = match ($state) {
                'old' => $seed,'new' => $new,'both' => [...$seed, ...$new],'empty' => [],'compatible' => range(0, 3),'union' => [...$seed, ...range(0, 1599)]
            };
            if (str_ends_with($job, '_extra')) {
                array_push($values, ...$more);
            }
            $f = $s->open($n);
            $s->verify($n);
            ensure(! in_array(false, $f->mightContainMany($values), true));
            $ref = StandardBloomFilter::create($n, $cfg);
            $ref->addMany($values);
            $image = '';
            foreach ($db->query("SELECT payload FROM {$prefix}pages ORDER BY page_no") as $row) {
                $image .= is_resource($row[0]) ? stream_get_contents($row[0]) : $row[0];
            }
            ensure($image === $ref->snapshot() && $ref->statistics() == $f->statistics());
        }
    } else {
        [$op,$failure] = explode('_', $job);
        if ($op === 'add') {
            $f = $s->open($n);
        }
        $fault = $failure;
        try {
            match ($op) {
                'add' => $f->addMany($new),'clear' => $s->clear($n),'delete' => $s->delete($n),'rebuild' => $s->rebuild($n, $new),'create' => $s->create($n, $cfg)
            };
            ensure(false);
        } catch (StorageFailure $failure) {
            $fault = '';
            ensure(! $db->inTransaction());
            $s->names();
        }
    }
    echo 'ok';
} catch (BloomException $e) {
    if (str_starts_with($job, 'bench')) {
        $diagnose($e);
    }
    echo (new ReflectionClass($e))->getShortName();
}
