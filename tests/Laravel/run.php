<?php

declare(strict_types=1);

$major = $argv[1] ?? '12';
if (! in_array($major, ['10', '11', '12', '13'], true)) {
    throw new InvalidArgumentException('Choose Laravel 10 through 13');
}
$dir = dirname(__DIR__, 2).'/.build/consumer-'.$major;
if (! is_file($dir.'/vendor/autoload.php') || ! chdir($dir)) {
    throw new RuntimeException('Prepare and install the disposable consumer first.');
}

function runCommand(string ...$arguments): void
{
    $process = proc_open([PHP_BINARY, ...array_values($arguments)], [], $pipes);
    if (! is_resource($process) || proc_close($process) !== 0) {
        throw new RuntimeException('Consumer command failed: '.implode(' ', $arguments));
    }
}

$file = 'config/bloom.php';
$original = is_file($file) ? file_get_contents($file) : null;
if ($original === false) {
    throw new RuntimeException('Could not read consumer config');
}
try {
    if (is_file($file)) {
        unlink($file);
    }
    runCommand('artisan', 'config:clear');
    runCommand('artisan', 'package:discover');
    runCommand(__DIR__.'/verify.php', 'default');
    runCommand('artisan', 'vendor:publish', '--tag=bloom-config');
    if (! is_file($file) || file_get_contents($file) !== file_get_contents(__DIR__.'/../../config/bloom.php')) {
        throw new RuntimeException('Publishing failed');
    }
    runCommand(__DIR__.'/verify.php', 'published');
    $override = <<<'CONFIG'
<?php
declare(strict_types=1);
return [
'default'=>'memory',
'defaults'=>['capacity'=>777],
'drivers'=>[
'memory'=>['max_filters'=>2],
'primary'=>['driver'=>'memory'],
'secondary'=>['driver'=>'memory','max_filters'=>1],
'custom'=>['driver'=>'example','label'=>'a'],
'other'=>['driver'=>'example','label'=>'b'],
],
'filters'=>['users'=>['capacity'=>42,'error_rate'=>0.01,'driver'=>'primary'],'0'=>['capacity'=>10],'1'=>['capacity'=>11],'01'=>['capacity'=>12]],
];
CONFIG;
    file_put_contents($file, $override);
    runCommand('artisan', 'vendor:publish', '--tag=bloom-config');
    if (file_get_contents($file) !== $override) {
        throw new RuntimeException('Existing config overwritten');
    }
    runCommand(__DIR__.'/verify.php', 'partial');
    foreach ([1, 2] as $iteration) {
        runCommand('artisan', 'config:cache');
        runCommand(__DIR__.'/verify.php', 'cached');
        runCommand('artisan', 'config:clear');
        if (is_file('bootstrap/cache/config.php')) {
            throw new RuntimeException('Cache still present');
        }
    }
    runCommand(__DIR__.'/verify.php', 'partial');
    $scope = bin2hex(random_bytes(8));
    $path = getcwd().'/storage/bloom';
    $shared = ['driver' => 'file', 'path' => $path, 'namespace' => $scope];
    $settings = ['default' => 'file', 'drivers' => [
        'file' => ['path' => $path, 'namespace' => $scope],
        'memory' => ['driver' => 'memory'],
        'shared' => $shared,
        'isolated' => array_merge($shared, ['tenant' => 'other']),
    ]];
    file_put_contents($file, '<?php return '.var_export($settings, true).';');
    runCommand('artisan', 'config:cache');
    foreach (['A', 'B', 'C'] as $phase) {
        runCommand(__DIR__.'/file.php', $phase);
    }
    runCommand('artisan', 'config:clear');
    $dbfile = getcwd().'/storage/db'.bin2hex(random_bytes(6)).'.sqlite';
    touch($dbfile);
    $config = ['default' => 'database', 'drivers' => ['database' => ['connection' => 'primary', 'table_prefix' => 'db7_'], 'other' => ['driver' => 'database', 'connection' => 'other', 'namespace' => 'default', 'table_prefix' => 'db7_']]];
    file_put_contents($file, '<?php return '.var_export($config, true).';');
    runCommand('artisan', 'vendor:publish', '--tag=bloom-migrations');
    runCommand('artisan', 'config:cache');
    foreach (['A', 'B'] as $phase) {
        runCommand(__DIR__.'/database.php', $phase, $dbfile);
    }
    runCommand('artisan', 'config:clear');
} finally {
    if ($original !== null) {
        file_put_contents($file, $original);
    } elseif (is_file($file)) {
        unlink($file);
    }
}
echo "Laravel $major integration OK\n";
