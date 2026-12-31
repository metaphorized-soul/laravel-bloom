# ADR 1 — One installable core

Accepted for The package. Standalone consumers need no framework or external services. Keep one PSR-4 library and isolate optional adapters. The maintenance cost is explicit dependency checks when loading future integrations.

Filter unifies membership and metadata. FilterStore binds creation and resolution to one scope, avoiding ambient tenant state. Separate clear, delete and rebuild contracts let read/write backends omit administration. Capability flags support discovery without probing by destructive calls. ValueEncoder keeps domain normalization outside algorithms.

Portable algorithms will use bit storage. Native engines implement membership directly because the server owns sizing and hashing. Sharing high-level outcomes permits common tests without implying wire compatibility. Defer algorithm identifiers, persistent version objects and health interfaces until their invariants have consumers.
