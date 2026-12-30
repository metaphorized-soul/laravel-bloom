<?php

declare(strict_types=1);
use Predis\Client;

function record(array $command, mixed $result): void
{
    global $meter;
    $meter[0]++;
    $meter[1] += array_sum(array_map('strlen', $command));
    $meter[2] += is_array($result) ? array_sum(array_map('strlen', $result)) : strlen((string) $result);
}
class TimedNative extends Redis
{
    public function rawCommand(string $command, mixed ...$args): mixed
    {
        $result = parent::rawCommand($command, ...$args);
        record([$command, ...$args], $result);

        return $result;
    }
}
class TimedPredis extends Client
{
    public function executeRaw(array $arguments, &$error = null)
    {
        $result = parent::executeRaw($arguments, $error);
        record($arguments, $result);

        return $result;
    }
}
function sample(string $name, callable $operation): mixed
{
    global $rows,$meter;
    $meter = [0, 0, 0];
    memory_reset_peak_usage();
    $base = memory_get_usage();
    $t = hrtime(true);
    $result = $operation();
    $rows[$name][] = [(hrtime(true) - $t) / 1e6, ...$meter, memory_get_peak_usage(), memory_get_peak_usage() - $base];
    ensure($result !== false);

    return $result;
}
