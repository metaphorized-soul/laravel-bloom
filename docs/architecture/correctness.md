# Membership guarantees

Memory handles refer to one [generation](filter-lifecycle.md). Deletion, successful replacement or loss of the owning store raises StaleFilterHandle on subsequent use. Reopen explicitly after replacement. Reads during rebuild still reflect the original generation. Same-name writes raise LifecycleConflict until completion. A fresh store cannot infer whether an external record exists.

The local [standard filter](standard-bloom-filter.md) starts empty. Only successful additions set bits. Every acknowledged value remains possibly present while the same instance is intact. Capacity is soft. Additional writes continue without resizing, clearing or dropping values. Saturation makes every valid lookup positive and every further insertion unchanged. See [occupancy](occupancy.md) for how to interpret the metrics.

A reachable backend may lack the requested filter. Existing metadata may identify an incomplete, stale or corrupt generation. Validate readiness and integrity before consulting bits. Track source synchronisation independently by checkpoint. A healthy generation can lag the database.

Filter.check returns Membership. DefinitelyAbsent excludes the encoded value from a healthy, correctly populated filter only. PossiblyPresent means all required positions match, including collisions from other inputs. Unknown covers indeterminate reads. Missing, damaged or unavailable state must yield Unknown or an explicit exception. Both boolean APIs use Membership::mightContain(), mapping absent to false, possible to true and throwing MembershipUnknown for Unknown. Consult authoritative data on uncertainty.

Filter.add returns Insertion. Changed indicates a state change, Unchanged can mean a duplicate or false positive, Unknown means acknowledgement is uncertain. Neither changed bits nor cardinality estimates count distinct database records. Acknowledged insertions must remain possible while the generation stays intact, with consistent encoding and no intervening reset or removal. Standard filters cannot safely delete items because bits are shared. Require a separate removal capability and algorithm-specific safeguards.

addMany and checkMany return zero-based lists of the corresponding outcomes in iteration order, including repeated values and keys. Empty input returns []. Process duplicates in order. mightContainMany returns a boolean list or throws on any unknown. Batches have no portable atomicity guarantee. Use per-item Unknown for ambiguous outcomes. On invalid input, iterator failure or fatal backend error propagate the exception, discard the result list and assume earlier writes may have persisted.

Never rely solely on filters for database uniqueness, payments, transaction idempotency, access control, authentication, ticket redemption, security or irreversible decisions.

For [file storage](filesystem-driver.md) the manifest selects one committed generation. A coordinated write advances revision. A concurrent successful writer prevents a rebuild from committing its older snapshot. Check current identity and every consulted page under the lock. Never substitute a negative on storage exceptions. A failed acknowledgement can be ambiguous. See [recovery](filesystem-recovery.md).

Bloom commits are separate from source transactions. See [reconciliation](../deployment/environments.md) before trusting persistent membership.
