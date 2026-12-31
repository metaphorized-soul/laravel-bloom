# Shared hosting

Check the web PHP runtime and CLI both use 64-bit PHP with the required extensions. With SSH use the [installation steps](installation.md) inside the project. Without SSH, resolve the application locally on a matching platform, run `composer install --no-dev --optimize-autoloader` against its lock, then upload the application including vendor. Keep everything except the public entry point outside the web root. Check platform requirements on the target when possible.

Choose a local absolute private directory. Grant the PHP account only the directory traversal, read, write and rename rights it needs. Test file creation, locking and atomic replacement under the web account. Check disk quota and memory_limit including staging. If the host cannot guarantee local locks, use the host's InnoDB MySQL or MariaDB service with a dedicated connection. PDO SQLite needs a writable private file and parent directory for journals.

Laravel defaults work without publishing settings. Select file in application configuration for cross-request storage and rebuild the config cache. No Redis daemon, SSH session or worker is needed at runtime. See [capacity](capacity-planning.md).
