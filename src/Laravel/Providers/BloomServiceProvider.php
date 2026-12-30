<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Laravel\Providers;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Support\ServiceProvider;
use SunnyNath\Bloom\Core\Contracts\FilterStore;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Laravel\BloomManager;
use SunnyNath\Bloom\Laravel\Configuration;
use SunnyNath\Bloom\Laravel\Console\BloomCommand;
use SunnyNath\Bloom\Laravel\DriverRegistry;

final class BloomServiceProvider extends ServiceProvider
{
    private const CONFIG = __DIR__.'/../../../config/bloom.php';

    public function register(): void
    {
        if (! ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached())) {
            /** @var Repository $config */
            $config = $this->app->make(Repository::class);
            $overrides = $config->get('bloom', []);
            if (! is_array($overrides)) {
                throw new InvalidConfiguration('bloom must be an array.');
            }
            /** @var array{default:mixed,defaults:array<string,int|float>,drivers:array<string,array<string,int|string|null>>,filters:array{}} $base */
            $base = require self::CONFIG;
            $merged = $overrides + $base;
            if (is_array($merged['defaults'])) {
                $merged['defaults'] += $base['defaults'];
            }
            // Explicit maps replace the list. Only nonempty matching entries inherit fields.
            if (is_array($merged['drivers'])) {
                foreach ($base['drivers'] as $key => $defaults) {
                    $entry = $merged['drivers'][$key] ?? null;
                    if (is_array($entry) && $entry !== [] && ($entry['driver'] ?? $key) === $key) {
                        $merged['drivers'][$key] = $entry + $defaults;
                    }
                }
            }
            $config->set('bloom', $merged);
        }
        $this->app->singleton(DriverRegistry::class);
        $this->app->scoped(BloomManager::class, static function (Application $app): BloomManager {
            // Laravel 10's container contract predates generic make() return types.
            /** @var Repository $config */
            $config = $app->make(Repository::class);
            /** @var DriverRegistry $registry */
            $registry = $app->make(DriverRegistry::class);

            return new BloomManager($app, $registry, new Configuration($config->get('bloom')));
        });
        $this->app->scoped(FilterStore::class, static function (Application $app): FilterStore {
            /** @var BloomManager $manager */
            $manager = $app->make(BloomManager::class);

            return $manager->defaultStore()->store();
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            foreach (BloomCommand::ACTIONS as $action => $description) {
                $id = 'bloom.command.'.$action;
                $this->app->bind($id, static fn () => new BloomCommand($action, $description));
                $this->commands([$id]);
            }
        }
        $this->publishes([__DIR__.'/../../../database/migrations/2026_01_01_000000_create_bloom_tables.php' => $this->app->databasePath('migrations/2026_01_01_000000_create_bloom_tables.php')], 'bloom-migrations');
        $this->publishes([self::CONFIG => $this->app->configPath('bloom.php')], 'bloom-config');
    }
}
