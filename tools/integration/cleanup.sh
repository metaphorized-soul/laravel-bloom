#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
export RUN_ID=${1:?run id required}
[[ "$RUN_ID" =~ ^[a-f0-9]{20}$ ]] || exit 2
project=sunnynath-bloom-test-$RUN_ID
resources() {
 local args=(-q)
 if [[ $1 == container ]]; then args+=(-a); fi
 docker "$1" ls "${args[@]}" --filter "label=com.docker.compose.project=$project"
}
for kind in container network volume; do
 ids=$(resources "$kind")
 for id in $ids; do
   case $kind in
    container) path=Config.Labels;;
    *) path=Labels;;
   esac
   owner=$(docker "$kind" inspect -f "{{index .$path \"org.sunnynath.bloom.run\"}}" "$id")
   [[ "$owner" == "$RUN_ID" ]] || { echo "Ownership conflict on $kind"; exit 1; }
 done
done
TOKEN=unused ADMIN=unused docker compose --env-file /dev/null -p "$project" -f tools/integration/compose.yaml down --volumes --timeout 5
for kind in container network volume; do
 ids=$(resources "$kind")
 [[ -z $ids ]] || exit 1
 echo "$kind owned remaining 0"
done
