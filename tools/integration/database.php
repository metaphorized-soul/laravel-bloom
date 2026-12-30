<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;
use SunnyNath\Bloom\Laravel\Facades\Bloom;

chdir(__DIR__.'/../../.build/consumer-'.$argv[1]);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$user = getenv('BLOOM_TEST_USER');
foreach (['postgres', 'mysql', 'mariadb'] as $host) {
    $prefix = 'app'.bin2hex(random_bytes(6)).'_';
    config(["database.connections.$host" => [
        'driver' => $host === 'postgres' ? 'pgsql' : 'mysql', 'host' => $host, 'database' => $user, 'username' => $user, 'password' => getenv('BLOOM_TEST_PASSWORD')],
        "bloom.drivers.$host" => ['driver' => 'database', 'connection' => $host, 'namespace' => 'integration', 'table_prefix' => $prefix]]);
    $app->forgetScopedInstances();
    DatabaseSchema::install(DB::connection($host)->getPdo(), new DatabaseStoreOptions('integration', $prefix));
    Bloom::driver($host)->create('sample')->add("value\0");
    $app->forgetScopedInstances();
    if (! Bloom::driver($host)->filter('sample')->mightContain("value\0")) {
        throw new LogicException('Server round trip failed');
    }
    Bloom::driver($host)->delete('sample');
    echo 'Laravel '.$app->version()." $host OK\n";
}
