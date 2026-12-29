# Laravel scope and ownership

The provider registers BloomManager and the default typed FilterStore as scoped bindings. The application owns DriverRegistry, which holds factory definitions only. BloomManager retains resolved BloomStore adapters strongly. Each adapter owns its FilterStore so weak memory handles survive chained calls. The facade disables normal resolved-instance caching and resolves through the current application on every call.

At a Laravel scoped reset the next lookup gets a new manager and fresh built-in stores. Retaining an old manager, adapter or store can keep its old handles usable against the old data. It cannot redirect those handles into the new scope. When the owner is gone, a weak memory handle throws StaleFilterHandle. Never retain scoped objects inside singletons, static variables or long-lived callbacks.

Ordinary PHP-FPM requests do not share membership. Queue workers and Octane must start each job or request with a fresh Laravel scope. Separate workers and deployments have independent state. A custom long-running loop must reset scoped bindings at a safe boundary after work completes. The integration suite calls forgetScopedInstances on real containers. It does not simulate a production Octane server or queue.

One scope may still process multiple tenants. Use an independent `new SunnyNath\Bloom\Drivers\Memory\MemoryStore()` per tenant and release it after work, or select separate trusted, bounded store configurations. Do not route arbitrary tenant names into an unbounded registry. Memory is volatile. Keep authoritative data elsewhere and repopulate explicitly.
