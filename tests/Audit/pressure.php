<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions as E;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;

require __DIR__.'/../Counting/checks.php';
function reason(Throwable $error): string
{
    if ($error instanceof E\IndeterminateMutation) {
        return $error->getPrevious() ? reason($error->getPrevious()) : ($error->reason === 'unknown' ? 'indeterminate' : $error->reason);
    }
    if ($error instanceof E\StorageFailure) {
        for ($cause = $error; $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof PDOException && str_starts_with((string) $cause->getCode(), '08')) {
                return 'connection';
            }
        }

        return 'storage';
    }

    return match (true) {
        $error instanceof E\StaleFilterHandle => 'stale',
        $error instanceof E\LifecycleConflict => 'conflict',
        default => 'unexpected',
    };
}
set_exception_handler(static function (Throwable $e) {
    fwrite(STDERR, json_encode(['exception' => $e::class, 'previous' => $e->getPrevious() ? $e->getPrevious()::class : null, 'code' => $e->getCode(), 'reason' => reason($e), 'line' => $e->getLine()])."\n");
    exit(1);
});
[, $root,$role,$rate,$delay,$driver] = $argv;
if ($driver === 'file') {
    $s = new FileStore(new FileStoreOptions($root));
} else {
    $o = new DatabaseStoreOptions('pressure', 'pressure_');
    if ($driver === 'postgres') {
        expectCount(getenv('BLOOM_AUDIT_DISPOSABLE') === 'yes');
        $db = new PDO('pgsql:host=postgres;dbname='.getenv('BLOOM_TEST_USER'), getenv('BLOOM_TEST_USER'), getenv('BLOOM_TEST_PASSWORD'));
    } else {
        $db = new PDO("sqlite:$root/queue.db");
        $db->exec('PRAGMA busy_timeout=3000');
    }
    if ($role === 'boundary' || ($role === 'consumer' && $driver !== 'postgres')) {
        DatabaseSchema::install($db, $o);
    }
    $s = new DatabaseStore($db, $o);
}
$n = new FilterName('pressure');
if ($role === 'boundary') {
    $f = $s->createCounting($n, new CountingFilterOptions(['capacity' => 1000]));
    $id = $f->operationId();
    if (isset($db)) {
        $db->beginTransaction();
        try {
            $f->addOnce(1, $id);
            throw new LogicException;
        } catch (E\IndeterminateMutation $e) {
            expectCount(reason($e) === 'storage' && $e->operation === $id);
            echo "$driver injected busy connection storage\n";
        } finally {
            $db->rollBack();
        }
        expectCount($f->persistence()['revision'] === 0);
    }
    $f->addOnce(1, $id);
    $injected = new E\IndeterminateMutation($id, new E\StorageFailure);
    expectCount(reason($injected) === 'storage' && reason(new E\IndeterminateMutation($id)) === 'indeterminate');
    foreach (['future' => fn () => $f->addOnce(1, explode('-', $id)[0].'-99-'.bin2hex(random_bytes(16))), 'conflict' => fn () => $f->addOnce(2, $id), 'stale' => fn () => $f->addOnce(1, bin2hex(random_bytes(16)).substr($id, 32))] as $expected => $call) {
        try {
            $call();
            throw new LogicException;
        } catch (Throwable $e) {
            expectCount(reason($e) === $expected);
            echo "$driver $expected rejected\n";
        }
    }
    for ($i = 1; $i <= 33; $i++) {
        $f->add($i + 1);
        if ($i >= 31) {
            $before = $f->persistence();
            try {
                $f->addOnce(1, $id);
                $result = 'replay';
            } catch (E\IndeterminateMutation $error) {
                $result = reason($error);
            }
            expectCount($result === ($i === 31 ? 'replay' : 'expired') && $before === $f->persistence() && $f->countingStatistics()->occurrences === $i + 1);
            $s->verify($n);
            echo "$driver $i $result unchanged\n";
        }
    }
    $s->delete($n);

    return;
}
if ($role === 'consumer') {
    $f = $s->createCounting($n, new CountingFilterOptions(['capacity' => 1000]));
    $f->add(1);
    $f->add(1);
    $remove = $f->operationId();
    $f->removeKnownPresentOnce(1, $remove);
    $add = $f->operationId();
    $f->addOnce(2, $add);
    $pending = $f->operationId();
    $start = hrtime(true);
    echo "ready\n";
    flush();
    expectCount(trim(fgets(STDIN)) === 'go');
    $start = hrtime(true);
    usleep((int) $delay * 1000);
    $actual = (hrtime(true) - $start) / 1e6;
    $before = $f->persistence()['revision'];
    $out = [];
    foreach ([fn () => $f->addOnce(2, $add), fn () => $f->removeKnownPresentOnce(1, $remove), fn () => $f->addOnce(3, $pending)] as $call) {
        $v = $f->persistence();
        expectCount($v['oldest_eligible_issue'] === max(0, $v['revision'] - 31));
        try {
            $call();
            $out[] = count($out) === 2 ? 'new' : 'replay';
        } catch (E\IndeterminateMutation $e) {
            if (reason($e) !== 'expired') {
                throw $e;
            }
            $out[] = 'expired';
        }
    }
    echo json_encode([$rate, $delay, $before, $out, $actual, (hrtime(true) - $start) / 1e6])."\n";

    return;
}
$f = $s->open($n);
if ($role === 'verify') {
    $s->verify($n);
    $extra = (int) $delay;
    expectCount($f->countingStatistics()->occurrences === 2 + 64 + $extra && $f->persistence()['revision'] === 4 + 64 + $extra);
    foreach ([1, 2, ...range(100, 131), ...range(200, 231)] as $v) {
        expectCount($f->mightContain($v));
    }

    $s->delete($n);

    return;
}
echo "ready\n";
flush();
expectCount(trim(fgets(STDIN)) === 'go');
$start = hrtime(true);
for ($i = 0; $i < 32; $i++) {
    $sleep = (int) (($i + 1) * 2e6 / $rate - (hrtime(true) - $start) / 1000);
    if ($sleep > 0) {
        usleep($sleep);
    }
    $f->add(100 * (int) $role + $i);
    echo (hrtime(true) - $start)."\n";
}
