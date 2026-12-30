# Memory lifecycle

- create validates and sizes the options, reserves space, constructs an empty generation and publishes it. A duplicate raises FilterAlreadyExists. open returns a new handle to existing data or raises FilterNotFound. Neither open nor compatible resolution allocates another payload.
- getOrCreate creates only when absent. For an existing name it compares integer capacity and floating target exactly, even if rounding produces the same dimensions. All entries use StandardBloomFilter with typed-v1, xxh64-floyd-v1, subset-bound-v1 and msb0-v1. There is no selectable alternative or raw import. Administrative limits are separate. A mismatch raises IncompatibleConfiguration without replacing data.
- clear publishes an empty replacement with the same options. delete retires the generation and releases active accounting without promising physical erasure. All lifecycle operations require an existing name.
- rebuild streams the caller's complete authoritative replacement into private storage. Repeated inputs use ordinary insertion semantics. Empty input explicitly empties the filter. Source or encoding exceptions propagate and leave the old generation and its handles usable. A successful swap invalidates all prior handles. There is no external database snapshot, replay or background coordination.

## Interleaving

Each registry entry is a unique object. The store marks it busy during replacement and checks identity before publication. Reads, discovery and compatible opens see the current generation. Writes including addMany and nested clear, delete or rebuild on that name throw LifecycleConflict. A callback may catch the conflict and continue. Unrelated filters remain available within shared limits. Finally releases the guard and reservation on both success and failure.

A suspended Fiber retains the busy state and reservation until it unwinds or resumes. This policy covers cooperative PHP interleaving at iterator callbacks, without thread or cross-process atomicity. Keep sources bounded and finish or cancel outstanding work before disposing of a scope.

Batches check the generation at entry, for each item and on completion, including empty inputs and iterator callbacks after the last yield. Earlier writes can stand if the iterator fails. An explicit replacement between items makes the batch stale. No later item reaches the replacement. StaleFilterHandle covers reads, writes, metadata and statistics as well as batches. Reopen the name after successful clear or rebuild. A missing name remains missing until explicitly created.

## Conditional clear and delete

The optional `SunnyNath\Bloom\Core\Contracts\ConditionalLifecycle` contract binds a destructive operation to a handle from the same store instance. It adds no requirement to Filter or FilterStore.

```php
use SunnyNath\Bloom\Core\Contracts\ConditionalLifecycle;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;

if (!$store instanceof ConditionalLifecycle) {
    throw new LogicException('Conditional lifecycle unavailable');
}
$opened = $store->open(new FilterName('users'));
// Obtain approval for this generation.
$store->clearIfCurrent($opened); // or deleteIfCurrent($opened)
```

Built-ins reject foreign or retired handles with StaleFilterHandle. The successful operation also retires its own handle. An integrity or availability fault can take precedence. Existing clear(name) and delete(name) remain name-based. Custom implementations must bind both operations to the original store and generation and compare inside their mutation fence.

| Store | Linearization point |
| --- | --- |
| Memory | Registry swap or removal after owner and published object identity checks, with no intervening user callbacks. |
| File | Exclusive rename of the head or retirement directory. Clear rechecks generation and preparation revision before publication. |
| Database | Transaction commit after checking generation under the write guard. Every permitted retry keeps the same expected generation. |
| Redis bitmap | Final hash publication or field deletion in the script after checking descriptor, catalogue and pages. |
| Native RedisBloom | Catalogue publication or removal within the existing script after matching descriptor and owner. The clear script reserves and publishes atomically with respect to other clients. |

The expectation concerns identity, not a snapshot of all insertions. A completed insertion into that generation before the operation can be removed. Rebuild continues to fence revisions across preparation. No caller should blindly retry an ambiguous outcome. Protect against external rollback and loss of storage using the deployment guidance.
