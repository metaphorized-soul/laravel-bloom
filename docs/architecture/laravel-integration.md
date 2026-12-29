# Laravel integration

## Install this unpublished source

In the consuming application's composer.json add a path repository pointing to the package root. Preserve other repositories. Pin the local version explicitly so installation works regardless of the current branch.

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "../bloom",
            "options": {"versions": {"sunnynath/laravel-bloom": "dev-local"}}
        }
    ]
}
```

Run `composer require sunnynath/laravel-bloom:dev-local` in the consumer. After a future Packagist publication the intended command is `composer require sunnynath/laravel-bloom`. No public release is assumed.

Composer extra.laravel.providers lists SunnyNath\Bloom\Laravel\Providers\BloomServiceProvider. Laravel's normal discovery registers it. Run `php artisan package:discover` to rebuild the manifest. No global facade alias is installed. If discovery is disabled, add `SunnyNath\Bloom\Laravel\Providers\BloomServiceProvider::class` to config/app.php providers for a Laravel 10 skeleton or bootstrap/providers.php for newer skeletons. An application provider may also call `$this->app->register(\SunnyNath\Bloom\Laravel\Providers\BloomServiceProvider::class)`.

## Use inside a request or job

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$users = Bloom::getOrCreate('users');
$users->add('demo@example.org');
$emails = ['demo@example.org', 'another@example.org'];
$results = Bloom::filter('users')->checkMany($emails);
$names = Bloom::names();
```

create and getOrCreate return a Core Filter. open and filter both require an existing name. A missing declaration does not prevent explicit creation. A declaration alone never creates or populates membership. Duplicate creation throws FilterAlreadyExists. Incompatible capacity or probability raises IncompatibleConfiguration. Use check for Membership, or mightContain for a boolean that throws on Unknown. A positive needs verification. A negative applies to the intact populated filter only. Never base uniqueness, authorization or irreversible actions solely on membership.

```php
use SunnyNath\Bloom\Laravel\BloomManager;

final class UserLookup
{
    public function __construct(private readonly BloomManager $bloom) {}

    public function mightContain(string $email): bool
    {
        return $this->bloom->open('users')->mightContain($email);
    }
}
```

Constructor injection and the facade resolve the same manager in one scope. Injecting SunnyNath\Bloom\Core\Contracts\FilterStore returns the default raw typed store, identical to `Bloom::defaultStore()->store()`. Its operations take FilterName and FilterOptions directly and bypass Laravel declarations. Use BloomManager to route names and apply configuration.

exists returns bool. names returns a list of strings for the default or explicitly selected store only. clear, delete and rebuild return void. Optional operations require the corresponding Core interface or throw UnsupportedCapability. Generation changes invalidate old handles. Reopen after clear or rebuild. Missing names raise FilterNotFound. No individual removal exists.

See [configuration](laravel-configuration.md), [lifetime](laravel-lifecycle.md), [extensions](driver-extensions.md) and [tested versions](compatibility.md).
