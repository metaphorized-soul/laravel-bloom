# Shared hosting

Check the web PHP runtime and CLI both use 64-bit PHP with the required extensions. With SSH use the [installation steps](installation.md) inside the project. Without SSH, resolve the application locally on a matching platform, run `composer install --no-dev --optimize-autoloader` against its lock, then upload the application including vendor. Keep everything except the public entry point outside the web root. Check platform requirements on the target when possible.

For one host, check [private directory permissions, quotas and locking](deployment/shared-hosting.md). If reliable local locks are unavailable, consider MySQL or MariaDB with InnoDB on a dedicated primary connection. Local SQLite requires reliable file locking and a private writable parent directory for journals.

Laravel works without publishing configuration. Set `BLOOM_DRIVER=file` for local persistence across requests and refresh cached configuration. The file driver requires no Redis daemon, SSH session or worker at runtime. Check [capacity](capacity-planning.md) before populating the filter.
