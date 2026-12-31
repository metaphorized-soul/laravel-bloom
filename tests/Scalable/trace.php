<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File;

final class Trace
{
    public static array $event = [];

    public static array $samples = [];

    public static function log(array $row): void
    {
        global $root, $id, $action;
        $line = json_encode([$id, $action, $row], JSON_THROW_ON_ERROR)."\n";
        if (file_put_contents("$root/worker$id.jsonl", $line, FILE_APPEND) !== strlen($line)) {
            throw new \RuntimeException('Incomplete ledger entry');
        }
    }
}

function flock($stream, int $mode, &$blocked = null)
{
    global $operation;
    $now = hrtime(true);
    $e = &Trace::$event;
    if ($mode === LOCK_UN) {
        $ok = \flock($stream, $mode, $blocked);
        $e['release'] = hrtime(true);
        $e['hold'] = $e['release'] - $e['acquired'];
        $e['result'] = $ok ? 'released' : 'unlock-failed';
        if (in_array($GLOBALS['action'], ['mpReader', 'mpWrite'], true)) {
            Trace::log($e);
        } elseif ($GLOBALS['action'] === 'profile') {
            Trace::$samples[] = $e;
        }
        $e = [];

        return $ok;
    }
    if (! $e) {
        $e = ['op' => $operation ?? 'open', 'type' => getenv('BLOOM_TRACE_TYPE') ?: 'scalable', 'request' => $now, 'mode' => $mode & LOCK_EX ? 'X' : 'S', 'retry' => 0, 'read' => 0, 'write' => 0, 'flush' => 0, 'publish' => 0];
    }
    $ok = \flock($stream, $mode, $blocked);
    if ($ok) {
        $e['acquired'] = hrtime(true);
        $e['wait'] = $e['acquired'] - $e['request'];
        if (getenv('BLOOM_TRACE_HOLD') && $e['mode'] === 'X') {
            usleep((int) getenv('BLOOM_TRACE_HOLD'));
            putenv('BLOOM_TRACE_HOLD');
        }
    } else {
        $e['retry']++;
    }

    return $ok;
}

function fclose($stream)
{
    if (Trace::$event && ! isset(Trace::$event['acquired'])) {
        Trace::log(Trace::$event + ['result' => 'unacquired', 'wait' => hrtime(true) - Trace::$event['request']]);
        Trace::$event = [];
    }

    return \fclose($stream);
}

function fread($stream, $size)
{
    $data = \fread($stream, $size);
    if (Trace::$event && $data !== false) {
        if (str_starts_with($data, 'BLMfile')) {
            Trace::$event['generation'] = bin2hex(substr($data, 200, 16));
            Trace::$event['revision'] = bin2hex(substr($data, 216, 16));
        } elseif ($size !== 16) {
            Trace::$event['read']++;
        }
    }

    return $data;
}

function fwrite($stream, $data)
{
    if (str_starts_with($data, 'BLMfile')) {
        Trace::$event['next'] = bin2hex(substr($data, 216, 16));
    } else {
        Trace::$event['write']++;
    }

    return \fwrite($stream, $data);
}

function fsync($stream)
{
    $start = hrtime(true);
    $ok = \fsync($stream);
    Trace::$event['flush'] += hrtime(true) - $start;

    return $ok;
}

function rename($from, $to)
{
    $start = hrtime(true);
    $ok = \rename($from, $to);
    Trace::$event['publish'] += hrtime(true) - $start;

    return $ok;
}
