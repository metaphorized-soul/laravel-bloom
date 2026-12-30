# Roadmap

BLOOM-001 through BLOOM-009 including the Redis revisions are implemented. Direct filters remain isolated. MemoryStore shares named generations within one scope. Laravel scopes own named stores. FileStore persists membership across cooperating processes.

- BLOOM-001 Foundation and contracts
- BLOOM-002 Mathematical sizing and hashing
- BLOOM-003 Binary bitset and standard Bloom algorithm
- BLOOM-004 Memory driver and lifecycle
- BLOOM-005 Laravel integration
- BLOOM-006 Filesystem driver
- BLOOM-007 Database driver
- BLOOM-008 Standard Redis driver
- BLOOM-009 Native RedisBloom driver (standalone native tests executed, review pending)
- BLOOM-010 Scalable Bloom filters
- BLOOM-011 Health, rebuilding and synchronisation
- BLOOM-012 Eloquent integration
- BLOOM-013 Artisan administration
- BLOOM-014 Export, import and migration
- BLOOM-015 Counting Bloom filters and extensions
- BLOOM-016 Performance and concurrency
- BLOOM-017 Security and compatibility hardening
- BLOOM-018 Documentation and release
