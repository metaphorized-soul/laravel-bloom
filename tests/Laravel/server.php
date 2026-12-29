<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$dsn = getenv('BLOOM_TEST_DSN') ?: throw new RuntimeException('Disposable DSN required');
chdir(__DIR__.'/../../.build/consumer-12');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (DB::getConnections() !== []) {
    throw new RuntimeException('Unexpected boot connection');
}
$prefix = 'r'.bin2hex(random_bytes(6)).'_';
$driver = explode(':', $dsn)[0];
$config = ['driver' => 'database', 'connection' => 'test', 'namespace' => 'a', 'table_prefix' => $prefix];
config(['database.connections.test' => ['driver' => $driver, 'database' => 'disposable'], 'bloom.drivers.database' => $config, 'bloom.drivers.isolated' => ['namespace' => 'b'] + $config]);
$connect = fn () => new PDO($dsn, getenv('BLOOM_TEST_USER'), getenv('BLOOM_TEST_PASSWORD'));
$pdo = $connect();
DB::connection('test')->setPdo($pdo)->setReadPdo(new PDO('sqlite::memory:'));
$migration = require __DIR__.'/../../database/migrations/2026_01_01_000000_create_bloom_tables.php';
$migration->up();
try {
    $migration->up();
    throw new LogicException('Unexpected reinstall');
} catch (StorageFailure) {
}
$store = Bloom::driver('database');
$store->create('users')->add('live');
if (Bloom::driver('isolated')->exists('users')) {
    throw new RuntimeException('Namespace leak');
}
DB::connection('test')->beginTransaction();
try {
    $store->open('users');
    throw new LogicException('Joined app transaction');
} catch (StorageFailure) {
}
DB::connection('test')->rollBack();
if ($driver === 'mysql') {
    $connect()->exec('KILL CONNECTION '.(int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn());
    try {
        $store->open('users');
        throw new LogicException('Lost connection accepted');
    } catch (StorageFailure) {
    }
}
DB::purge('test');
$app->forgetScopedInstances();
DB::connection('test')->setPdo($connect());
if (! Bloom::driver('database')->filter('users')->mightContain('live')) {
    throw new RuntimeException('Reconnection failed');
}
echo "Laravel server OK\n";
