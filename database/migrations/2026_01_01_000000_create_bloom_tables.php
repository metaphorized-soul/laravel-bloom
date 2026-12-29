<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $config = config('bloom.drivers.database');
        DatabaseSchema::install(DB::connection($config['connection'])->getPdo(), new DatabaseStoreOptions(tablePrefix: $config['table_prefix']));
    }

    public function down(): void
    {
        throw new RuntimeException('Bloom rollback requires an explicit backup and manual retirement.');
    }
};
