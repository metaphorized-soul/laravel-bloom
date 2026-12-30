<?php

declare(strict_types=1);
use SunnyNath\Bloom\Drivers\Memory\MemoryFilter;

require dirname(__DIR__, 2).'/vendor/autoload.php';
function expectCount(bool $pass): void
{
    if (! $pass) {
        throw new RuntimeException('Counting invariant failed at '.debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
    }
}
function refused(string $type, Closure $fn): void
{
    try {
        $fn();
    } catch (Throwable $t) {
        if ($t instanceof $type) {
            return;
        }throw $t;
    }
    throw new RuntimeException("Expected $type");
}
function field(object $object, string $key): mixed
{
    return (new ReflectionProperty($object, $key))->getValue($object);
}
function image(object $filter): string
{
    if ($filter instanceof MemoryFilter) {
        $filter = (new ReflectionProperty(MemoryFilter::class, 'generation'))->getValue($filter)->get()->engine;
    }

    return field(field($filter, 'storage'), 'bytes');
}
