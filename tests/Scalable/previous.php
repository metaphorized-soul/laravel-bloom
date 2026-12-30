<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
use SunnyNath\Bloom\Drivers\Redis\RedisStore;
use SunnyNath\Bloom\Drivers\Redis\RedisStoreOptions;

[, $source,$root,$mode] = $argv;
spl_autoload_register(static function (string $name) use ($source) {
    require $source.'/'.str_replace('\\', '/', substr($name, strlen('SunnyNath\\Bloom\\'))).'.php';
});
$db = new PDO("sqlite:$root/legacy.sqlite");
if ($mode === 'produce') {
    DatabaseSchema::install($db);
}
$stores = [new FileStore(new FileStoreOptions($root)), new DatabaseStore($db)];
if (getenv('BLOOM_UPGRADE_SCOPE')) {
    $client = new Redis;
    $client->connect('127.0.0.1');
    $client->auth(getenv('BLOOM_UPGRADE_KEY'));
    $client->setOption(Redis::OPT_MAX_RETRIES, 0);
    $stores[] = new RedisStore($client, new RedisStoreOptions(getenv('BLOOM_UPGRADE_SCOPE')));
}
$n = new FilterName('legacy');
foreach ($stores as $s) {
    if ($mode === 'produce') {
        $s->createScalable($n, new ScalableFilterOptions(['capacity' => 2701, 'error_rate' => 0.000001, 'max_layers' => 3]));
        $s->rebuild($n, range(1, 8103));
    } else {
        $f = $s->open($n);
        $stats = $f->scalableStatistics();
        if (! $stats->canExpand || ! $stats->rolloverRequired || ! $f->mightContain(1) || ! $f->mightContain(8103)) {
            throw new RuntimeException('Reopen failed');
        }
        $f->add(8104);
        $s->verify($n);
        if ($f->scalableStatistics()->canExpand || ! $f->mightContain(8104)) {
            throw new RuntimeException('Growth failed');
        }
        $s->delete($n);
    }
    echo "$mode ".get_class($s)." OK\n";
}
