<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File;

use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;

function timed(string $operation, callable $call)
{
    global $times;
    $start = hrtime(true);
    $result = $call();
    $times[$operation] = ($times[$operation] ?? 0) + hrtime(true) - $start;

    return $result;
}

function flock($handle, $mode, &$blocked = null)
{
    return timed($mode === LOCK_UN ? 'unlock' : 'lock', static function () use ($handle, $mode, &$blocked) {
        return \flock($handle, $mode, $blocked);
    });
}

function fread($handle, $size)
{
    global $reads;
    $reads++;

    return timed(basename(stream_get_meta_data($handle)['uri']) === 'head' ? 'manifest' : 'data', fn () => \fread($handle, $size));
}

function fwrite($handle, $data)
{
    global $writes;
    $writes++;

    return timed('write', fn () => \fwrite($handle, $data));
}

function hash(...$args)
{
    return timed('checksum', fn () => \hash(...$args));
}

function fsync($handle)
{
    return timed('sync', fn () => \fsync($handle));
}

function rename($src, $dest)
{
    return timed('publish', fn () => \rename($src, $dest));
}

function fclose($handle)
{
    return timed('close', fn () => \fclose($handle));
}

[, $src, $root, $version] = $argv;
spl_autoload_register(static function ($class) use ($src) {
    require $src.'/'.str_replace('\\', '/', substr($class, 16)).'.php';
});
$store = new FileStore(new FileStoreOptions($root));
$n = new FilterName('timings');
$reads = $writes = 0;
$times = [];
foreach ([4, 8, 16] as $width) {
    $f = $store->createCounting($n, new CountingFilterOptions(['capacity' => 10000, 'counter_bits' => $width]));
    $dense = getenv('BLOOM_AUDIT_DENSE') === 'yes';
    if ($dense) {
        $store->rebuild($n, range(0, 104));
        $f = $store->open($n);
    }
    for ($i = 0; $i < 105; $i++) {
        $id = $f->operationId();
        foreach (['insert' => fn () => $f->addOnce($i, $id), 'remove' => fn () => $f->removeKnownPresent($i)] as $name => $call) {
            $times = array_fill_keys(['lock', 'unlock', 'manifest', 'data', 'checksum', 'write', 'sync', 'publish', 'close'], 0);
            $reads = $writes = 0;
            memory_reset_peak_usage();
            $memory = memory_get_usage();
            $start = hrtime(true);
            $call();
            $total = hrtime(true) - $start;
            if ($i >= 5) {
                echo implode(',', [$version, $width, $name, $i, $total, $reads, $writes, memory_get_peak_usage() - $memory, ...array_values($times)])."\n";
            }
        }
    }
    $store->verify($n);
    if ($f->countingStatistics()->occurrences !== ($dense ? 105 : 0)) {
        throw new \RuntimeException;
    }
    $store->delete($n);
}
