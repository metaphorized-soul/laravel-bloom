#!/usr/bin/env bash
# Private loopback only. Reuse the integration images already pinned by run.sh.
set -euo pipefail
cd "$(dirname "$0")/../.."
label=bloom015-$(openssl rand -hex 10)
owner=org.sunnynath.bloom.run=$label
image=$(awk '/^  native:/{f=1} f && /image: redis:/{print $2;exit}' tools/integration/compose.yaml)
[[ "$image" == redis:8*@sha256:* ]]
redis=''
volume=$(docker volume create --label "$owner")
stop() {
 if [[ -n $redis ]]; then
  [[ $(docker inspect --format '{{index .Config.Labels "org.sunnynath.bloom.run"}}' "$redis") == "$label" ]]
  docker rm -f "$redis" >/dev/null
  redis=''
 fi
}
cleanup() {
 stop
 [[ $(docker volume inspect --format '{{index .Labels "org.sunnynath.bloom.run"}}' "$volume") == "$label" ]]
 docker volume rm "$volume" >/dev/null
}
trap cleanup EXIT
start() {
 redis=$(docker run -d --network none --label "$owner" "$@" "$image" redis-server --bind 127.0.0.1 --protected-mode yes --save '' --appendonly no)
 for i in {1..60}; do
  if docker exec "$redis" redis-cli ping | grep -q PONG; then return; fi
  sleep 1
 done
 return 1
}
probe() {
 id=$(docker exec "$redis" redis-cli --raw info server | tr -d '\r' | sed -n 's/^run_id://p')
 [[ $id =~ ^[a-f0-9]{40}$ ]]
 {
  tar cf - tests/Redis/bootstrap.php tests/Audit/restart.php
  if [[ "$1" == save ]]; then git archive 8b42e4cd6ecb0e1c1ecc644664c22a76bb3f0b5c src; else tar cf - src; fi
 } |
 docker run -i --rm --label "$owner" --network "container:$redis" -e BLOOM_REDIS_CLIENT=phpredis -e BLOOM_REDIS_PORT=6379 -e BLOOM_AUDIT_DISPOSABLE=yes sunnynath-bloom-integration:8.4 bash -ec '
 cd /tmp
 tar ixf -
 mkdir vendor
 echo "<?php spl_autoload_register(function(\$c){ require \"src/\".str_replace(chr(92),\"/\",substr(\$c,16)).\".php\"; });" > vendor/autoload.php
 php tests/Audit/restart.php "$1" "$2"' _ "$1" "$id"
}
start -v "$volume:/data"
probe save
stop
start -v "$volume:/data"
probe restore
stop
start --tmpfs /data
probe empty
