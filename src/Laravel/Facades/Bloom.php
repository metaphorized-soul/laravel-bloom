<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use SunnyNath\Bloom\Core\Contracts\CountingFilter;
use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Laravel\BloomManager;
use SunnyNath\Bloom\Laravel\BloomStore;

/**
 * @method static BloomStore driver(string $name)
 * @method static BloomStore defaultStore()
 * @method static CountingFilter createCounting(string $name, array<string,mixed> $options = [])
 * @method static Filter createScalable(string $name, array<string,mixed> $options = [])
 * @method static Filter create(string $name, array<string,mixed> $options = [])
 * @method static Filter getOrCreate(string $name, array<string,mixed> $options = [])
 * @method static Filter open(string $name)
 * @method static Filter filter(string $name)
 * @method static bool exists(string $name)
 * @method static list<string> names()
 * @method static void clear(string $name)
 * @method static void delete(string $name)
 * @method static void rebuild(string $name, iterable<mixed> $values)
 * @method static void extend(string $implementation, \Closure $factory)
 */
final class Bloom extends Facade
{
    protected static $cached = false;

    protected static function getFacadeAccessor(): string
    {
        return BloomManager::class;
    }
}
