#!/usr/bin/env bash
# Run from a clean package checkout on Linux.
set -euo pipefail
cd "$(dirname "$0")/../.."
composer install --no-interaction --prefer-dist
mkdir -p .build/redis8
composer --working-dir=.build/redis8 require 'predis/predis:2.3.*' --no-interaction --no-plugins --no-scripts
export BLOOM_REDIS_AUTOLOAD="$PWD/.build/redis8/vendor/autoload.php"
id=''
cleanup() {
    if [[ -n "$id" ]]; then docker rm -f "$id" >/dev/null; id=''; fi
}
trap cleanup EXIT
start() {
    cleanup
    image="$1"
    shift
    BLOOM_REDIS_TEST_PASSWORD=$(openssl rand -hex 32)
    export BLOOM_REDIS_TEST_PASSWORD
    id=$(docker run --rm -d --memory=1g -p 127.0.0.1::6379 "redis:$image" redis-server --save "" --appendonly no --requirepass "$BLOOM_REDIS_TEST_PASSWORD" "$@")
    endpoint=$(docker port "$id" 6379/tcp)
    [[ "$endpoint" =~ ^127\.0\.0\.1:([0-9]+)$ ]]
    export BLOOM_REDIS_PORT="${BASH_REMATCH[1]}"
    for i in {1..30}; do
        if timeout 2 docker exec -e REDISCLI_AUTH="$BLOOM_REDIS_TEST_PASSWORD" "$id" redis-cli ping | grep -qx PONG; then return; fi
        sleep 1
    done
    exit 1
}
start 7.2.7
php tests/RedisBloom/absence.php
start 8.2.3 --maxmemory 32mb --maxmemory-policy volatile-ttl
php tests/RedisBloom/preflight.php
BLOOM_REDIS_EVICTION_TEST=private php tests/Redis/eviction.php redisbloom
start 8.2.3
php tests/RedisBloom/preflight.php
for suite in engine responses faults ownership damage scaling leases fencing; do
    php "tests/RedisBloom/$suite.php"
done
for driver in predis phpredis; do
    BLOOM_REDIS_CLIENT=$driver php vendor/bin/phpunit tests/RedisBloom/RedisBloomStoreContractTest.php
done
python3 tests/RedisBloom/reference_regression.py
python3 -u tests/Redis/process.py --native
major=${LARAVEL_MAJOR:-12}
php tests/Laravel/prepare.php "$major"
composer --working-dir=".build/consumer-$major" install --no-dev --no-interaction
for driver in predis phpredis; do php tests/Redis/laravel.php "$major" "$driver" redisbloom; done
php tests/RedisBloom/cost.php | tee .build/cost.txt
php tests/RedisBloom/accuracy.php "$@" | tee .build/accuracy.csv
