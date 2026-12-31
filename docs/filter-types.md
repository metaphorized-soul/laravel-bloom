# Filter types

Use [standard](standard-bloom.md) for fixed allocation, [scalable](scalable-bloom.md) for bounded growth, [counting](counting-bloom.md) for tracked removals or [native](architecture/redisbloom.md) for server-managed growth. Portable and native structures do not share persistent images.

Keep input identities stable. For example integer 42 and string "42" are distinct. See [typed encoding](architecture/value-encoding.md) and [safety](false-positives.md).
