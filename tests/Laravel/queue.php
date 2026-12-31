<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\WorkerOptions;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$base = dirname(__DIR__, 2).'/.build/consumer-12';
chdir($base);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

final class TenantJob
{
    public static int $handled = 0;

    public function fire($job, $data): void
    {
        if (Bloom::exists('private')) {
            throw new LogicException('Leaked previous job scope');
        }
        $f = Bloom::create('private', ['capacity' => 100]);
        $f->add($data['tenant']);
        if (! $f->mightContain($data['tenant'])) {
            throw new LogicException('Missing own value');
        }
        Bloom::clear('private');
        try {
            $f->add('stale');
            throw new LogicException('Accepted stale handle');
        } catch (StaleFilterHandle) {
        }
        self::$handled++;
        $job->delete();
    }
}
$config = $app['config'];
$config->set('bloom.default', 'memory');
$config->set('bloom.drivers.memory', ['driver' => 'memory']);
$config->set('cache.default', 'array');
$config->set('database.connections.jobs', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$config->set('queue.connections.audit', ['driver' => 'database', 'connection' => 'jobs', 'table' => 'jobs', 'queue' => 'audit', 'retry_after' => 60]);
$db = $app['db']->connection('jobs');
$db->statement('CREATE TABLE jobs (id INTEGER PRIMARY KEY, queue TEXT, payload TEXT, attempts INTEGER, reserved_at INTEGER, available_at INTEGER, created_at INTEGER)');
$q = $app['queue']->connection('audit');
for ($i = 0; $i < 1000; $i++) {
    $q->push(TenantJob::class, ['tenant' => $i % 7]);
}
$start = memory_get_usage();
$worker = $app['queue.worker'];
$options = new WorkerOptions(sleep: 0, force: true, stopWhenEmpty: true, maxJobs: 1000, timeout: 0);
$worker->daemon('audit', 'audit', $options);
if (TenantJob::$handled !== 1000 || $q->size() !== 0) {
    throw new RuntimeException('Queue isolation failed after '.TenantJob::$handled.' jobs');
}
echo 'QUEUE '.app()->version().' '.TenantJob::$handled.' '.$start.' '.memory_get_usage().' '.memory_get_peak_usage().' PASS'."\n";
