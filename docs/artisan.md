# Artisan commands

Run these in a fresh disposable Laravel project with the default file route. Only the final two commands destroy data. Reserve this name exclusively for the example.

```sh
php artisan bloom:doctor --driver=file --json
php artisan bloom:create demo16 --driver=file --capacity=1000 --error-rate=0.001 --counter-bits=8
php artisan bloom:add demo16 42 --type=int --driver=file
php artisan bloom:check demo16 42 --type=int --driver=file --json
php artisan bloom:info demo16 --driver=file
php artisan bloom:list --driver=file
php artisan bloom:clear demo16 --driver=file --force
php artisan bloom:delete demo16 --driver=file --force
```

All eight commands accept `--driver=` and `--json`. List and doctor take no name. Other commands require a name. Create defaults to standard, accepts `--capacity=` and `--error-rate=` and supports either `--counter-bits=4|8|16` or `--scalable` on portable stores. Scalable tuning uses `--growth-factor=`, `--tightening-ratio=`, `--max-layers=`, `--max-bytes=` and `--max-layer-bytes=`. Native configuration controls native expansion. Info accepts `--layers` for scalable statistics.

Add and check take a value or `--stdin` (up to 1 MiB) and `--type=string` or `--type=int`. Use stdin for sensitive inputs. JSON suppresses prompts. Clear and delete require confirmation or explicit `--force` and remain bound to the selected generation. Reconfirm after replacement. Exit 0 indicates success or possible membership, 1 failure or refusal, 2 invalid input or configuration and 3 definite absence. JSON includes success, data, warnings and error. Doctor checks readiness. Use the store's PHP verify method where available for full integrity. There is no generic remove command.

Memory is process-local. Choose persistent storage across invocations. See [detailed command behavior](reference/laravel.md#operating-laravel-bloom).
