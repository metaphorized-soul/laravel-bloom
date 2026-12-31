# Quick start

Run the [complete example](../README.md#quick-start). It creates an empty named memory filter, then adds two distinct keys. A second MemoryStore starts independently. Use the same store and the same value types on both sides of a lookup.

For persistent use, choose a [driver](driver-selection.md), provision storage once, populate from an authoritative snapshot and record the source checkpoint. Only then enable negative lookups. Follow the [standalone lifecycle](standalone-php.md) or [Artisan walkthrough](artisan.md).
