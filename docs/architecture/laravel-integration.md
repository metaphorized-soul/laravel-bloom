# Laravel integration

See [installation](../installation.md) and [provider registration](../laravel.md).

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
