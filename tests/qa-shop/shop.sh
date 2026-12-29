#!/usr/bin/env bash
# Starts and removes the QA shops. They run the PUBLISHED image, never a local build.
# Usage: bash shop.sh up a [b c] | down a [b c] | status
# The image, the container names and the ports come from config.env or from QA_* variables.
set -euo pipefail
here=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
repo=$(CDPATH='' cd -- "$here/../.." && pwd -P)
# Reads one value: a variable of the shell wins over config.env.
setting() { local given=${!1:-}; if [[ -n $given ]]; then echo "$given"; else sed -n "s/^$1=//p" "$here/config.env"; fi; }
image=$(setting QA_IMAGE); project=$(setting QA_PROJECT); first_port=$(setting QA_PORT)
port_of() { case $1 in a) echo "$first_port" ;; b) echo $((first_port + 1)) ;; c) echo $((first_port + 2)) ;; *) echo "Unknown lane $1" >&2; exit 64 ;; esac; }

# Starts one lane: database in memory, schema, then the published app, which applies its own migrations.
up() {
    local lane=$1 port net db app i
    port=$(port_of "$lane"); net="$project-$lane"; db="$net-db"; app="$net-app"
    if docker container inspect "$app" >/dev/null 2>&1; then echo "Lane $lane is already up: http://127.0.0.1:$port"; return; fi
    docker network create --label osposleb.qa-shop="$project-$lane" "$net" >/dev/null
    docker run -d --name "$db" --label osposleb.qa-shop="$project-$lane" --network "$net" --network-alias mysql --cpus 1.5 --memory 1g --tmpfs /var/lib/mysql \
        -e MYSQL_ROOT_PASSWORD=pointofsale -e MYSQL_DATABASE=ospos -e MYSQL_USER=admin -e MYSQL_PASSWORD=pointofsale docker.io/library/mariadb:10.5 >/dev/null
    for ((i = 0; i < 90; i++)); do docker exec "$db" mariadb-admin ping --silent -h127.0.0.1 -uroot -ppointofsale >/dev/null 2>&1 && break; sleep 1; done
    cat "$repo/app/Database/tables.sql" "$repo/app/Database/constraints.sql" | docker exec -i "$db" mariadb -uadmin -ppointofsale ospos
    mkdir -p "$here/runtime"
    [[ -f $here/runtime/app.env ]] || printf "CI_ENVIRONMENT = production\nFORCE_HTTPS = false\nencryption.key = '%s'\n" "$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')" > "$here/runtime/app.env"
    docker run -d --name "$app" --label osposleb.qa-shop="$project-$lane" --network "$net" --cpus 2 --memory 1g -p "127.0.0.1:$port:80" \
        -v "$here/runtime/app.env:/run/ospos/app.env:ro" -e CI_ENVIRONMENT=production -e FORCE_HTTPS=false -e MYSQL_HOST_NAME=mysql \
        -e MYSQL_DB_NAME=ospos -e MYSQL_USERNAME=admin -e MYSQL_PASSWORD=pointofsale -e PHP_TIMEZONE=UTC "$image" >/dev/null
    for ((i = 0; i < 120; i++)); do [[ $(curl -s --max-time 5 -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port/login") == 200 ]] && break; sleep 1; done
    (( i < 120 )) || { docker logs --tail 40 "$app" >&2; echo "Lane $lane did not start" >&2; exit 3; }
    echo "Lane $lane is up: http://127.0.0.1:$port ($image)"
}

# Removes only what this script created for the lane.
down() {
    local lane=$1 net="$project-$1"
    port_of "$lane" >/dev/null
    docker rm -f "$net-app" "$net-db" >/dev/null 2>&1 || true
    docker network rm "$net" >/dev/null 2>&1 || true
    [[ -z $(docker ps -aq --filter "label=osposleb.qa-shop=$project-$lane") ]] && echo "Lane $lane removed"
}

command=${1:-}; shift || true
case $command in
    up) for lane in "$@"; do up "$lane"; done ;;
    down) for lane in "$@"; do down "$lane"; done ;;
    status) docker ps -a --filter label=osposleb.qa-shop --format '{{.Names}} {{.Status}}' ;;
    *) sed -n '2,4p' "$0"; exit 64 ;;
esac
