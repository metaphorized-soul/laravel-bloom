<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File;

use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

require dirname(__DIR__, 2).'/vendor/autoload.php';

final class IoCounts
{
    public static int $read = 0;

    public static int $written = 0;
}

/** @param resource $stream
 * @param positive-int $length */
function fread($stream, int $length): string|false
{
    IoCounts::$read += $length;

    return \fread($stream, $length);
}
/** @param resource $stream */
function fwrite($stream, string $data): int|false
{
    IoCounts::$written += strlen($data);

    return \fwrite($stream, $data);
}
/** @template T
 * @param callable():T $action
 * @return T */
function measure(string $label, callable $action): mixed
{
    IoCounts::$read = IoCounts::$written = 0;
    $start = hrtime(true);
    $result = $action();
    printf("%s %.3f %d %d\n", $label, (hrtime(true) - $start) / 1e6, IoCounts::$read, IoCounts::$written);

    return $result;
}
foreach ([1000, 100000, 1000000] as $n) {
    memory_reset_peak_usage();
    $options = new FileStoreOptions(dirname(__DIR__, 2).'/.build/cost', bin2hex(random_bytes(8)));
    $store = new FileStore($options);
    $disk = new Disk($options);
    $name = new FilterName('cost');
    echo "capacity $n operation ms requested_read requested_write\n";
    $f = measure('create', fn () => $store->create($name, new FilterOptions(['capacity' => $n])));
    measure('insert', fn () => $f->add(0));
    measure('lookup', fn () => $f->mightContain(0));
    measure('batch1000', fn () => $f->addMany(range(1, 1000)));
    measure('open', fn () => $store->open($name));
    measure('lock100', static function () use ($disk) {
        for ($i = 0; $i < 100; $i++) {
            $disk->locked(false, static fn () => true);
        }
    });
    $folder = $disk->folder($name);
    $logical = $f->statistics()->dimensions->byteCount;
    clearstatcache();
    $total = filesize($folder.'/0') + filesize($folder.'/head') + filesize($disk->dir.'/scope.lock');
    measure('clear', fn () => $store->clear($name));
    measure('rebuild1000', fn () => $store->rebuild($name, range(1, 1000)));
    echo "logical $logical file_bytes $total metadata ".($total - 2 * $logical).' peak '.memory_get_peak_usage(true)."\n";
    $store->delete($name);
}
