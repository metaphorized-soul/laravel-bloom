<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Laravel\Facades\Bloom;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
function ensureDb(bool $ok): void
{
    if (! $ok) {
        throw new RuntimeException('Laravel database test failed.');
    }
}
ensureDb($app->configurationIsCached());
ensureDb(DB::getConnections() === []);
$primary = new PDO('sqlite:'.$argv[2]);
$replica = new PDO('sqlite::memory:');
config(['database.connections.primary' => ['driver' => 'sqlite', 'database' => $argv[2]], 'database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:']]);
DB::connection('primary')->setPdo($primary)->setReadPdo($replica);
$migration = require database_path('migrations/2026_01_01_000000_create_bloom_tables.php');
if ($argv[1] === 'A') {
    ensureDb(! $migration->withinTransaction);
    ensureDb((int) $primary->query("SELECT count(*) FROM sqlite_master WHERE name LIKE 'db7_%'")->fetchColumn() === 0);
    $migration->up();
    try {
        $migration->up();
        throw new LogicException('Reinstalled schema');
    } catch (StorageFailure) {
    }
    Bloom::create('users')->add('first');
    try {
        $migration->down();
        throw new LogicException('Automatic rollback');
    } catch (RuntimeException $e) {
        ensureDb(str_contains($e->getMessage(), 'manual retirement'));
    }
    config(['bloom.drivers.database.connection' => 'other']);
    $migration->up();
    ensureDb(! Bloom::driver('other')->exists('users'));
} else {
    ensureDb(Bloom::filter('users')->mightContain('first'));
    DB::connection('primary')->beginTransaction();
    try {
        Bloom::open('users');
        throw new LogicException('Joined app transaction');
    } catch (StorageFailure) {
        ensureDb($primary->inTransaction());
    }
    DB::connection('primary')->rollBack();
    DB::purge('primary');
    $app->forgetScopedInstances();
    ensureDb(Bloom::driver('database')->getOrCreate('users')->mightContain('first'));
}
echo "Database $argv[1] OK\n";
