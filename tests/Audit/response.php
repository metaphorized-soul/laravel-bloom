<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\IndeterminateMutation;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;

require __DIR__.'/../Counting/checks.php';
[, $server, $mode, $port, $flag] = $argv;
expectCount(getenv('BLOOM_AUDIT_DISPOSABLE') === 'yes');
$prefix = 'loss'.bin2hex(random_bytes(6)).'_';
$n = new FilterName('lost');
if (in_array($server, ['phpredis', 'predis'], true)) {
    require __DIR__.'/../Redis/bootstrap.php';
    putenv("BLOOM_REDIS_CLIENT=$server");
    $make = static function ($via = 6379) use ($prefix) {
        putenv("BLOOM_REDIS_PORT=$via");

        return redisStore($prefix);
    };
} else {
    expectCount(in_array($server, ['postgres', 'mysql', 'mariadb'], true));
    $options = new DatabaseStoreOptions('loss', $prefix);
    $connect = static function ($via = null) use ($server) {
        $pg = $server === 'postgres';
        $host = $via ? "127.0.0.1;port=$via" : $server;
        $dsn = ($pg ? 'pgsql:sslmode=disable;' : 'mysql:')."host=$host;dbname=".getenv('BLOOM_TEST_USER');

        return new PDO($dsn, getenv('BLOOM_TEST_USER'), getenv('BLOOM_TEST_PASSWORD'));
    };
    DatabaseSchema::install($connect(), $options);
    $make = fn ($via = null) => new DatabaseStore($connect($via), $options);
}
$s = $make();
$counting = in_array($mode, ['add', 'remove', 'replay'], true);
$f = match ($mode) {
    'standard' => $s->create($n),
    'scalable' => $s->createScalable($n, new ScalableFilterOptions(['capacity' => 1000, 'max_layers' => 3])),
    default => $s->createCounting($n, new CountingFilterOptions(['capacity' => 1000])),
};
if ($mode === 'remove') {
    $f->add(1);
}
$id = $counting ? $f->operationId() : '';
if ($mode === 'replay') {
    $f->addOnce(1, $id);
}
$target = $make($port)->open($n);
$apply = static fn ($handle) => match ($mode) {
    'add', 'replay' => $handle->addOnce(1, $id),
    'remove' => $handle->removeKnownPresentOnce(1, $id),
    default => $handle->add(1),
};
touch($flag);
try {
    $apply($target);
    throw new LogicException('Expected unavailable acknowledgement');
} catch (StorageFailure $e) {
    if ($counting) {
        expectCount($e instanceof IndeterminateMutation && $e->operation === $id);
    }
}
refused(StorageFailure::class, fn () => $target->info());
$owner = $make();
$f = $owner->open($n);
$owner->verify($n);
expectCount($f->mightContain(1) === ($mode !== 'remove'));
if ($counting) {
    $revision = $mode === 'remove' ? 2 : 1;
    expectCount($f->persistence()['revision'] === $revision);
    $apply($f);
    $apply($f);
    expectCount($f->countingStatistics()->occurrences === (int) ($mode !== 'remove') && $f->persistence()['revision'] === $revision);
    $owner->clear($n);
    refused(StaleFilterHandle::class, fn () => $apply($owner->open($n)));
}
$owner->delete($n);
if (isset($connect)) {
    foreach (['pages', 'filters', 'guard'] as $suffix) {
        $connect()->exec("DROP TABLE $prefix$suffix");
    }
}
echo "RECOVERY $server $mode PASS\n";
