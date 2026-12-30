<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Core\Contracts\FilterStore;
use SunnyNath\Bloom\Core\Enums\Capability;
use SunnyNath\Bloom\Core\Exceptions\FilterAlreadyExists;
use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\IncompatibleConfiguration;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\InvalidFilterName;
use SunnyNath\Bloom\Core\Exceptions\MemoryLimitExceeded;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedCapability;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;
use SunnyNath\Bloom\Laravel\BloomManager;
use SunnyNath\Bloom\Laravel\Configuration;
use SunnyNath\Bloom\Laravel\DriverRegistry;
use SunnyNath\Bloom\Laravel\Facades\Bloom;
use SunnyNath\Bloom\Laravel\Providers\BloomServiceProvider;

require 'vendor/autoload.php';

$checks = 0;
function verify(bool $condition): void
{
    global $checks;
    $checks++;
    if (! $condition) {
        throw new RuntimeException('Bloom assertion failed at line '.debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
    }
}
function rejects(string $type, Closure $operation): void
{
    try {
        $operation();
    } catch (Throwable $e) {
        if ($e instanceof $type) {
            global $checks;
            $checks++;

            return;
        }

        throw $e;
    }
    throw new RuntimeException("Expected $type at line ".debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
}
final readonly class Lookup
{
    public function __construct(public BloomManager $bloom) {}
}
final class MinimalStore implements FilterStore
{
    private MemoryStore $memory;

    public function __construct()
    {
        $this->memory = new MemoryStore;
    }

    public function create(FilterName $name, FilterOptions $options = new FilterOptions): Filter
    {
        return $this->memory->create($name, $options);
    }

    public function open(FilterName $name): Filter
    {
        return $this->memory->open($name);
    }

    public function getOrCreate(FilterName $name, FilterOptions $options = new FilterOptions): Filter
    {
        return $this->memory->getOrCreate($name, $options);
    }
}

$mode = $argv[1];
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
try {
    verify($app->configurationIsCached() === ($mode === 'cached'));
    verify($app->getProvider(BloomServiceProvider::class) !== null);
    verify(! $app->resolved(BloomManager::class));
    $packages = require 'bootstrap/cache/packages.php';
    verify(in_array(BloomServiceProvider::class, $packages['sunnynath/laravel-bloom']['providers'], true));
    $config = $app['config']->get('bloom');
    verify($config['defaults']['error_rate'] === 0.001);
    verify($config['drivers']['memory']['max_store_bytes'] === 33554432);
    $partial = in_array($mode, ['cached', 'partial'], true);
    verify($config['defaults']['capacity'] === ($partial ? 777 : 100000));
    verify($config['drivers']['memory']['max_filters'] === ($partial ? 2 : 1024));
    verify(Bloom::names() === []);
    $manager = $app->make(Lookup::class)->bloom;
    verify($manager === Bloom::getFacadeRoot());
    if (! $partial) {
        foreach (['redisbloom'] as $driver) {
            $settings = $config;
            $settings['default'] = $driver;
            $testManager = new BloomManager($app, $app->make(DriverRegistry::class), new Configuration($settings));
            rejects(UnsupportedCapability::class, fn () => $testManager->createScalable('unsupported'));
        }
    }
    verify($app->make(FilterStore::class) === $manager->defaultStore()->store());
    verify($manager->driver('memory') === Bloom::driver('memory'));
    foreach (['file', 'database', 'redis', 'redisbloom'] as $key) {
        if (! isset($config['drivers'][$key])) {
            continue;
        }
        $settings = $config;
        $settings['default'] = $key;
        $unsupported = new BloomManager($app, $app->make(DriverRegistry::class), new Configuration($settings));
        rejects(UnsupportedCapability::class, fn () => $unsupported->createCounting('unsupported'));
    }
    $counting = Bloom::createCounting('counter', ['counter_bits' => 4]);
    $counting->addMany([1, 1]);
    $counting->removeKnownPresent(1);
    verify($manager->driver('memory')->open('counter')->mightContain(1));
    $console = $app->make(Kernel::class);
    verify($console->call('bloom:info', ['name' => 'counter', '--json' => true]) === 0);
    $row = json_decode($console->output(), true, flags: JSON_THROW_ON_ERROR)['data'];
    verify($row['type'] === 'counting' && $row['occurrences'] === 1 && $row['counter_bits'] === 4 && $row['requested_capacity'] === $config['defaults']['capacity']);
    Bloom::delete('counter');
    rejects(StaleFilterHandle::class, fn () => $counting->removeKnownPresent(1));
    $layered = Bloom::createScalable('layered', ['capacity' => 1]);
    $layered->addMany(range(1, 10));
    verify($manager->driver('memory')->open('layered')->mightContain(10));
    $console = $app->make(Kernel::class);
    verify($console->call('bloom:info', ['name' => 'layered', '--json' => true]) === 0);
    $data = json_decode($console->output(), true, flags: JSON_THROW_ON_ERROR)['data'];
    verify($data['layer_count'] === 4 && ! isset($data['hashes']));
    Bloom::clear('layered');
    rejects(StaleFilterHandle::class, fn () => $layered->add(1));
    Bloom::delete('layered');
    rejects(FilterNotFound::class, fn () => Bloom::filter('users'));
    rejects(FilterNotFound::class, fn () => Bloom::open('users'));
    rejects(FilterNotFound::class, fn () => Bloom::delete('users'));
    verify(! Bloom::exists('users'));
    Bloom::create('users')->add('a');
    verify($manager->open('users')->mightContain('a'));
    $first = Bloom::filter('users');
    verify($first->info()->supports(Capability::Clear));
    verify(Bloom::getOrCreate('users')->mightContain('a'));
    rejects(FilterAlreadyExists::class, fn () => Bloom::create('users'));
    rejects(IncompatibleConfiguration::class, fn () => Bloom::getOrCreate('users', ['capacity' => 123]));
    rejects(InvalidArgumentException::class, fn () => Bloom::rebuild('users', [1, null]));
    verify($first->mightContain('a'));
    Bloom::clear('users');
    rejects(StaleFilterHandle::class, fn () => $first->add(1));
    $before = Bloom::open('users');
    verify(! $before->mightContain('a'));
    Bloom::rebuild('users', (static function (): Generator {
        yield 4;
        yield 5;
    })());
    rejects(StaleFilterHandle::class, fn () => $before->check(1));
    verify(Bloom::open('users')->mightContainMany([4, 5]) === [true, true]);
    Bloom::delete('users');
    verify(! Bloom::exists('users'));
    rejects(InvalidFilterName::class, fn () => Bloom::create('a.b'));
    rejects(InvalidConfiguration::class, fn () => Bloom::driver('absent'));
    rejects(InvalidConfiguration::class, fn () => Bloom::create('bad', ['capacity' => '1']));
    rejects(InvalidConfiguration::class, fn () => Bloom::create('bad', ['driver' => 'memory']));

    if ($partial) {
        $named = Bloom::getOrCreate('users');
        verify($named->info()->options->capacity === 42);
        verify(Bloom::driver('primary')->exists('users') && ! Bloom::driver('memory')->exists('users'));
        $named->add(99);
        $secondary = Bloom::driver('secondary')->create('users', ['capacity' => 33]);
        verify($secondary->info()->options->capacity === 33 && $secondary->info()->options->errorRate === 0.01);
        verify(! $secondary->mightContain(99));
        rejects(MemoryLimitExceeded::class, fn () => Bloom::driver('secondary')->create('more'));
        foreach (['0', '1', '01'] as $i => $name) {
            verify(Bloom::driver('primary')->create($name)->info()->options->capacity === 10 + $i);
        }
        verify(Bloom::driver('primary')->names() === ['users', '0', '1', '01']);
        verify(Bloom::create('Users')->info()->options->capacity === 777);
        verify(Bloom::names() === ['Users']);
        $calls = 0;
        $app->make(DriverRegistry::class)->extend('example', static function ($application, array $settings) use (&$calls) {
            verify($application instanceof Application && in_array($settings['label'], ['a', 'b'], true));
            $calls++;

            return new MinimalStore;
        });
        verify($calls === 0);
        $custom = Bloom::driver('custom');
        rejects(UnsupportedCapability::class, fn () => $custom->createCounting('no'));
        rejects(UnsupportedCapability::class, fn () => $custom->createScalable('no'));
        $custom->create('abc')->add('x');
        verify(Bloom::driver('custom')->open('abc')->mightContain('x') && $calls === 1);
        rejects(FilterNotFound::class, fn () => Bloom::driver('other')->open('abc'));
        verify($calls === 2);
        foreach ([fn () => $custom->clear('abc'), fn () => $custom->delete('abc'), fn () => $custom->rebuild('abc', []), fn () => $custom->names(), fn () => $custom->exists('abc')] as $op) {
            rejects(UnsupportedCapability::class, $op);
        }
        rejects(InvalidConfiguration::class, fn () => Bloom::extend('example', fn () => new MemoryStore));
        rejects(InvalidConfiguration::class, fn () => Bloom::extend('memory', fn () => new MemoryStore));
    }

    $old = Bloom::getOrCreate('old');
    $old->add(7);
    if ($partial) {
        Bloom::delete('Users');
    }
    $manager->driver('memory')->createScalable('scoped');
    $app->forgetScopedInstances();
    rejects(FilterNotFound::class, fn () => Bloom::open('scoped'));
    verify(Bloom::getFacadeRoot() !== $manager);
    verify(! Bloom::exists('old'));
    $fresh = Bloom::create('old');
    $old->add(8);
    verify(! $fresh->mightContain(8));
    verify($app->make(FilterStore::class) === Bloom::defaultStore()->store());
    if ($partial) {
        rejects(FilterNotFound::class, fn () => Bloom::driver('custom')->open('abc'));
        verify($calls === 3);
    }

    if ($mode === 'default') {
        $manual = new Application(getcwd());
        $manual->instance('config', new Repository);
        $manual->register(BloomServiceProvider::class);
        Facade::setFacadeApplication($manual);
        verify(! Bloom::exists('old'));
        Bloom::create('manual')->add(4);
        verify($manual->make(BloomManager::class)->open('manual')->mightContain(4));
        Facade::setFacadeApplication($app);
        verify(! Bloom::exists('manual'));
        $invalid = [
            null,
            ['unknown' => 1],
            ['default' => false],
            ['default' => 'absent'],
            ['defaults' => null],
            ['defaults' => ['capacity' => 0]],
            ['defaults' => ['error_rate' => NAN]],
            ['drivers' => []],
            ['drivers' => ['memory' => []]],
            ['filters' => ['bad' => ['foo' => 1]]],
            ['filters' => ['bad' => ['driver' => null]]],
            ['filters' => ['bad' => null]],
            ['drivers' => ['memory' => ['driver' => 'missing']]],
            ['drivers' => ['memory' => ['driver' => 'memory', 'extra' => 1]]],
            ['drivers' => ['memory' => ['driver' => 'memory', 'max_filters' => false]]],
            ['drivers' => ['memory' => ['driver' => 'memory', 'max_store_bytes' => -1]]],
        ];
        foreach ($invalid as $bad) {
            $app['config']->set('bloom', is_array($bad) ? $bad + $config : null);
            $app->forgetScopedInstances();
            rejects(InvalidConfiguration::class, fn () => Bloom::names());
        }
        $routed = $config;
        $routed['default'] = 'alternate';
        $routed['drivers'] = ['alternate' => ['driver' => 'memory']];
        $app['config']->set('bloom', $routed);
        $app->forgetScopedInstances();
        Bloom::create('routed')->add(11);
        verify($app->make(FilterStore::class)->open(new FilterName('routed'))->mightContain(11));
        rejects(InvalidConfiguration::class, fn () => Bloom::driver('memory'));
        $config['drivers']['test'] = ['driver' => 'retry'];
        $config['drivers']['broken'] = ['driver' => 'wrong'];
        $app['config']->set('bloom', $config);
        $app->forgetScopedInstances();
        Bloom::extend('wrong', fn () => new stdClass);
        rejects(InvalidConfiguration::class, fn () => Bloom::driver('broken'));
        $attempt = 0;
        Bloom::extend('retry', static function () use (&$attempt) {
            $attempt++;
            if ($attempt === 1) {
                return Bloom::driver('test')->store();
            }
            if ($attempt === 2) {
                throw new DomainException('factory failure');
            }

            return new MemoryStore;
        });
        rejects(InvalidConfiguration::class, fn () => Bloom::driver('test'));
        rejects(DomainException::class, fn () => Bloom::driver('test'));
        verify(Bloom::driver('test')->store() instanceof MemoryStore && $attempt === 3);
    }
    echo $checks.' checks. Verified '.$mode.' Laravel '.$app->version().' PHP '.PHP_VERSION.PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, (string) $error);
    exit(1);
}
