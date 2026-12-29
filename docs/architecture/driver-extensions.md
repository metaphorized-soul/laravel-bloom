# Driver extensions

Register a factory once during application boot. For example, this bounded memory variant demonstrates the contract using the existing store.

```php
use Illuminate\Contracts\Foundation\Application;
use SunnyNath\Bloom\Core\Contracts\FilterStore;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;
use SunnyNath\Bloom\Drivers\Memory\MemoryStoreOptions;
use SunnyNath\Bloom\Laravel\DriverRegistry;

// Inside an application provider's boot method
$this->app->make(DriverRegistry::class)->extend(
    'bounded',
    static function (Application $app, array $settings): FilterStore {
        return new MemoryStore(new MemoryStoreOptions(maxFilters: $settings['limit']));
    }
);
```

Put `'small' => ['driver' => 'bounded', 'limit' => 5]` in bloom.drivers alongside the default. Then call `Bloom::driver('small')->create('users')` using the namespaced facade. Bloom::extend forwards to the same application registry but also resolves the current manager. Prefer DriverRegistry when registering providers.

The factory receives the active application and configured options excluding driver. Validate implementation-specific keys and return a fresh FilterStore per invocation. Do not capture a tenant, scoped service, manager or constructed store. Factories live for the application lifetime and must stay out of cached configuration. Registering redis, file, database or memory again or repeating an implementation raises InvalidConfiguration.

Only successful resolutions are cached per configured name per scope. Recursive resolution of a pending name, unknown implementations and invalid results raise InvalidConfiguration. Exceptions propagate unchanged. Finally releases the guard for retry. Optional interfaces FilterDiscovery, ClearFilter, DeleteFilter and RebuildFilter determine which operations the adapter may call. Drivers should advertise corresponding capabilities in FilterInfo.
