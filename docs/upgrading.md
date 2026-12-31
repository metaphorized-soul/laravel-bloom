# API stability and upgrades

The planned first stable major covers the documented [public PHP API](reference/extensions.md#public-api), Core contracts, enums, documented value objects and exceptions, filter factories, store construction and lifecycle methods, [extension points](reference/extensions.md#driver-extensions), Laravel manager and facade, configuration keys and documented [command interface](artisan.md). The optional CountingSnapshot contract provides coherent metadata and statistics. Implementations without it can use separate labelled reads.

Treat @internal classes, private helpers, raw page writers, Lua protocols, testing tools and undocumented container wiring as implementation details. Generate a review inventory from a source checkout with `python tools/release/api.py`. Visibility alone is not a support promise.

Use semantic versioning. Patch releases correct compatible behavior. Minor releases can add optional capabilities. Removing a documented method, changing a required signature or token meaning, dropping a supported platform or requiring incompatible stored data needs a major release and migration instructions. Persistent formats carry independent versions. Never reinterpret old bytes silently. Preserve typed encoding, hash profiles and stored dimensions when reopening. Unknown versions must fail explicitly.

Back up the source and current image, test reading the old state in isolation, plan a coordinated rebuild if required and keep a rollback path. Do not assume pre-release snapshots are compatible without fixture verification.
