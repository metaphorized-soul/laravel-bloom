# ADR 3 — One object per memory generation

Accepted for The package. A name can be deleted and recreated with identical configuration. Comparing names, options or resettable counters would let stale writers reach a new filter.

MemoryStore owns an insertion-ordered registry of MemoryGeneration objects. MemoryFilter holds weak references and checks availability before delegating each operation. Retirement disconnects the engine even if a generation object survives temporarily. A recreated name always gets a new object. No static state or cycles between handles and the store are required.

Use per-generation write exclusion and budget a private replacement during rebuild. This trades temporary memory and write availability for uninterrupted old-generation reads and failure rollback. A callback cannot acknowledge a same-filter write during the rebuild. A distributed backend will need its own atomic publication protocol.

FilterDiscovery keeps enumeration optional. Keep lifecycle contracts separate and keep portable statistics specific to supported handles. Future native engines need only the applicable high-level contracts.
