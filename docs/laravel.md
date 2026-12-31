# Laravel

Follow the [installation guide](installation.md) to choose a maintained framework version. Laravel 10 and 11 are covered for historical compatibility only. Composer discovery loads `SunnyNath\Bloom\Laravel\Providers\BloomServiceProvider`. When discovery is disabled register that class in the application's provider list (typically config/app.php on Laravel 10 or bootstrap/providers.php on newer skeletons). Import `SunnyNath\Bloom\Laravel\Facades\Bloom`. No global alias is necessary. Inject `SunnyNath\Bloom\Laravel\BloomManager` into services. Use [the facade example](../README.md#laravel) inside a booted application.

Publish optional settings and rebuild the config cache after edits.

```sh
php artisan vendor:publish --tag=bloom-config
php artisan config:cache
php artisan list bloom
php artisan config:clear
```

For a new database deployment configure a dedicated connection first. Publish `php artisan vendor:publish --tag=bloom-migrations`, inspect the generated migration and run `php artisan migrate` through the normal deployment process. Do not also run standalone schema installation. See [SQL setup](reference/database.md#transactional-database-storage) for multiple connections and prefixes.

Resolve named stores with `Bloom::driver('file')` or `Bloom::driver('database')`. Declaration does not populate a filter. Create once during provisioning, then open it explicitly on later requests. Re-resolve scoped dependencies between jobs. See [worker lifetime](reference/laravel.md#laravel-scope-and-ownership) and [extensions](reference/extensions.md#driver-extensions).
