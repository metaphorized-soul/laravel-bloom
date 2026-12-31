# Planning changes

Use the [driver matrix](../driver-selection.md) to check existing capabilities before proposing a change. For a new backend, describe its failure modes, atomicity and recovery guarantees against the [driver contracts](../reference/extensions.md#driver-extensions).

For changes to hashing, encoding or storage, identify which existing images can still be read and how an application would migrate or roll back. Follow the [compatibility policy](../upgrading.md) and include a [verification plan](testing.md).
