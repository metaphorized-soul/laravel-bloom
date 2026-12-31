#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/../.."
# Parse the whole launcher before creating resources on a Windows mount.
main() {
suite=${1:---full}
case "$suite" in
 --cleanup) exec bash tools/integration/cleanup.sh "${2:?run id required}";;
 --corrective|--smoke|--core|--filesystem|--database|--redis|--redisbloom|--laravel|--laravel10|--eviction|--accuracy|--full-accuracy|--full|--benchmark|--test-failure) ;;
 *) echo 'Unknown suite' >&2; exit 2;;
esac
export RUN_ID TOKEN ADMIN PHP_VERSION
RUN_ID=$(openssl rand -hex 10)
TOKEN=$(openssl rand -hex 24)
ADMIN=$(openssl rand -hex 24)
PHP_VERSION=8.4
if [[ $suite == --laravel10 ]]; then PHP_VERSION=8.2; fi
project=sunnynath-bloom-test-$RUN_ID
dir=.build/integration/$RUN_ID
mkdir -p .build/integration
mkdir "$dir"
exec 3>&1 4>&2
exec > >(python3 -u -c 'import os,sys
for line in sys.stdin:
 print(line.replace(os.environ["TOKEN"],"[hidden]").replace(os.environ["ADMIN"],"[hidden]"),end="")' | tee "$dir/run.log") 2>&1
logger=$!
echo "$project $suite"
docker version --format '{{.Server.Version}}'
docker compose version
inventory() {
 for kind in container network volume; do
   args=(-q)
   if [[ $kind == container ]]; then args+=(-a); fi
   count=$(docker "$kind" ls "${args[@]}" | wc -l)
   echo "$kind count $count"
 done
}
inventory
dc() { docker compose --env-file /dev/null -p "$project" -f tools/integration/compose.yaml "$@"; }
finish() {
 result=$?
 trap - EXIT INT TERM
 bash tools/integration/cleanup.sh "$RUN_ID" || result=1
 inventory
 echo "exit $result"
 exec 1>&3 2>&4
 wait "$logger" || result=1
 exit "$result"
}
trap finish EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
execphp() { dc exec -T php "$@"; }
stage() {
 echo "Starting PHP $PHP_VERSION"
 docker build --quiet --label org.sunnynath.bloom.integration=php --build-arg PHP_IMAGE="$(grep -F "php:$PHP_VERSION-cli-bookworm@" tools/integration/images.lock)" -t "sunnynath-bloom-integration:$PHP_VERSION" -f tools/integration/Dockerfile.php tools/integration
 dc up -d --wait php
 execphp php -r 'exit((PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION) === $argv[1] ? 0 : 1);' "$PHP_VERSION"
 if [[ -n ${BLOOM_DIST_ZIP:-} ]]; then
  execphp sh -ec 'cat > /tmp/bloom-dist.zip' < "$BLOOM_DIST_ZIP"
  tar cf - tools/release/consumer.py | execphp tar xf -
 fi
 git ls-files -z --cached --others --exclude-standard -- src tests config database tools/integration composer.json phpunit.xml.dist phpstan.neon.dist phpstan.laravel.neon LICENSE README.md .github |
 python3 -c 'import sys,pathlib
for raw in sys.stdin.buffer.read().split(b"\0"):
 if not raw: continue
 p=pathlib.Path(raw.decode())
 if not p.exists(): continue
 if p.resolve()!=p.absolute() or not p.is_file(): raise SystemExit("Unexpected path")
 if p.name in {"auth.json","credentials.json","secrets.json"}: continue
 if set(p.parts)&{"vendor",".build",".git","__pycache__"} or any(part.startswith(".env") for part in p.parts): continue
 if p.suffix in {".php",".lua",".json",".lock",".dist",".neon",".py",".sh",".yml",".yaml",".md",".txt"} or p.name=="LICENSE":
  sys.stdout.buffer.write(raw+b"\0")' |
 tar --null -T - -cf - | execphp tar -xf -
 if [[ $suite != --test-failure ]]; then execphp bash tools/integration/suites.sh install "$suite"; fi
}
run() { echo "Suite $*"; execphp bash tools/integration/suites.sh "$@"; }
up() { dc up --wait --wait-timeout 180 -d "$@"; }
remove() {
 local id
 id=$(dc ps -q "$1")
 [[ $(docker inspect -f '{{index .Config.Labels "org.sunnynath.bloom.run"}}' "$id") == "$RUN_ID" ]]
 dc rm -sfv "$1"
}
stage
if [[ $suite == --test-failure ]]; then echo 'Intentional failure'; exit 41; fi
if [[ $suite == --smoke ]]; then run smoke; exit; fi
want() { [[ $suite == --full || $suite == "--$1" ]]; }
if want core; then run core; fi
if want filesystem; then run filesystem; fi
if want database || want laravel || want benchmark || want corrective; then
 up postgres mysql mariadb
 dc exec -T postgres sh -ec 'psql -U postgres -v ON_ERROR_STOP=1 -v app="$APP_USER" -v pw="$APP_PASSWORD"' <<'SQL'
CREATE ROLE :"app" LOGIN PASSWORD :'pw';
CREATE DATABASE :"app" OWNER :"app";
SQL
 if [[ $suite == --corrective ]]; then
  execphp mkdir -p /tmp/previous
  git archive 8b42e4cd6ecb0e1c1ecc644664c22a76bb3f0b5c src | execphp tar xf - -C /tmp/previous
  for server in sqlite postgres mysql mariadb; do
   for phase in save open; do
    execphp env BLOOM_AUDIT_DISPOSABLE=yes php -d memory_limit=16M tests/Audit/previous.php "$server" "$phase"
   done
   if [[ $server != sqlite ]]; then
    execphp env BLOOM_AUDIT_DISPOSABLE=yes php -d memory_limit=16M tests/Audit/semantic.php "$server" /tmp
    if [[ $server == postgres ]]; then execphp env BLOOM_AUDIT_DISPOSABLE=yes python3 tests/Audit/pressure.py postgres; fi
    execphp env BLOOM_AUDIT_DISPOSABLE=yes php tests/Audit/victim.php "$server"
    execphp env BLOOM_AUDIT_DISPOSABLE=yes python3 tests/Audit/response.py "$server"
   fi
  done
 fi
 if want database; then run database; fi
fi
# Release MySQL's tmpfs after the stress tests and between PHP versions.
release_mysql() {
 dc exec -T mysql df -h /var/lib/mysql
 remove mysql
}
if want laravel; then
 if want database; then
  release_mysql
  up mysql
 fi
 run laravel
fi
if [[ $suite != --core && $suite != --filesystem && $suite != --database ]]; then
 run clients
 if [[ $suite == --corrective ]]; then
  for server in ordinary native; do
   up "$server"
   echo "Transport $server"
   if [[ $server == ordinary ]]; then execphp env BLOOM_AUDIT_DISPOSABLE=yes php -d memory_limit=16M tests/Audit/semantic.php redis /tmp; fi
   for client in predis phpredis; do
    execphp env BLOOM_AUDIT_DISPOSABLE=yes python3 tests/Audit/response.py "$client"
   done
   if [[ "$server" == native ]]; then
    execphp php tests/RedisBloom/preflight.php
    execphp php tests/Audit/native.php
   fi
   remove "$server"
  done
  exit 0
 fi
 if want redis; then
  up ordinary
  run redis ordinary
  remove ordinary
 fi
 for mode in redis redisbloom; do
  if want "$mode" || [[ $suite == --eviction ]]; then
   up eviction
   expected=$(dc exec -T eviction sh -ec "redis-cli --raw INFO server | grep '^run_id:'" | tr -d '\r')
   [[ $expected =~ ^run_id:[a-f0-9]{40}$ ]]
   execphp bash tools/integration/suites.sh eviction "$mode" "$expected"
   remove eviction
  fi
 done
 if [[ $suite == --eviction ]]; then exit 0; fi
 up native
 if want redis; then run redis native; fi
 if want redisbloom; then run redisbloom; fi
 if want laravel; then run framework 11 12 13; fi
 if [[ $suite == --laravel10 ]]; then run framework 10; fi
 if want benchmark; then run benchmark; fi
 if want laravel; then release_mysql; fi
 if want accuracy; then run accuracy; fi
 if [[ $suite == --full-accuracy ]]; then run extended; fi
 remove native
fi
if want core || want laravel; then
 for PHP_VERSION in 8.2 8.3 8.5; do
  remove php
  stage
  if want core; then run core; fi
  if want laravel; then
   up mysql
   run laravel
   release_mysql
   if [[ $PHP_VERSION == 8.2 ]]; then
    run clients
    up native
    run framework 10
    remove native
   fi
  fi
 done
fi
# Finish inside the parsed function even if the mounted script changes during a long run.
exit 0
}
main "$@"
