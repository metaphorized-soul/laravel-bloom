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
            /** @var array{default:mixed,defaults:array<string,int|float>,drivers:array{memory:array<string,int|string>},filters:array{}} $base */
            $base = require self::CONFIG;
            $merged = $overrides + $base;
            if (is_array($merged['defaults'])) {
                $merged['defaults'] += $base['defaults'];
            }
            // Explicit driver maps replace the list. Only the built-in memory entry inherits its fields.
            if (is_array($merged['drivers']) && is_array($merged['drivers']['memory'] ?? null)) {
                $memory = $merged['drivers']['memory'];
                if ($memory !== [] && ($memory['driver'] ?? 'memory') === 'memory') {
                    $merged['drivers']['memory'] += $base['drivers']['memory'];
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
        $this->publishes([self::CONFIG => $this->app->configPath('bloom.php')], 'bloom-config');
    }
}
