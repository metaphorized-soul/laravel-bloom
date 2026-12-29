<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Laravel\Facades\Bloom;

chdir(__DIR__.'/../../.build/consumer-12');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
function verifyProvision(bool $condition): void
{
    if (! $condition) {
        throw new LogicException('Provision check failed');
    }
}
$settings = ['driver' => 'database', 'namespace' => 'test', 'connection' => 'test', 'table_prefix' => 'r1_'];
config(['database.default' => 'test', 'database.connections.test' => ['driver' => 'sqlite', 'database' => ':memory:'], 'database.migrations' => ['table' => 'migrations'], 'bloom.drivers.database' => $settings, 'bloom.drivers.replica' => ['connection' => 'test::read'] + $settings, 'bloom.drivers.file.namespace' => 'r'.bin2hex(random_bytes(6))]);
foreach (['memory', 'file'] as $driver) {
    Bloom::driver($driver)->create('example')->add(1);
}
verifyProvision(DB::getConnections() === []);
try {
    Bloom::driver('replica');
    throw new LogicException('Read endpoint allowed');
} catch (InvalidConfiguration) {
}
if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    try {
        Bloom::driver('database');
        throw new LogicException('Missing PDO driver accepted');
    } catch (StorageFailure) {
    }
    echo "Optional PDO driver missing, memory and file OK\n";
    exit;
}
$args = ['--realpath' => true, '--path' => [realpath(__DIR__.'/../../database/migrations')], '--force' => true];
verifyProvision($kernel->call('migrate', $args) === 0);
Bloom::driver('database')->create('example')->add(7);
verifyProvision($kernel->call('migrate', $args) === 0 && DB::table('migrations')->count() === 1);
try {
    $exit = $kernel->call('migrate:rollback', $args);
    verifyProvision($exit !== 0 && str_contains($kernel->output(), 'manual retirement'));
} catch (RuntimeException $e) {
    verifyProvision(str_contains($e->getMessage(), 'manual retirement'));
}
verifyProvision(DB::table('migrations')->count() === 1 && Bloom::driver('database')->filter('example')->mightContain(7));
echo "Migration batch and rollback refusal OK\n";
