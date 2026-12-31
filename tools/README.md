# Development and release tools

Run these commands from the repository root in a trusted checkout. Git and Composer exclude this directory from distribution archives.

## Local checks

Use Git, Python 3.11+, 64-bit PHP 8.2+ with `xxh64` and Composer 2. Run `composer install` first. Keep Python assertions enabled.

```sh
python tools/release/docs.py
python tools/release/api.py
python tools/integration/test_audit.py
```

- `docs.py` checks links, PHP snippets and sizing examples in the root and `docs/`. Add `--inventory` for individual results.
- `api.py` prints a JSON inventory for compatibility review. It includes internal declarations.
- `test_audit.py` checks the dependency audit classifier. CI runs `audit.py` against prepared consumers. Keep the Laravel and Predis fixtures isolated from application dependencies. See the [fixture policy](integration/README.md#interpretation).

## Distribution checks

Use a clean checkout with full Git history, ZIP support and network access for Composer. The first command builds Git and Composer ZIPs from the working tree and compares file manifests. The others install a ZIP in a temporary project and check a counting filter created by a historical revision.

```sh
python tools/release/archive.py .build/dist
python tools/release/consumer.py .build/dist/sunnynath-laravel-bloom-composer-dist.zip
python tools/release/upgrade.py .build/dist/sunnynath-laravel-bloom-composer-dist.zip
```

For a fresh Laravel consumer, append `12 --fresh` or `13 --fresh` to the consumer command on Linux with a compatible PHP version. These checks use the local ZIP. Use a separate empty project for a public Packagist install.

## Integration tests

See the [Linux and WSL setup guide](integration/README.md) for Docker Compose requirements, suite selection and cleanup. Start with a smoke test. The independent restart test reuses the PHP 8.4 image and checks Redis recovery with and without saved data.

```bash
bash tools/integration/run.sh --smoke
bash tools/integration/restart.sh
```

The [release workflow](../.github/workflows/release-check.yml) runs `--corrective` for targeted failure cases and `--full` for the integration matrix. Keep generated logs private.
