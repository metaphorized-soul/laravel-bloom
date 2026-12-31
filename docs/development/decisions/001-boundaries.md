# ADR 1 — One installable core

Keep one PSR-4 library with a standalone core. Optional adapters check their own dependencies so applications can use memory filters without Laravel or external services.

Filter unifies membership and metadata. FilterStore binds creation and resolution to one scope, avoiding ambient tenant state. Separate clear, delete and rebuild contracts let read/write backends omit administration. Capability flags support discovery without probing by destructive calls. ValueEncoder keeps domain normalization outside algorithms.

Portable filters use local hashing and packed storage. Native RedisBloom delegates sizing and hashing to the server. Common membership outcomes allow shared contract tests while each backend keeps its own storage format.
