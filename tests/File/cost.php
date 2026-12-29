<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File;

use Illuminate\Contracts\Console\Kernel;
use SunnyNath\Bloom\Core\Algorithms\FilterSizer;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Laravel\Facades\Bloom;

function fread($h, int $length): string|false
{
    global $io;
    $offset = ftell($h);
    $data = \fread($h, $length);
    $io['requested'] += $length;
    $io['returned'] += strlen($data);
    if (basename(stream_get_meta_data($h)['uri']) === 'head') {
        if (! $offset) {
            $io['heads']++;
        }
    } elseif ($offset >= 16) {
        $io['pages']++;
    }

    return $data;
}
function fwrite($h, string $data): int|false
{
    global $io;
    $io['written'] += strlen($data);
    $io['writes']++;

    return \fwrite($h, $data);
}
function flock($h, int $mode, ?int &$blocked = null): bool
{
    global $io;
    $ok = \flock($h, $mode, $blocked);
    if ($ok && $mode !== LOCK_UN) {
        $io['locks']++;
    }

    return $ok;
}
function measure(string $label, callable $action): mixed
{
    global $io,$rows,$pages;
    $io = array_fill_keys(['heads', 'pages', 'requested', 'returned', 'writes', 'written', 'locks'], 0);
    memory_reset_peak_usage();
    $start = memory_get_usage();
    $time = hrtime(true);
    $result = $action();
    $elapsed = (hrtime(true) - $time) / 1e6;
    if ($result === false) {
        throw new \RuntimeException('Missing value');
    }
    $rows[$label][] = [$elapsed, ...array_values($io), intdiv($io['pages'], $pages), memory_get_peak_usage(), memory_get_peak_usage() - $start];

    return $result;
}
chdir(dirname(__DIR__, 2).'/.build/consumer-12');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
echo "n operation ms heads pages requested returned writes written locks scans peak delta\n";
foreach ([1000, 100000, 1000000] as $n) {
    $rows = [];
    $name = new FilterName('users');
    $cfg = new FilterOptions(['capacity' => $n]);
    $logical = FilterSizer::calculate($cfg)->byteCount;
    $pages = (int) ceil($logical / 4096);
    echo "# $n logical $logical manifest ".(290 + 33 * $pages)." pages $pages\n";
    for ($trial = 0; $trial < 5; $trial++) {
        $path = getcwd().'/storage/cold';
        $scope = bin2hex(random_bytes(8));
        config(['bloom.default' => 'file', 'bloom.drivers.file' => ['driver' => 'file', 'path' => $path, 'namespace' => $scope]]);
        $app->forgetScopedInstances();
        $opts = new FileStoreOptions($path, $scope);
        $s = new FileStore($opts);
        $f = measure('create', fn () => $s->create($name, $cfg));
        measure('insert', fn () => $f->add(0));
        measure('warm', fn () => $f->mightContain(0));
        measure('cold', fn () => $s->open($name)->mightContain(0));
        measure('fresh', fn () => (new FileStore($opts))->open($name)->mightContain(0));
        Bloom::driver('file');
        measure('facade', fn () => Bloom::filter('users')->mightContain(0));
        $app->forgetScopedInstances();
        measure('scoped', fn () => Bloom::filter('users')->mightContain(0));
        measure('resolve', fn () => $s->getOrCreate($name, $cfg));
        measure('verify', fn () => method_exists($s, 'verify') ? $s->verify($name) : $s->open($name));
        measure('stats', fn () => $f->statistics());
        measure('batch', fn () => $f->addMany(range(1, 1000)));
        measure('clear', fn () => $s->clear($name));
        measure('rebuild', fn () => $s->rebuild($name, range(1, 1000)));
        file_put_contents((new Disk($opts))->folder($name).'/pending', 'incomplete');
        measure('recover', fn () => $s->open($name)->mightContain(1));
        $s->delete($name);
    }
    foreach ($rows as $label => $samples) {
        echo "$n $label";
        foreach (array_keys($samples[0]) as $i) {
            $col = array_column($samples, $i);
            sort($col);
            echo ' '.round($col[2], 3);
        }
        echo PHP_EOL;
    }
}
