<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;

require __DIR__.'/../Counting/checks.php';

final class AttemptObserver extends PDO
{
    public int $attempts = 0;

    public function beginTransaction(): bool
    {
        $this->attempts++;

        return parent::beginTransaction();
    }
}

$server = $argv[1];
expectCount(getenv('BLOOM_AUDIT_DISPOSABLE') === 'yes' && in_array($server, ['postgres', 'mysql', 'mariadb'], true));
$dsn = ($server === 'postgres' ? 'pgsql' : 'mysql').":host=$server;dbname=".getenv('BLOOM_TEST_USER');
$connect = fn () => new AttemptObserver($dsn, getenv('BLOOM_TEST_USER'), getenv('BLOOM_TEST_PASSWORD'));
$db = $connect();
if (isset($argv[2])) {
    // Only the external writer violates guard order. Give InnoDB a heavier survivor.
    $db->beginTransaction();
    $db->exec('UPDATE victim_weight SET v=v+1');
    $db->query('SELECT * FROM victim_filters FOR UPDATE')->fetchAll();
    echo "locked\n";
    flush();
    expectCount(trim(fgets(STDIN)) === 'go');
    usleep(250000);
    $db->exec('UPDATE victim_guard SET token=1-token WHERE id=1');
    $db->rollBack();

    return;
}
$n = new FilterName('victim');
$db->exec('CREATE TABLE victim_weight (v INTEGER)');
$db->exec('INSERT INTO victim_weight VALUES '.implode(',', array_fill(0, 64, '(0)')));
foreach ([1, 2] as $limit) {
    $o = new DatabaseStoreOptions('victim', 'victim_', transactionAttempts: $limit);
    if ($limit === 1) {
        DatabaseSchema::install($db, $o);
    }
    $f = (new DatabaseStore($db, $o))->createCounting($n, new CountingFilterOptions(['capacity' => 1000]));
    $id = $f->operationId();
    $db->attempts = 0;
    $proc = proc_open([PHP_BINARY, __FILE__, $server, 'peer'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
    try {
        expectCount(trim(fgets($pipes[1])) === 'locked');
        fwrite($pipes[0], "go\n");
        try {
            $f->addOnce(1, $id);
            expectCount($limit === 2);
        } catch (StorageFailure $e) {
            $cause = $e;
            while ($cause->getPrevious()) {
                $cause = $cause->getPrevious();
            }
            echo "ROLLBACK $server ".$e::class.' '.$cause->getCode()."\n";
            expectCount($limit === 1 && in_array($cause->getCode(), ['40001', '40P01'], true));
        }
    } finally {
        fclose($pipes[0]);
        fclose($pipes[1]);
        expectCount(proc_close($proc) === 0);
    }
    expectCount($db->attempts === $limit && ! $db->inTransaction());
    $fresh = new DatabaseStore($connect(), $o);
    $h = $fresh->open($n);
    expectCount($h->persistence()['revision'] === $limit - 1);
    $h->addOnce(1, $id);
    $h->addOnce(1, $id);
    expectCount($h->countingStatistics()->occurrences === 1 && $h->persistence()['revision'] === 1);
    $fresh->verify($n);
    $fresh->delete($n);
    echo "VICTIM $server attempts=$limit PASS\n";
}
foreach (['pages', 'filters', 'guard', 'weight'] as $table) {
    $db->exec("DROP TABLE victim_$table");
}
