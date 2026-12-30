# Operating Laravel Bloom

See [portable scalable creation, flags and JSON](scalable-persistence.md) for bloom:create --scalable and bloom:info --layers.

Follow the [local Composer installation and discovery steps](laravel-integration.md). Laravel discovers the provider. If discovery is disabled register `SunnyNath\Bloom\Laravel\Providers\BloomServiceProvider` manually. Only the console registers commands. Listing commands, asking for help and caching configuration do not open a Bloom store. The standalone PHP API needs neither Artisan nor Laravel.

## Start with private local storage

On a shared host choose a private absolute local path outside the web root, with reliable locks and atomic rename. The default file path is under Laravel storage. See [file deployment requirements](filesystem-driver.md). With CLI access run these in the consuming project.

```sh
php artisan list bloom
php artisan bloom:create --help
php artisan bloom:doctor --driver=file
php artisan bloom:create users --driver=file --capacity=100000 --error-rate=0.001
php artisan bloom:add users john@example.com --driver=file
php artisan bloom:add users 42 --type=int --driver=file
php artisan bloom:check users 42 --type=int --driver=file --json
php artisan bloom:list --driver=file
php artisan bloom:info users --driver=file
```

Without a shell, deploy Composer dependencies from a build machine. Use application code with the same configured store. Run creation once as a controlled deployment operation. Open an existing filter for normal queries.

```php
use SunnyNath\Bloom\Laravel\Facades\Bloom;

$store = Bloom::driver('file');
$store->create('users', ['capacity' => 100000, 'error_rate' => 0.001]);
$store->open('users')->add(42);
$result = $store->open('users')->check(42);
$names = $store->names();
```

Handle exceptions and unknown results by consulting authoritative data. Keep control operations out of public routes. For standalone PHP use [the store contracts](public-api.md) with FilterName and FilterOptions objects.

## Reference

Every command supports `--driver=NAME` and `--json`. Use the key in `bloom.drivers`, including custom names. The implementation is the entry's driver field. Without an override, commands with a name use its configured route, then the default. List and doctor use the default. Explicit store selection retains the configured filter sizing defaults. The scoped manager exposes the same configuration snapshot through `configuration()`. Names start with an ASCII alphanumeric and use up to 64 ASCII alphanumerics, underscores or hyphens.

| Command | Arguments and additional options | Behavior |
| --- | --- | --- |
| bloom:list | none | Sorted catalogue names only. A driver without discovery returns unsupported. |
| bloom:create | NAME [--capacity=N] [--error-rate=P] | Create once. Existing names fail intact. |
| bloom:info | NAME | Read requested sizing, handle capabilities and available statistics. |
| bloom:add | NAME VALUE [--type=string\|int] | Insert one value. Changed means the driver reported a change. Unchanged cannot prove duplication. |
| bloom:check | NAME VALUE [--type=string\|int] | Open and check. No implicit creation. |
| bloom:clear | NAME [--force] | Replace one generation with an empty one. |
| bloom:delete | NAME [--force] | Retire one named filter. |
| bloom:doctor | none | Diagnose the selected store without provision or write probes. |

Capacity must be a canonical positive PHP integer. Probability accepts decimal or scientific notation, subject to existing sizing and storage budgets. Portable rates start at 1e-9 and are below 1. Native rates range from 1e-9 through 0.5 with a default capacity ceiling of one million. Configure scaling and expansion in the native driver entry.

Both value commands default to literal bytes. Quote whitespace and empty strings. Integer mode accepts canonical signed decimal PHP integers including zero, without leading plus signs, padding or negative zero. String `1` and integer `1` use distinct typed-v1 encodings. A probabilistic positive is still possible for either. Use `--` before positional values beginning with a dash. Use `--stdin` **instead of VALUE** for arbitrary bytes, NULs or sensitive data. The limit is 1 MiB and trailing newlines are included. No base64 or hex decoding takes place. Avoid passing secrets via argv, shell history or application event listeners.

```sh
php artisan bloom:add users --driver=file --stdin < private-value.bin
php artisan bloom:check users --driver=file --stdin --json < private-value.bin
```

Memory lasts only within one application scope. Each independent invocation starts fresh. A successful memory create cannot populate a later command. Use the PHP API within a worker scope or explicitly select a persistent driver.

## Confirmation and concurrent changes

```sh
php artisan bloom:clear users --driver=file
php artisan bloom:delete users --driver=file
```

Review the displayed store and name. Only y or yes confirms. Empty input refuses. JSON and noninteractive mode refuse without explicit `--force`. For a controlled maintenance window an example is `php artisan bloom:clear users --driver=file --force --json`.

Both commands retain the original handle through confirmation and call [ConditionalLifecycle](filter-lifecycle.md#conditional-clear-and-delete) on that exact store. Force skips only the prompt. Replacement or deletion invalidates the handle. Exit 1 with stale means obtain fresh operator approval. A same-generation insertion can be ordered before the clear or delete and be erased. A write racing file preparation can produce conflict. No command adopts a new generation or automatically retries. No lock is held across a prompt. Custom drivers without this optional capability receive unsupported even with force. Existing name-based PHP methods retain their semantics.

## Automation

| Exit | Meaning |
| --- | --- |
| 0 | Operation completed, possibly present, or doctor without FAIL |
| 1 | Missing, unavailable, unknown outcome, duplicate creation, unsupported operation, failed check or refusal |
| 2 | Invalid command input or configuration |
| 3 | Successful check with DefinitelyAbsent |

JSON mode writes one schema 1 object to stdout. Do not merge stderr or use quiet mode. Framework startup, top-level parsing and external application diagnostics are outside this protocol. Errors inside the command use fixed messages and never include exception text or membership inputs. Names and store identifiers are public operational metadata. Invalid names including malformed UTF-8 are rejected. Values can contain arbitrary bytes. Unresolved fields are null.

```json
{"schema":1,"command":"bloom:check","success":true,"driver":"file","implementation":"file","name":"users","data":{"result":"DefinitelyAbsent"},"warnings":[],"error":null}
```

```json
{"schema":1,"command":"bloom:info","success":false,"driver":"file","implementation":"file","name":"users","data":{},"warnings":[],"error":{"code":"missing","message":"Filter not found."}}
```

Other error codes include invalid_arguments, invalid_name, invalid_configuration, exists, unsupported, stale, conflict, refused, diagnostic_failed and operation_failed. A storage error during a write may leave an uncertain outcome. Reconcile before retrying.

Portable info reports bitmap bytes excluding metadata, usable bits, hash count, occupied bits and fill ratio. Estimated rates describe the sizing model at capacity and conditional probability at observed occupancy. Native info exposes server capacity, bytes, item counter, subfilter count and expansion (0 disables scaling). Requested settings are separate. Unavailable statistics are omitted. Neither driver reports exact unique cardinality or total submissions. [Small native filters can exceed the requested rate](redisbloom.md#observed-small-filter-accuracy).

## VPS and managed services

Publish configuration with `php artisan vendor:publish --tag=bloom-config` if needed. Review [named store configuration](laravel-configuration.md) and refresh cached configuration after changes. Install only dependencies for selected stores.

* For [database](database.md) configure PDO and a dedicated primary. Review the connection and table prefix, publish with `php artisan vendor:publish --tag=bloom-migrations`, inspect the forward-only migration, then run `php artisan migrate` during deployment. Without shell access provision once with DatabaseSchema::install as documented.
* For [standard Redis](redis.md) configure a supported PhpRedis or Predis client on a dedicated primary with no eviction. For [native RedisBloom](redisbloom.md) configure the bloom_primary connection and verify command support. Keep namespaces isolated.

```sh
php artisan bloom:doctor --driver=database --json
php artisan bloom:create accounts --driver=database
php artisan bloom:doctor --driver=redis
php artisan bloom:create sessions --driver=redis
php artisan bloom:doctor --driver=redisbloom
php artisan bloom:create visitors --driver=redisbloom --capacity=100000
```

Doctor includes PHP version, integer width and checks. PASS means the named observation succeeded, WARN flags a limitation, FAIL requires investigation and UNKNOWN was unverified. For example, a missing file directory gives directory UNKNOWN and writes UNKNOWN. Check the private path and permissions. A writable hint proves neither lock nor publication safety. Database catalogue checks exercise a transaction and guard, without proving page integrity. Verify migration and primary access on failure. Redis checks exercise the driver catalogue and native command probe where applicable. INFO memory may return UNKNOWN under ACLs. Verify noeviction with the operator. No CONFIG privilege is requested. Custom factories are left unexecuted. Doctor assumes trusted application boot and connection hooks. It cannot certify writes, persistence or source freshness.


### Registration and preflight

A valid but unregistered implementation (including case mismatches) gives registration FAIL, configuration FAIL and diagnostic_failed (exit 1). Missing configured names or malformed identifiers give invalid_configuration (exit 2). Registered custom implementations show registration PASS and custom_store UNKNOWN. No custom factory is called. BloomManager::isRegistered accepts the implementation identifier.

For built-ins, check pdo_driver or redis_client before debugging connectivity. A failed native_commands probe indicates missing required commands. A failed connection may also mean restricted access. A schema or schema_or_catalogue failure calls for checking provisioning, version and visibility. Only specific exception types and SQL states narrow the cause. Malformed metadata may give catalogue_integrity FAIL. Unknown writes remain untested.

Doctor checks ordinary SQLite paths before resolving PDO. A missing path, a connection URL or an explicit SQLite write override that cannot be safely verified fails the path check. Use an existing local database path. Filesystem changes between inspection and connection, application boot code, custom connection hooks and connection-specific initialization such as pragmas remain outside this guarantee.
