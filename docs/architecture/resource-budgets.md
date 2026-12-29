# MemoryStore budgets

MemoryStoreOptions accepts only positive PHP integers. The immutable limits are available as $store->limits.

| Option | Default | Purpose |
|---|---:|---|
| maxFilterBytes | 8388608 | Same 8 MiB packed payload limit as direct filters |
| maxStoreBytes | 33554432 | 32 MiB for live and pending payloads in one scope |
| maxFilters | 1024 | Bound registry metadata even with tiny payloads |

count() counts active names. activeBytes() sums their exact raw payload lengths. reservedBytes() counts pending creations and replacements. These counters exclude metadata, handles, input iterators, returned lists, retained snapshots, allocator rounding and other stores. The aggregate default fits four maximum payloads, but replacing one requires free room for a second copy.

FilterSizer computes the length before allocation. Compare the request with limit minus active minus reserved before adding to the pending total. MemoryLimitExceeded rejects per-filter, aggregate and count violations. BinaryBitSet still checks its process headroom. A budget cannot guarantee that PHP or the OS can satisfy an allocation.

Creation transfers a successful reservation to active bytes. Clear and rebuild reserve the entire new payload while keeping the existing one active. Successful replacements preserve active bytes because options are unchanged. Failures release reservations in finally. Delete makes the active bytes reusable. Opening handles leaves both counters unchanged. Caller-owned handles and lists need independent application limits.
