<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;

require __DIR__.'/checks.php';

final class CountStatement extends PDOStatement
{
    public static int $executions = 0;

    protected function __construct() {}

    public function execute(?array $params = null): bool
    {
        self::$executions++;

        return parent::execute($params);
    }
}

[, $driver, $dir, $mode, $width] = $argv;
if ($driver === 'file') {
    $store = new FileStore(new FileStoreOptions($dir, maxFilterBytes: 33554432));
} else {
    $pdo = new PDO("sqlite:$dir/large.sqlite");
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [CountStatement::class]);
    $options = new DatabaseStoreOptions('large', 'large_', 33554432);
    if ($mode === 'create') {
        DatabaseSchema::install($pdo, $options);
    }
    $store = new DatabaseStore($pdo, $options);
}
$name = new FilterName('large');
if ($mode === 'create') {
    $store->createCounting($name, new CountingFilterOptions(['capacity' => 1000000, 'counter_bits' => (int) $width, 'max_bytes' => 33554432]))->add(1);

    return;
}
$f = $store->open($name);
foreach (['lookup' => fn () => $f->mightContain(1), 'duplicate' => fn () => $f->add(1), 'remove' => fn () => $f->removeKnownPresent(1)] as $label => $call) {
    memory_reset_peak_usage();
    $start = memory_get_usage();
    CountStatement::$executions = 0;
    $result = $call();
    $peak = memory_get_peak_usage();
    if ($label === 'lookup') {
        expectCount($result === true);
    }
    echo implode(',', [$driver, $width, $label, CountStatement::$executions, $peak, $peak - $start])."\n";
}
expectCount($f->countingStatistics()->occurrences === 1);
