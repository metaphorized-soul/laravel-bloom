# Contributing

Use 64-bit PHP 8.2 or later, Composer 2 and Python 3.11+ for reference tests. From a source checkout run `composer install`, `composer check`, `composer test:unit`, `composer test:contract` and `python tools/release/docs.py`. Use `composer format` for Pint. Keep strict types, framework-free Core and optional dependencies. The source repository includes tools/integration/run.sh for isolated full and corrective suites. Use Docker on Linux or Ubuntu in WSL. Never point destructive tests at shared services.

Report reproducible steps, version details, driver and sanitized expected versus actual results. Include deterministic regression tests for changes. Explain public compatibility, persistent formats, driver behavior, statistical assumptions and documentation impact in pull requests. Keep unrelated changes separate. Follow [security reporting](SECURITY.md) for vulnerabilities.
