#!/usr/bin/env bash
set -euo pipefail
consumer() {
 php tests/Laravel/prepare.php "$1"
 if [[ -f tools/integration/laravel-$1.lock ]]; then
  cp "tools/integration/laravel-$1.lock" ".build/consumer-$1/composer.lock"
 fi
 composer --working-dir=".build/consumer-$1" install --no-dev --no-progress --prefer-dist
 python3 tools/integration/audit.py ".build/consumer-$1" "$1"
 composer --working-dir=".build/consumer-$1" check-platform-reqs --no-dev
 if [[ -f /tmp/bloom-dist.zip ]]; then
  python3 tools/release/consumer.py /tmp/bloom-dist.zip "$1"
 fi
}
preflight() { php tests/RedisBloom/preflight.php; }
case "$1" in
 install)
 php -v
 php --ri redis | grep 'Redis Version'
 composer --version
 mkdir -p .build
 case "$2" in
  --smoke|--core|--laravel|--full|--redis|--redisbloom) composer install --prefer-dist --no-progress;;
  *) composer install --no-dev --prefer-dist --no-progress;;
 esac
 ;;
 smoke) php -n tests/standalone.php; composer test;;
 core)
 python3 tools/integration/test_audit.py
 php -n tests/Counting/reference.php
 php -n tests/Counting/state.php
 php -n -d memory_limit=14M tests/Counting/memory.php
 if [[ $(php -r 'echo PHP_MINOR_VERSION;') == 4 ]]; then php -n tests/Counting/study.php; fi
 php -n tests/Scalable/layout.php
 php -n tests/Scalable/reference.php
 php -n -d memory_limit=10M tests/Scalable/memory.php
 if [[ $(php -r 'echo PHP_MINOR_VERSION;') == 4 ]]; then php -n tests/Scalable/study.php; fi
 composer validate --strict
 composer check-platform-reqs
 composer test
 composer test:unit
 composer test:contract
 composer analyse
 composer format:check
 composer check
 for f in tests/reference*.py tests/*/reference*.py; do python3 "$f"; done
 ;;
 filesystem)
 df -T .
 php -d memory_limit=12M tests/Scalable/pageKeys.php
 python3 tests/Scalable/interrupt.py
 python3 tests/Audit/local.py
 python3 tests/Audit/handles.py
 python3 tests/Audit/disk.py
 python3 tests/Audit/serial.py
 python3 tests/Counting/large.py
 python3 tests/Counting/interrupt.py
 php -d memory_limit=24M tests/Counting/integrity.php
 python3 tests/Counting/races.py file
 python3 tests/Counting/run.py file
 python3 tests/Scalable/run.py file
 python3 tests/reference_file.py
 python3 tests/reference_pages.py
 python3 tests/file_paths.py
 php -n -d memory_limit=16M tests/File/memory.php
 python3 -u tests/file_process.py
 ;;
 database)
 for encoding in UTF-8 UTF-16le UTF-16be; do php -d memory_limit=12M tests/Database/bounded.php "$encoding"; done
 python3 tests/Database/encoding.py
 php tests/Database/encoding.php
 for server in sqlite postgres mysql mariadb; do
  driver=mysql
  if [[ $server == postgres ]]; then driver=pgsql; fi
  if [[ $server != sqlite ]]; then export BLOOM_TEST_DSN="$driver:host=$server;dbname=$BLOOM_TEST_USER"; fi
  echo "$server"
  if [[ $server != sqlite ]]; then
   BLOOM_AUDIT_DISPOSABLE=yes php tests/Audit/connection.php "$server"
   BLOOM_AUDIT_DISPOSABLE=yes python3 tests/Audit/deadlock.py "$server"
  fi
  python3 tests/Counting/races.py "$server"
  python3 tests/Counting/run.py "$server"
  python3 tests/Scalable/run.py "$server"
  php tests/Database/engine.php
  python3 -u tests/database_process.py
 done
 ;;
 clients)
 mkdir -p .build/redis8
 cp tools/integration/predis/composer.{json,lock} .build/redis8/
 composer --working-dir=.build/redis8 install --no-progress --no-plugins --no-scripts
 python3 tools/integration/audit.py .build/redis8 predis
 ;;
 redis)
 php -r 'require "tests/Redis/bootstrap.php";$r=redisClient();echo $r->info("server")["Server"]["redis_version"].PHP_EOL;ensure($r->info("memory")["Memory"]["maxmemory_policy"]==="noeviction");'
 if [[ $2 == ordinary ]]; then php tests/RedisBloom/absence.php; else preflight; fi
 BLOOM_AUDIT_DISPOSABLE=yes php tests/Audit/redis.php "$2"
 for client in predis phpredis; do BLOOM_REDIS_CLIENT=$client python3 tests/Counting/races.py "$client"; BLOOM_REDIS_CLIENT=$client python3 tests/Counting/run.py "$client"; BLOOM_REDIS_CLIENT=$client python3 tests/Scalable/run.py "$client"; BLOOM_REDIS_CLIENT=$client php vendor/bin/phpunit tests/Redis/RedisStoreContractTest.php; done
 for f in catalogue engine failures expiration accuracy; do php "tests/Redis/$f.php"; done
 php -d memory_limit=10M tests/Redis/limits.php
 python3 tests/Redis/reference.py
 python3 -u tests/Redis/process.py
 ;;
 eviction)
 php -r 'require "tests/Redis/bootstrap.php";ensure("run_id:".redisClient()->info("server")["Server"]["run_id"]===$argv[1]);echo "Eviction container identity verified\n";' "$3"
 if [[ $2 == redisbloom ]]; then preflight; fi
 BLOOM_REDIS_EVICTION_TEST=private php tests/Redis/eviction.php "$2"
 ;;
 redisbloom)
 preflight
 for f in engine responses faults ownership damage scaling leases fencing; do php "tests/RedisBloom/$f.php"; done
 for client in predis phpredis; do BLOOM_REDIS_CLIENT=$client php vendor/bin/phpunit tests/RedisBloom/RedisBloomStoreContractTest.php; done
 python3 -u tests/Redis/process.py --native
 ;;
 laravel)
 consumer standalone
 php -n tests/Laravel/standalone.php
 case $(php -r 'echo PHP_MINOR_VERSION;') in
  2) majors='10 11 12';;
  3) majors='10 11 12 13';;
  4) majors='11 12 13';;
  5) majors='12 13';;
 esac
 for m in $majors; do
  consumer "$m"
  php tests/Laravel/run.php "$m"
  if [[ -f /tmp/bloom-dist.zip && $m == 12 ]]; then php tests/Laravel/queue.php; fi
  php tools/integration/database.php "$m"
  python3 tests/Laravel/artisan.py "$m"
 done
 php tests/Laravel/provision.php
 composer analyse:laravel
 ;;
 framework)
 preflight
 shift
 for m in "$@"; do
  if [[ ! -f .build/consumer-$m/vendor/autoload.php ]]; then consumer "$m"; fi
  for c in predis phpredis; do
   php tests/Redis/laravel.php "$m" "$c"
   php tests/Redis/laravel.php "$m" "$c" redisbloom
   python3 tests/Laravel/artisan.py "$m" "$c"
  done
 done
 ;;
 accuracy) preflight; php tests/RedisBloom/accuracy.php; php tools/integration/focused.php;;
 extended) preflight; php tests/RedisBloom/accuracy.php --full;;
 benchmark) preflight; php tests/RedisBloom/cost.php --servers;;
 *) exit 2;;
esac
