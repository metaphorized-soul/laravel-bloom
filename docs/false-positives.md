# Interpreting membership

A healthy, completely populated generation can exclude a value at its source checkpoint. A positive can also arise when other values set all the required positions. Consult the original database to confirm. Unknown, stale or unavailable state requires an authoritative lookup. The boolean API throws on Unknown. A negative after data loss, an incomplete rebuild, incorrect removal, inconsistent encoding or undetected corruption is unsafe.

Size a standard filter for distinct values. More inserts fill the bitmap and increase the chance of extra lookups. For counting, duplicates increase multiplicity and collision pressure. For scalable filters the total budget is distributed across layers. Real distributions can differ from the model. See [sizing](reference/mathematics.md#subset-bound-v1) and [native observations](reference/redisbloom.md#observed-native-rates).

Use a filter to skip unnecessary cache or database work. Never use it as the sole authority for financial transactions, uniqueness, authentication, authorization, permanent deduplication or irreversible deletion. See [counting safeguards](counting-bloom.md).
