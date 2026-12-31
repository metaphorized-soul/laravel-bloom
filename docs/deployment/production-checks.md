# Production checks

Start with [deployment and reconciliation](environments.md). Use a 64-bit PHP 8.2–8.5 runtime with xxh64, a Composer autoloader and a private storage namespace. A plain PHP application can install the package dependencies on a build machine and deploy the vendor tree. Running the memory or file driver needs neither a shell, Docker, Laravel, Redis nor a queue.

## Choosing storage

* On a shared host, choose a private local directory only when locking, fsync and same-directory file replacement work reliably. Test the actual PHP worker account. Keep the directory outside the document root. A process holding the destination file without delete sharing can cause Windows error 5. Release the external handle and verify the published state. Never erase head or promote pending to work around this. Network filesystems need separate qualification.
* For PHP and MySQL use PDO MySQL, InnoDB and a dedicated idle primary connection. Install the [schema](../reference/database.md#transactional-database-storage) once during maintenance. Keep application transactions separate. A failed commit can already be visible. Discard an uncertain connection, open on the primary and verify the authoritative generation.
* Start small under low memory. A scalable filter with capacity 1000 and max_layers 3 passed local 16 MiB checks. The default layer reservation for that capacity can exceed this budget. Measure with your framework loaded. PHP memory limits exclude caches and server working sets.
* Ordinary Redis enforces 2 MiB including control and directory pages. Do not split an existing filter silently. Select file or SQL within their configured budgets, or explicitly partition before loading with a stable routing function and a separately maintained checkpoint. Native RedisBloom has different sizing and no counting semantics. Small native filters can exceed their requested error rate. Validate with real workloads.
* Use dedicated nonpersistent Redis connections. Disable automatic retries, codecs and pipelines. A primary restart or failover can lose both writes and receipts. Check the checkpoint before resuming dispatch. A missing scope is unavailable.

## Counting retries

The built-in persistent counting handles expose `[$meta, $stats] = $filter->countingSnapshot();`. The revision and counters come from one control read. The integrity indicator covers that control state only. Run the store's verify method for a full scan.

Save the complete token from operationId with the typed value, direction, filter and generation before dispatch. A retained matching receipt can replay even when its original issue sequence is older than oldest_eligible_issue. That field is the earliest revision at which a **missing** operation may still be accepted on the current continuous history. It changes with every commit. A diagnostic read cannot reserve a place in the window.

The 32nd later successful mutation evicts a receipt. At a constant 1, 10, 100 or 1000 mutations per second this gives roughly 32 seconds, 3.2 seconds, 320 ms or 32 ms after commit. Dispatch delay also matters. A never-dispatched token can expire. Record the durable business event first and issue its filter token once the worker is ready. Persist that token before the first attempt. Concurrent workers must coordinate the same event. Keep the external outbox and applied checkpoint longer than the longest retry delay.

After IndeterminateMutation retry only the same token against verified continuous authoritative state. On expiry, generation change or uncertain restore, stop dispatch and reconcile the ledger or rebuild at a known checkpoint. Never reissue under a new token merely because a queue job timed out. A real removal must consume exactly one independently authorized outstanding occurrence. See the [outbox example](../reference/storage-formats.md#persistent-counting-filters).

In long-running workers release handles at scope boundaries, re-resolve after replacement and discard failed connections. Keep destructive confirmations tied to the opened generation. Avoid logging tokens, raw values and connection details.

## File contention and diagnostics

A reader and all publishers in a scope share a lock. The acquisition deadline bounds waiting on contention subject to OS scheduling. It cannot bound flush time or guarantee FIFO admission. Even eight writers can exceed five seconds on busy local storage. Serialize high-volume writes per scope, limit concurrent jobs and monitor wait and sync tails. Separate independent scopes only with a consistent routing plan. A LockTimeout before acquisition publishes nothing for that operation. After a lost publication acknowledgement, reconcile first or replay the original counting operation with its original token.

Built-in persistent counting handles implement CountingSnapshot. Read countingSnapshot() for metadata and statistics from one revision. A custom PersistentCountingFilter may implement this optional interface. Without it, command diagnostics label the snapshot as separate reads. Treat those figures as observations that may straddle a mutation.

### Choosing a file workload

For shared hosting, start with a single writer and a small local filter. In PHP-FPM cap simultaneous publishers per scope, start with two to four and measure wait and sync latency. Serialize queued writes per scope where practical. On a VPS with sustained parallel writes, benchmark SQL or ordinary Redis with a dedicated connection. A different filter name in one scope still uses the same lock. Treat 8 and 16 writer results as machine-specific characterization.

Polling varies between attempts and becomes more frequent for older waiters. There is no FIFO promise. Timeout does not interrupt a synchronous write already underway. Keep retries bounded and preserve counting operation identity. IndeterminateMutation reason expired means a missing receipt outside the 32-commit window. It says nothing about whether the original mutation committed. Future and sequence_limit also need reconciliation. Unknown, especially with an underlying storage failure, must never be interpreted as expiry.
