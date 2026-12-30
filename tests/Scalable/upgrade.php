<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;

[, $root,$mode] = $argv;
$pdo = new PDO('sqlite:'.$root.'/upgrade.sqlite');
if ($mode === 'produce') {
    spl_autoload_register(static function (string $class) use ($root) {
        $relative = str_replace('\\', '/', substr($class, strlen('SunnyNath\\Bloom\\')));
        require $root.'/src/'.$relative.'.php';
    });
    DatabaseSchema::install($pdo);
} else {
    require __DIR__.'/../../vendor/autoload.php';
}
$name = new FilterName('original');
foreach ([new DatabaseStore($pdo), new FileStore(new FileStoreOptions($root))] as $store) {
    if ($mode === 'produce') {
        $store->create($name)->addMany([0, '01', "a\0b"]);
    } else {
        $store->createScalable(new FilterName('new'), new ScalableFilterOptions(['max_layers' => 2]))->addMany([1, 2]);
        $store->verify($name);
        $filter = $store->open($name);
        if ($filter->scalableStatistics() !== null || in_array(false, $filter->mightContainMany([0, '01', "a\0b"]), true)) {
            throw new RuntimeException('Old filter mismatch');
        }
    }
    echo $mode.' '.get_class($store)." OK\n";
}
