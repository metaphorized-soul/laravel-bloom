<?php

declare(strict_types=1);

$major = $argv[1] ?? '12';
if (! in_array($major, ['standalone', '10', '11', '12', '13'], true)) {
    throw new InvalidArgumentException('Unknown consumer');
}
$target = dirname(__DIR__, 2).'/.build/consumer-'.$major;
foreach (['bootstrap/cache', 'config', 'storage/framework/views', 'storage/logs', 'routes'] as $dir) {
    if (! is_dir("$target/$dir")) {
        mkdir("$target/$dir", 0777, true);
    }
}
$require = ['sunnynath/laravel-bloom' => 'dev-local'];
if ($major !== 'standalone') {
    $require['laravel/framework'] = '^'.$major.'.0';
}
$manifest = ['name' => 'local/bloom-consumer', 'description' => 'Disposable Bloom integration environment', 'license' => 'MIT', 'repositories' => [['type' => 'path', 'url' => '../..', 'options' => ['symlink' => true, 'versions' => ['sunnynath/laravel-bloom' => 'dev-local']]]], 'require' => $require];
file_put_contents("$target/composer.json", json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
if ($major !== 'standalone') {
    copy(__DIR__.'/app.php', "$target/bootstrap/app.php");
    copy(__DIR__.'/config.php', "$target/config/app.php");
    copy(__DIR__.'/artisan.php', "$target/artisan");
}
