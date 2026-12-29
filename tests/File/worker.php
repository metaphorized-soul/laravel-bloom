<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File;

use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Exceptions\BloomException;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

require dirname(__DIR__, 2).'/vendor/autoload.php';

[$script,$root,$job,$id,$group] = $argv;
$store = new FileStore(new FileStoreOptions($root, $group, lockTimeoutMs: in_array($job, ['timeout', 'blockedWrite', 'otherName'], true) ? 80 : 5000));
$name = new FilterName('test');
$options = new FilterOptions(['capacity' => 10000 + ($job === 'incompatible' ? $id % 2 : 0)]);

function gate(string $point): void
{
    global $root,$id;
    touch("$root/$point$id");
    $until = hrtime(true) + 15000000000;
    while (! file_exists("$root/go$point")) {
        if (hrtime(true) > $until) {
            throw new \RuntimeException('Barrier timeout');
        }
        usleep(3000);
    }
}

// Test-only interception of PHP's namespace fallback for actual commit calls.
function rename(string $from, string $to): bool
{
    global $job;
    if ($job === 'fail' || $job === 'replaceFail') {
        return false;
    }
    $manifest = basename($to) === 'head';
    $creating = basename($from) === 'stage';
    $deleting = basename($to) === 'stage';
    if (($creating && $job === 'createBefore') || ($deleting && $job === 'deleteBefore') || ($manifest && $job === 'clearBefore')) {
        gate('commit');
    }
    if ($job === 'before' || $job === 'replaceBefore') {
        gate('commit');
    }
    $ok = \rename($from, $to);
    if ($ok) {
        if (($manifest && in_array($job, ['ambiguous', 'insertThrow', 'clearThrow'], true)) || ($creating && $job === 'createThrow') || ($deleting && $job === 'deleteThrow')) {
            throw new StorageFailure('Exception after successful rename');
        }
        if (($creating && $job === 'createAfter') || ($deleting && $job === 'deleteAfter') || ($manifest && $job === 'clearAfter')) {
            gate('commit');
        }
        if ($manifest) {
            $GLOBALS['published'] = true;
        }
    }
    if ($job === 'after' || $job === 'replaceAfter') {
        gate('commit');
    }

    return $ok;
}
function unlink(string $path): bool
{
    global $job;
    if ($job === 'retireFail' && basename($path) === '0') {
        return false;
    }
    if ($job === 'pendingFail' && basename($path) === 'pending') {
        return false;
    }
    if ($job === 'stageFail' && basename(dirname($path)) === 'stage') {
        return false;
    }
    $ok = \unlink($path);
    if ($job === 'stageRecovery' && basename(dirname($path)) === 'stage') {
        gate('commit');
    }

    return $ok;
}
function flock($h, int $mode, ?int &$blocked = null): bool
{
    global $job;
    if ($job === 'acquireFail') {
        $blocked = 0;

        return false;
    }
    $ok = \flock($h, $mode, $blocked);

    return $ok && ! ($mode === LOCK_UN && $job === 'unlockFail' && ! empty($GLOBALS['published']));
}
function fclose($h): bool
{
    global $job;
    $lock = basename(stream_get_meta_data($h)['uri']) === 'scope.lock';
    $ok = \fclose($h);

    return $ok && ! ($lock && $job === 'closeFail' && ! empty($GLOBALS['published']));
}
function fread($h, int $n): string|false
{
    global $job;

    return \fread($h, $job === 'shortRead' ? min(37, $n) : $n);
}
function fseek($h, int $offset): int
{
    global $job;

    return $job === 'seekFail' ? -1 : \fseek($h, $offset);
}
function fsync($h): bool
{
    global $job;

    $pending = basename(stream_get_meta_data($h)['uri']) === 'pending';
    if (($pending && $job === 'pendingSync') || (! $pending && $job === 'dataSync')) {
        gate('commit');
    }
    $ok = $job !== 'syncFail' && \fsync($h);
    if ($ok && ! $pending && $job === 'dataDone') {
        gate('commit');
    }

    return $ok;
}
function fflush($h): bool
{
    global $job;

    return $job !== 'flushFail' && \fflush($h);
}
function fwrite($h, string $data): int|false
{
    global $job;
    static $first = null;
    $pending = basename(stream_get_meta_data($h)['uri']) === 'pending';
    if (! $pending && in_array($job, ['between', 'laterFail'], true)) {
        if ($first !== null) {
            expect(intdiv(ftell($h) - 16, 8192) !== $first);
            if ($job === 'laterFail') {
                return 0;
            }
            \fflush($h);
            gate('commit');
        }
        $first = intdiv(ftell($h) - 16, 8192);
    }
    if ($job === 'partial' || ($pending && $job === 'pendingPartial')) {
        \fwrite($h, substr($data, 0, 5));
        fflush($h);
        gate('commit');
    }
    if ($job === 'zero') {
        return 0;
    }

    return \fwrite($h, $job === 'short' ? substr($data, 0, 17) : $data);
}
function expect(bool $ok): void
{
    if (! $ok) {
        throw new \RuntimeException('Worker assertion failed');
    }
}
try {
    gate('start');
    if (str_starts_with($group, 'r1')) {
        require __DIR__.'/recovery.php';
        echo 'ok';
        exit;
    }
    switch ($job) {
        case 'shared':(new Disk($store->options))->locked(false, fn () => gate('held'));
            break;
        case 'blockedWrite':$store->open($name)->add(1700);
            break;
        case 'otherName':$store->getOrCreate(new FilterName('other'))->add(2);
            break;
        case 'create':$store->create($name, $options);
            break;
        case 'compatible':case 'incompatible':
            $store->getOrCreate($name, $options)->add((int) $id);
            break;
        case 'writer':
            $f = $store->open($name);
            for ($i = 0; $i < 8; $i++) {
                $offset = $id * 400 + $i * 50;
                $f->addMany([...range($offset, $offset + 49), 42, 42]);
                touch("$root/ack$offset");
            }
            break;
        case 'reader':
            $f = $store->open($name);
            $until = hrtime(true) + 12000000000;
            for ($i = 0; $i < 1600; $i += 50) {
                while (! file_exists("$root/ack$i")) {
                    expect(hrtime(true) < $until);
                    expect($f->mightContain('seed'));
                }
                expect(! in_array(false, $f->mightContainMany(range($i, $i + 49)), true));
            }
            break;
        case 'union':
            $filter = $store->open($name);
            expect(! in_array(false, $filter->mightContainMany(range(0, 1599)), true));
            $generator = new IndexedHashGenerator;
            $encoder = new TypedValueEncoder;
            $shape = $filter->statistics()->dimensions;
            $seen = $pages = [];
            $shared = false;
            for ($i = 0; $i < 1600; $i++) {
                foreach ($generator->indexes($encoder->encode($i), $shape) as $bit) {
                    $byte = intdiv($bit, 8);
                    $writer = intdiv($i, 400);
                    $pages[$writer][intdiv($byte, 4096)] = true;
                    if (isset($seen[$byte]) && $seen[$byte][0] !== $writer && $seen[$byte][1] !== $bit) {
                        $shared = true;
                    }
                    $seen[$byte] = [$writer, $bit];
                }
            }
            expect($shared && min(array_map('count', $pages)) > 1);
            break;
        case 'all':expect(! in_array(false, $store->open($name)->mightContainMany(range(0, 3)), true));
            break;
        case 'seed':$store->getOrCreate($name, $options)->add('seed');
            break;
        case 'stale':
            $f = $store->open($name);
            gate('held');
            foreach ([fn () => $f->info(), fn () => $f->check(2), fn () => $f->add(4)] as $call) {
                try {
                    $call();
                    expect(false);
                } catch (StaleFilterHandle) {
                }
            }
            break;
        case 'clear':$store->clear($name);
            break;
        case 'recreate':$store->delete($name);
            $store->create($name, $options);
            break;
        case 'race':
            $store->rebuild($name, (static function () {
                yield 7;
                gate('held');
                yield 8;
            })());
            break;
        case 'rebuild':case 'replaceFail':
        case 'replaceBefore':case 'replaceAfter':$store->rebuild($name, ['new']);
            break;
        case 'timeout':$store->open($name);
            break;
        case 'lock':(new Disk($store->options))->locked(true, fn () => gate('held'));
            break;
        case 'old':case 'both':case 'new':
            $f = $store->open($name);
            expect($f->mightContain('seed') === ($job !== 'new'));
            expect($f->mightContain('new') === ($job !== 'old'));
            break;
        default:$store->open($name)->add('new');
    }
    echo 'ok';
} catch (BloomException $e) {
    echo (new \ReflectionClass($e))->getShortName();
}
