#!/usr/bin/env bash
# Starts the isolated performance shop in a single resource-limited Podman pod.
set -euo pipefail
here=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd -P)
repo=$(cd "$here/../.." && pwd -P)
conf=$here/perf.conf
value() {
    local key=$1 envkey="PERF_$1" found
    found=${!envkey:-}
    if [[ -n $found ]]; then printf '%s' "$found"; return; fi
    found=$(awk -F= -v k="$key" '$1==k {print substr($0,index($0,"=")+1); exit}' "$conf")
    printf '%s' "$found"
}
project=$(value PROJECT); port=$(value PORT); image=$(value IMAGE); image=${PERF_IMAGE:-$image}
run=$here/runtime; pod=$project-main; app=$project-main-app; db=$project-main-db; volume=$project-main-data
label=osposleb.perf-shop
fail() { echo "Error: $*" >&2; exit 1; }
has_pod() { docker pod --help >/dev/null 2>&1; }
owned() {
    local target=$1 kind=$2
    local template='{{ index .Config.Labels "osposleb.perf-shop" }}'
    [[ $kind == container ]] || template='{{ index .Labels "osposleb.perf-shop" }}'
    [[ $(docker "$kind" inspect --format "$template" "$target" 2>/dev/null || true) == true ]]
}
profile() {
    local raw key=$1
    raw=$(value "${key^^}")
    [[ $raw =~ ^([0-9]+([.][0-9]+)?),([0-9]+(m|g))$ ]] || fail "Unknown profile '$key'. Use quiet, small, min or rec."
    cpus=${BASH_REMATCH[1]}; memory=${BASH_REMATCH[3]}
}
wait_db() {
    for ((i=0;i<120;i++)); do
        docker exec "$db" mariadb-admin ping --silent -h127.0.0.1 -uroot -ppointofsale >/dev/null 2>&1 && return
        sleep 1
    done
    fail "Database did not become ready."
}
wait_login() {
    local deadline=$((SECONDS+180)) cookie=$run/readiness.cookie code url
    while (( SECONDS < deadline )); do
        if curl -fsS --max-time 5 -c "$cookie" "http://127.0.0.1:$port/login" -o /dev/null && curl -sS --max-time 5 -b "$cookie" -c "$cookie" -d 'username=admin&password=pointofsale' "http://127.0.0.1:$port/login" -o "$run/readiness.login"; then
            if grep -q 'login_action' "$run/readiness.login"; then curl -fsS --max-time 5 -b "$cookie" -c "$cookie" -d 'login_action=continue' "http://127.0.0.1:$port/login" -o /dev/null || true; fi
            code=$(curl -sS --max-time 5 -b "$cookie" -o "$run/readiness.page" -w '%{http_code}' "http://127.0.0.1:$port/home" || true)
            url=$(curl -sS --max-time 5 -b "$cookie" -o /dev/null -w '%{url_effective}' "http://127.0.0.1:$port/home" || true)
            if [[ $code == 200 && $url == */home ]] && grep -q 'ospos' "$run/readiness.page"; then rm -f "$cookie" "$run/readiness.page" "$run/readiness.login"; return; fi
        fi
        sleep 1
    done
    rm -f "$cookie" "$run/readiness.page" "$run/readiness.login"
    fail "A real sign-in and authenticated home page did not work within 180 seconds."
}
check_pod_members() {
    local member members
    members=$(docker pod inspect "$pod" --format '{{range .Containers}}{{.Name}} {{end}}') || fail "Cannot inspect members of $pod."
    for member in $members; do owned "$member" container || fail "Refusing pod operation: member $member lacks $label=true."; done
}
check_storage_disk() {
    local root
    root=$(docker info --format '{{.DockerRootDir}}' 2>/dev/null || true)
    [[ -n $root ]] || root=$(docker info --format '{{.Store.GraphRoot}}' 2>/dev/null || true)
    [[ -n $root ]] || fail "Cannot determine Podman storage location for disk check."
    [[ $(df -BG --output=avail "$root" | tail -1 | tr -dc '0-9') -ge 45 ]] || fail "At least 45 GB free at Podman storage ($root) is required."
}
record_settings() { PERF_ACTIVE_PROFILE=$selected python3 "$here/common.py" --settings > "$run/settings.json"; }
start() {
    [[ -n $image ]] || fail "Set PERF_IMAGE to the published shop image."
    has_pod || fail "This runner needs Podman with docker-compatible pod commands."
    local selected=$1; shift
    profile "$selected"
    check_storage_disk
    if docker pod inspect "$pod" >/dev/null 2>&1; then
        owned "$pod" pod || fail "Refusing existing pod $pod without $label=true."
        check_pod_members
        docker pod rm -f "$pod" >/dev/null
    fi
    docker volume inspect "$volume" >/dev/null 2>&1 || docker volume create --label "$label=true" "$volume" >/dev/null
    owned "$volume" volume || fail "Refusing volume $volume without $label=true."
    mkdir -p "$run"
    if [[ ! -f $run/app.env ]]; then
        key=$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')
        printf "CI_ENVIRONMENT = production\nFORCE_HTTPS = false\nencryption.key = '%s'\n" "$key" > "$run/app.env"
    fi
    docker pod create --name "$pod" --label "$label=true" --cpus "$cpus" --memory "$memory" --memory-swap "$memory" -p "127.0.0.1:$port:80" >/dev/null
    docker run -d --name "$db" --pod "$pod" --label "$label=true" -v "$volume:/var/lib/mysql:rw" -e MYSQL_ROOT_PASSWORD=pointofsale -e MYSQL_DATABASE=ospos -e MYSQL_USER=admin -e MYSQL_PASSWORD=pointofsale mariadb:10.5 "$@" >/dev/null
    wait_db
    if [[ ! -e $run/initialized ]]; then
        cat "$repo/app/Database/tables.sql" "$repo/app/Database/constraints.sql" | docker exec -i "$db" mariadb -uadmin -ppointofsale ospos
        touch "$run/initialized"
    fi
    local extra=()
    if [[ ${probe:-0} == 1 ]]; then
        mkdir -p "$run/probe-ini"; printf 'auto_prepend_file=/run/ospos/perf-probe.php\n' > "$run/probe-ini/99-perf.ini"
        extra=(-v "$here/probe.php:/run/ospos/perf-probe.php:ro" -v "$run/probe-ini:/run/ospos/perf-ini:ro" -e PHP_INI_SCAN_DIR=:/run/ospos/perf-ini)
    fi
    docker run -d --name "$app" --pod "$pod" --label "$label=true" -v "$run/app.env:/run/ospos/app.env:ro" "${extra[@]}" \
        -e CI_ENVIRONMENT=production -e FORCE_HTTPS=false -e MYSQL_HOST_NAME=127.0.0.1 -e MYSQL_DB_NAME=ospos -e MYSQL_USERNAME=admin -e MYSQL_PASSWORD=pointofsale -e PHP_TIMEZONE=UTC "$image" >/dev/null
    wait_login
    echo "up: profile=$selected cpus=$cpus memory=$memory image=$image db_args=$* port=$port"
    record_settings
}
case ${1:-} in
up)
    [[ $# -ge 2 ]] || fail "Usage: shop.sh up <profile> [db args...] [--probe]"
    shift; selected=$1; shift; probe=0; args=()
    for arg in "$@"; do if [[ $arg == --probe ]]; then probe=1; else args+=("$arg"); fi; done
    start "$selected" "${args[@]}"
    ;;
limits)
    [[ $# == 2 ]] || fail "Usage: shop.sh limits <profile>"
    [[ -f $run/initialized ]] || fail "Run up before limits."
    shift; profile "$1"; docker pod --help >/dev/null 2>&1 || fail "This runner needs Podman with docker-compatible pod commands."
    owned "$pod" pod || fail "Refusing pod without $label=true."
    check_pod_members
    docker pod rm -f "$pod" >/dev/null
    probe=0; image=${image:-}; start "$1"
    ;;
restart)
    owned "$pod" pod || fail "Refusing pod without $label=true."
    t0=$(date +%s%N); docker pod restart "$pod" >/dev/null; wait_login
    echo "restart_seconds=$(( ($(date +%s%N) - t0) / 1000000000 ))"
    ;;
stats)
    python3 "$here/common.py" --stats
    ;;
down)
    has_pod || fail "This runner needs Podman with docker-compatible pod commands."
    for target in "$app" "$db"; do if docker inspect "$target" >/dev/null 2>&1; then owned "$target" container || fail "Refusing to remove $target without $label=true."; fi; done
    if docker pod inspect "$pod" >/dev/null 2>&1; then owned "$pod" pod || fail "Refusing to remove $pod without $label=true."; check_pod_members; docker pod rm -f "$pod" >/dev/null; fi
    if docker volume inspect "$volume" >/dev/null 2>&1; then owned "$volume" volume || fail "Refusing to remove $volume without $label=true."; docker volume rm "$volume" >/dev/null; fi
    rm -f "$run/initialized"; echo "removed labelled perf containers, pod and volume"
    ;;
*) fail "Usage: shop.sh up <profile> [db args...] | limits <profile> | restart | down | stats" ;;
esac
