#!/usr/bin/env bash
# Starts the audit shop from a PUBLISHED image. Image, names and ports come from shop.conf.
# Usage: bash shop.sh up|down [main|clean]
set -euo pipefail
here=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd -P); repo=$(cd "$here/../.." && pwd -P)
. "$here/shop.conf"; image=${AUDIT_IMAGE:-$IMAGE}; project=${AUDIT_PROJECT:-$PROJECT}
[[ -n $image ]] || { echo "Set IMAGE in shop.conf, or AUDIT_IMAGE, to the image to audit."; exit 64; }
name=${2:-main}; port=${AUDIT_PORT:-$PORT}; [[ $name == main ]] || port=${AUDIT_CLEAN_PORT:-$CLEAN_PORT}; net=$project-$name; db=$net-db; app=$net-app; run=$here/runtime
case ${1:-} in
up)
  mkdir -p "$run/clock-$name"; [[ -s $run/clock-$name/offset ]] || head -c 8 /dev/zero > "$run/clock-$name/offset"
  [[ -f $run/clock.so ]] || docker run --rm -v "$here/clock.c:/c.c:ro" -v "$run:/out" --entrypoint gcc "$image" -shared -fPIC -O2 -o /out/clock.so /c.c
  [[ -f $run/app.env ]] || printf "CI_ENVIRONMENT = production\nFORCE_HTTPS = false\nencryption.key = '%s'\n" "$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')" > "$run/app.env"
  docker container inspect "$app" >/dev/null 2>&1 && { docker start "$db" "$app"; exit; }
  docker network create "$net" >/dev/null
  docker run -d --name "$db" --network "$net" --network-alias mysql --cpus 2 --memory 1500m -v "$net-data:/var/lib/mysql" -e MYSQL_ROOT_PASSWORD=pointofsale -e MYSQL_DATABASE=ospos -e MYSQL_USER=admin -e MYSQL_PASSWORD=pointofsale docker.io/library/mariadb:10.5 --innodb-flush-log-at-trx-commit=2 >/dev/null
  for ((i=0;i<90;i++)); do docker exec "$db" mariadb-admin ping --silent -h127.0.0.1 -uroot -ppointofsale >/dev/null 2>&1 && break; sleep 1; done
  cat "$repo/app/Database/tables.sql" "$repo/app/Database/constraints.sql" | docker exec -i "$db" mariadb -uadmin -ppointofsale ospos
  docker run -d --name "$app" --network "$net" --cpus 3 --memory 1500m -p "127.0.0.1:$port:80" -v "$run/app.env:/run/ospos/app.env:ro" -v "$run/clock.so:/clock.so:ro" -v "$run/clock-$name:/clock:ro" \
    -e LD_PRELOAD=/clock.so -e CI_ENVIRONMENT=production -e FORCE_HTTPS=false -e MYSQL_HOST_NAME=mysql -e MYSQL_DB_NAME=ospos -e MYSQL_USERNAME=admin -e MYSQL_PASSWORD=pointofsale -e PHP_TIMEZONE=UTC "$image" >/dev/null
  for ((i=0;i<120;i++)); do [[ $(curl -s --max-time 5 -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port/login") == 200 ]] && break; sleep 1; done
  echo "up: http://127.0.0.1:$port" ;;
down) docker rm -f "$app" "$db" >/dev/null; docker volume rm "$net-data" >/dev/null; docker network rm "$net" >/dev/null; rm -rf "$run/clock-$name"; echo "removed $net" ;;
*) sed -n 2,3p "$0"; exit 64 ;;
esac
