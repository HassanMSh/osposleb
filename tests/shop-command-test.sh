#!/usr/bin/env bash
set -euo pipefail

source_root=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)
test_tmp_dir=${TMPDIR:-$PWD}
test_root=$(mktemp -d "$test_tmp_dir/shop-command-test.XXXXXX") || {
    printf 'Could not create a temporary test folder under TMPDIR or HOME.\n' >&2
    exit 1
}
real_git=$(type -P git)
real_uname=$(type -P uname)
real_cat=$(type -P cat)
real_mkdir=$(type -P mkdir)
export REAL_CAT="$real_cat" REAL_MKDIR="$real_mkdir"
trap cleanup EXIT

# Remove the throwaway repositories and stub commands after the test run.
cleanup() {
    rm -rf -- "$test_root"
}

# Create a throwaway checkout with a local bare origin, fake Docker, and launcher stubs.
make_case() {
    local name=$1
    case_root="$test_root/$name"
    seed_repo="$case_root/seed"
    origin="$case_root/origin.git"
    checkout="$case_root/checkout"
    data_dir="$case_root/client"
    state_dir="$case_root/state"
    bin_dir="$case_root/bin"
    event_file="$case_root/events.log"
    docker_log="$case_root/docker.log"
    output_file="$case_root/output.log"
    base_commit=''
    middle_commit=''
    latest_commit=''
    mislmani_commit=''
    old_image_id="sha256:$(printf '1%.0s' {1..64})"
    new_image_id="sha256:$(printf '2%.0s' {1..64})"
    digest_old="sha256:$(printf '3%.0s' {1..64})"
    digest_new="sha256:$(printf '4%.0s' {1..64})"
    remote_digest=$digest_new
    mkdir -p -- "$case_root" "$state_dir" "$bin_dir"
    "$real_git" init --bare --initial-branch=develop "$origin" >/dev/null
    "$real_git" init --initial-branch=develop "$seed_repo" >/dev/null
    "$real_git" -C "$seed_repo" config user.name 'Shop Test'
    "$real_git" -C "$seed_repo" config user.email 'shop-test@example.invalid'
    cp -- "$source_root/shop" "$seed_repo/shop"
    chmod +x "$seed_repo/shop"
    mkdir -p -- "$seed_repo/scripts"
    touch "$seed_repo/docker-compose.yml" "$seed_repo/docker-compose.client.yml"
    printf 'initial\n' > "$seed_repo/version.txt"
    write_launcher_stubs "$seed_repo/scripts"
    "$real_git" -C "$seed_repo" add shop scripts docker-compose.yml docker-compose.client.yml version.txt
    "$real_git" -C "$seed_repo" commit -m 'initial test version' >/dev/null
    "$real_git" -C "$seed_repo" remote add origin "$origin"
    "$real_git" -C "$seed_repo" push -u origin develop >/dev/null 2>&1
    base_commit=$("$real_git" -C "$seed_repo" rev-parse HEAD)
    "$real_git" clone "$origin" "$checkout" >/dev/null 2>&1
    "$real_git" -C "$seed_repo" config user.name 'Shop Test'
    "$real_git" -C "$seed_repo" config user.email 'shop-test@example.invalid'
    cp -- "$source_root/docker-compose.network.yml" "$seed_repo/docker-compose.network.yml"
    "$real_git" -C "$seed_repo" add docker-compose.network.yml
    printf 'middle\n' > "$seed_repo/version.txt"
    "$real_git" -C "$seed_repo" add version.txt
    "$real_git" -C "$seed_repo" commit -m 'middle test version' >/dev/null
    middle_commit=$("$real_git" -C "$seed_repo" rev-parse HEAD)
    "$real_git" -C "$seed_repo" push origin develop >/dev/null 2>&1
    printf 'latest\n' > "$seed_repo/version.txt"
    "$real_git" -C "$seed_repo" commit -am 'latest test version' >/dev/null
    latest_commit=$("$real_git" -C "$seed_repo" rev-parse HEAD)
    "$real_git" -C "$seed_repo" push origin develop >/dev/null 2>&1
    write_stub_commands
    prepare_client_data
}

# Write a backup stub and copy the real restore launcher into the throwaway checkout.
write_launcher_stubs() {
    local script_dir=$1
    mkdir -p -- "$script_dir/container"
    cp -- "$source_root/scripts/container/backup-retention.sh" "$script_dir/container/backup-retention.sh"
    cp -- "$source_root/scripts/certificate.sh" "$script_dir/certificate.sh"
    cp -- "$source_root/scripts/container/certificate.sh" "$script_dir/container/certificate.sh"
    chmod +x "$script_dir/certificate.sh" "$script_dir/container/certificate.sh"
    cat > "$script_dir/backup.sh" <<'BACKUP'
#!/usr/bin/env bash
set -euo pipefail
kind='scheduled'
while (( $# > 0 )); do
    if [[ $1 == --kind ]]; then kind=$2; shift 2; else shift; fi
done
printf 'BACKUP\nBACKUP_KIND=%s\n' "$kind" >> "$EVENTS"
[[ ${BACKUP_FAIL:-0} != 1 ]] || exit 1
count_file="$OSPOS_DATA_DIR/.backup-stub-count"
count=0
[[ ! -f $count_file ]] || count=$(<"$count_file")
count=$((count + 1))
printf '%s\n' "$count" > "$count_file"
archive=$(printf 'ospos-backup-20260924-%06d.tar.gz' "$((10100 + count))")
stage="$OSPOS_DATA_DIR/.backup-stub"
mkdir -p -- "$stage/uploads/item_pics" "$OSPOS_DATA_DIR/backups"
cp -- "$OSPOS_DATA_DIR/db-state.txt" "$stage/database.sql"
database_checksum=$(sha256sum "$stage/database.sql")
database_checksum=${database_checksum%% *}
cat > "$stage/manifest.txt" <<MANIFEST
Backup format: 1
Database name: ospos
Contents: database.sql, uploads/
Database SHA-256: $database_checksum
MANIFEST
tar -czf "$OSPOS_DATA_DIR/backups/$archive" -C "$stage" database.sql manifest.txt uploads
if [[ $kind != scheduled ]]; then printf '%s\n' "$kind" > "$OSPOS_DATA_DIR/backups/$archive.kind"; fi
printf '2026-09-24T07:17:21Z result=ok archive=%s size=1 deleted=0 copy=%s copy_deleted=0 message=ok\n' "$archive" "${BACKUP_COPY_VALUE:-none}" \
    >> "$OSPOS_DATA_DIR/backups/backup.log"
rm -rf -- "$stage"
BACKUP
    cp -- "$source_root/scripts/restore.sh" "$script_dir/restore.sh"
    cp -- "$source_root/scripts/handover-reset.sql" "$script_dir/handover-reset.sql"
    chmod +x "$script_dir/backup.sh" "$script_dir/restore.sh"
}

# Install Docker, PowerShell, path, platform, curl, Git, and socket stubs for isolated commands.
write_stub_commands() {
    cat > "$bin_dir/docker" <<'DOCKER'
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "$*" >> "$DOCKER_LOG"
image_tag_key() {
    local tag=${1#hassanshamseddine/osposlb:}
    tag=${tag//[^a-zA-Z0-9]/_}
    printf '%s' "$tag"
}
local_image_id() {
    local key
    key=$(image_tag_key "$1")
    case $1 in
        hassanshamseddine/osposlb:rollback) cat "$STATE_DIR/rollback_image_id" ;;
        hassanshamseddine/osposlb:update-source) cat "$STATE_DIR/update_source_image_id" ;;
        hassanshamseddine/osposlb:develop) cat "$STATE_DIR/develop_image_id" ;;
        sha256:*) printf '%s\n' "$1" ;;
        *) if [[ -f $STATE_DIR/local_image_$key ]]; then cat "$STATE_DIR/local_image_$key"; else cat "$STATE_DIR/develop_image_id"; fi ;;
    esac
}
local_image_digest() {
    local key
    key=$(image_tag_key "$1")
    if [[ $1 == hassanshamseddine/osposlb:develop ]]; then cat "$STATE_DIR/local_digest"
    elif [[ -f $STATE_DIR/local_digest_$key ]]; then cat "$STATE_DIR/local_digest_$key"
    else cat "$STATE_DIR/app_digest"
    fi
}
if [[ $1 == info ]]; then
    if [[ ${2:-} == --format ]]; then printf 'linux\n'; fi
    exit 0
fi
if [[ $1 == buildx ]]; then
    reference=${4#hassanshamseddine/osposlb:}
    key=${reference//[^a-zA-Z0-9]/_}
    if [[ -f $STATE_DIR/remote_digest_$key ]]; then
        digest=$(<"$STATE_DIR/remote_digest_$key")
        printf '"%s"\n' "$digest"
    elif [[ $reference == develop ]]; then
        printf '"%s"\n' "$REMOTE_DIGEST"
    else
        exit 1
    fi
    exit 0
fi
if [[ $1 == ps ]]; then
    project_filter=''
    for argument in "$@"; do
        case $argument in
            label=com.docker.compose.project=*) project_filter=${argument#label=com.docker.compose.project=} ;;
        esac
    done
    if [[ -n $project_filter ]]; then
        container_project=checkout
        [[ ! -f $STATE_DIR/container_project ]] || container_project=$(<"$STATE_DIR/container_project")
        [[ $project_filter == "$container_project" ]] || exit 0
    fi
    if [[ " $* " == *' -a '* ]]; then
        if [[ " $* " == *'service=ospos'* ]]; then
            [[ ${NO_OSPOS_CONTAINER:-0} == 1 ]] || printf '%s\n' "${OSPOS_CONTAINER_IDS:-app-container}"
        elif [[ " $* " == *'service=mysql'* ]]; then
            [[ ${NO_MYSQL_CONTAINER:-0} == 1 ]] || printf '%s\n' "${MYSQL_CONTAINER_IDS:-mysql-container}"
        fi
    else
        [[ ${NO_OSPOS_CONTAINER:-0} == 1 ]] && exit 0
        [[ ! -f $STATE_DIR/ospos_running || $(<"$STATE_DIR/ospos_running") == true ]] || exit 0
        printf 'container1\n'
    fi
    exit 0
fi
if [[ $1 == exec ]]; then
    shift 2
    [[ ${1:-} == sh && ${2:-} == -c ]] || exit 1
    request_script=${3:-}
    [[ $request_script == *'mv "$request" "$claimed"'*'cat "$claimed"'*'date +%s'* ]] || exit 1
    [[ $request_script == *'trap '\''rm -f -- "$claimed"'\'' EXIT'* ]] || exit 1
    request_file="$STATE_DIR/container-request"
    claimed="$request_file.claimed.$$"
    [[ -f $request_file ]] || exit 1
    mv -- "$request_file" "$claimed" || exit 1
    cat -- "$claimed"
    printf '\n%s\n' "${CONTAINER_NOW:-$(date +%s)}"
    rm -f -- "$claimed"
    exit 0
fi
if [[ $1 == run ]]; then
    if [[ " $* " == *'scripts/container/certificate.sh'* ]]; then exit 0; fi
    if [[ -n ${EVENTS:-} ]]; then
        printf 'RESTORE\n' >> "$EVENTS"
        if [[ -n ${REAL_GIT:-} ]]; then
            printf 'RESTORE_HEAD=%s\n' "$("$REAL_GIT" rev-parse HEAD)" >> "$EVENTS"
        fi
    fi
    exit "${RESTORE_DOCKER_EXIT:-${RESTORE_EXIT_CODE:-0}}"
fi
if [[ $1 == inspect ]]; then
    format=''
    target=''
    shift
    while (($# > 0)); do
        if [[ $1 == --format ]]; then format=$2; shift 2; else target=$1; shift; fi
    done
    case $format in
        *State.Status*State.ExitCode*)
            [[ $target == mysql-container ]] || exit 1
            if [[ -n ${MYSQL_FINAL_STATE:-} ]]; then
                container_state=$MYSQL_FINAL_STATE
            elif [[ -f $STATE_DIR/mysql_running ]] && [[ $(<"$STATE_DIR/mysql_running") == true ]]; then
                container_state=running
            else
                container_state=exited
            fi
            if [[ -f $STATE_DIR/mysql_exit_code ]]; then
                container_exit_code=$(<"$STATE_DIR/mysql_exit_code")
            else
                container_exit_code=0
            fi
            final_state="$container_state|$container_exit_code"
            [[ ${MYSQL_FINAL_STATUS_CR:-0} != 1 ]] || final_state+=$'\r'
            printf '%s\n' "$final_state"
            ;;
        *State.Status*)
            [[ $target == app-container ]] || exit 1
            printf '%s\n' "${OSPOS_APP_STATUS:-exited}"
            ;;
        *State.Running*)
            case $target in
                app-container) state_file="$STATE_DIR/ospos_running" ;;
                mysql-container) state_file="$STATE_DIR/mysql_running" ;;
                *) exit 1 ;;
            esac
            if [[ $format == *State.Paused* ]]; then
                running=true paused=false restarting=false
                [[ ! -f $state_file ]] || running=$(<"$state_file")
                if [[ $target == app-container ]]; then
                    [[ ! -f $STATE_DIR/ospos_paused ]] || paused=$(<"$STATE_DIR/ospos_paused")
                    [[ ! -f $STATE_DIR/ospos_restarting ]] || restarting=$(<"$STATE_DIR/ospos_restarting")
                fi
                printf '%s|%s|%s\n' "$running" "$paused" "$restarting"
            elif [[ -f $state_file ]]; then cat "$state_file"; else printf 'true\n'; fi
            ;;
        *State.ExitCode*)
            case $target in
                app-container) state_file="$STATE_DIR/ospos_exit_code" ;;
                mysql-container) state_file="$STATE_DIR/mysql_exit_code" ;;
                *) exit 1 ;;
            esac
            if [[ -f $state_file ]]; then cat "$state_file"; else printf '0\n'; fi
            ;;
        *443/tcp*)
            [[ -z ${HTTPS_PUBLISHED_PORT:-} ]] || printf '%s\n' "$HTTPS_PUBLISHED_PORT"
            ;;
        *RestartPolicy.Name*)
            if [[ $target == mysql-container ]]; then printf '%s\n' "${MYSQL_RESTART_POLICY:-always}"; else printf '%s\n' "${OSPOS_RESTART_POLICY:-always}"; fi
            ;;
        *RepoDigests*)
            if [[ ${SOURCE_DIGEST_MISSING:-0} == 1 && ( $target == sha256:* || -z $target ) ]]; then exit 0; fi
            if [[ $target == hassanshamseddine/osposlb:* ]]; then digest=$(local_image_digest "$target"); else digest=$(<"$STATE_DIR/app_digest"); fi
            printf 'hassanshamseddine/osposlb@%s\n' "$digest"
            ;;
        *Image*)
            [[ ${SOURCE_IMAGE_ID_MISSING:-0} != 1 ]] || exit 0
            cat "$STATE_DIR/app_image_id"
            ;;
        *Id*)
            if [[ ${SOURCE_IMAGE_ID_MISSING:-0} == 1 && $target == hassanshamseddine/osposlb:update-source ]]; then exit 0; fi
            local_image_id "$target"
            ;;
        *Created*) printf '2026-09-24T07:17:21Z\n' ;;
        *) exit 1 ;;
    esac
    exit 0
fi
if [[ $1 == image && $2 == inspect ]]; then
    format=''
    target=''
    shift 2
    while (($# > 0)); do
        if [[ $1 == --format ]]; then format=$2; shift 2; else target=$1; shift; fi
    done
    case $format in
        *RepoDigests*)
            if [[ ${SOURCE_DIGEST_MISSING:-0} == 1 && ( $target == sha256:* || -z $target ) ]]; then exit 0; fi
            if [[ $target == hassanshamseddine/osposlb:* ]]; then digest=$(local_image_digest "$target"); else digest=$(<"$STATE_DIR/app_digest"); fi
            printf 'hassanshamseddine/osposlb@%s\n' "$digest"
            ;;
        *Id*)
            if [[ ${SOURCE_IMAGE_ID_MISSING:-0} == 1 && $target == hassanshamseddine/osposlb:update-source ]]; then exit 0; fi
            local_image_id "$target"
            ;;
        *Created*) printf '2026-09-24T07:17:21Z\n' ;;
        '')
            if [[ ${SOURCE_IMAGE_ID_MISSING:-0} == 1 && $target == sha256:* ]]; then exit 1; fi
            if [[ $target == hassanshamseddine/osposlb:* ]]; then
                key=$(image_tag_key "$target")
                if [[ -f $STATE_DIR/local_image_$key || $target == hassanshamseddine/osposlb:develop ]]; then exit 0; fi
            fi
            [[ $target == sha256:* ]] && exit 0
            exit 1
            ;;
        *) exit 1 ;;
    esac
    exit 0
fi
if [[ $1 == tag ]]; then
    case $3 in
        hassanshamseddine/osposlb:rollback) printf '%s\n' "$2" > "$STATE_DIR/rollback_image_id"; printf '%s\n' "$2" > "$STATE_DIR/local_image_rollback" ;;
        hassanshamseddine/osposlb:update-source) printf '%s\n' "$2" > "$STATE_DIR/update_source_image_id"; printf '%s\n' "$2" > "$STATE_DIR/local_image_update_source" ;;
    esac
    exit 0
fi
if [[ $1 == compose ]]; then
    printf 'COMPOSE_IMAGE_TAG=%s\n' "${OSPOS_IMAGE_TAG:-unset}" >> "$DOCKER_LOG"
    if [[ " $* " == *' exec -T --user www-data ospos php spark receivings:correct-vat '* ]]; then
        if [[ ${VAT_OLD_IMAGE:-0} == 1 ]]; then
            printf 'Command "receivings:correct-vat" not found.\n'
            exit 1
        fi
        if [[ " $* " == *' receivings:correct-vat --apply '* ]]; then
            printf 'VAT_APPLY\n' >> "$EVENTS"
            printf '%s\n' "${VAT_APPLY_OUTPUT:-Totals: deliveries 1 | saved \$12.32 / LL 1,109,000 | correct \$11.10 / LL 999,000 | difference -\$1.22 / LL -110,000
Corrected 1 deliveries. Read back: all match.}"
            exit "${VAT_APPLY_STATUS:-0}"
        fi
        printf 'VAT_CHECK\n' >> "$EVENTS"
        printf '%s\n' "${VAT_SHOW_OUTPUT:-Delivery 2 | 2026-12-01 10:30:00 | Test merchant | saved \$12.32 / LL 1,109,000 | correct \$11.10 / LL 999,000
Totals: deliveries 1 | saved \$12.32 / LL 1,109,000 | correct \$11.10 / LL 999,000 | difference -\$1.22 / LL -110,000
Nothing was changed.}"
        exit "${VAT_SHOW_STATUS:-0}"
    fi
    if [[ " $* " == *' exec -T mysql sh -c '* ]]; then
        sql_input=$(cat)
        case $sql_input in
            *handover-reset-check*)
                printf 'RESET_CHECK\n' >> "$EVENTS"
                open_carts=${RESET_OPEN_CARTS:-0}
                if grep -qx COMPOSE_STOP "$EVENTS"; then open_carts=${RESET_OPEN_CARTS_AFTER_STOP:-$open_carts}; fi
                printf 'handover-reset-check\t%s\t%s\n' "${RESET_ADMIN_COUNT:-1}" "$open_carts"
                exit 0
                ;;
            *handover-reset-complete*)
                printf 'RESET_SQL\n' >> "$EVENTS"
                printf '%s\n' "$sql_input" > "$STATE_DIR/reset_sql_input"
                if [[ ${RESET_SQL_FAIL:-0} == 1 ]]; then printf 'ERROR 1146 (42S02) at line 20\n' >&2; exit 1; fi
                printf 'handover-reset-complete\n'
                exit 0
                ;;
            *handover-reset-counts*)
                printf 'handover-reset-counts\t0\t0\t1\n'
                exit 0
                ;;
        esac
        [[ ${RESTORE_COUNTS_FAIL:-0} != 1 ]] || exit 1
        printf '%s\n' "${RESTORE_COUNTS:-12 34 56}"
        exit 0
    fi
    if [[ " $* " == *' pull ospos '* ]]; then
        marker_image=$(<"$OSPOS_DATA_DIR/update.in-progress")
        pinned_image=$(<"$STATE_DIR/update_source_image_id")
        [[ $marker_image == "UPDATE_SOURCE_IMAGE_ID=$pinned_image" ]] || exit 97
        printf 'PULL\n' >> "$EVENTS"
        printf 'sale during image pull\n' >> "$OSPOS_DATA_DIR/db-state.txt"
        image_tag=${OSPOS_IMAGE_TAG:-develop}
        key=$(image_tag_key "hassanshamseddine/osposlb:$image_tag")
        printf '%s\n' "$REMOTE_DIGEST" > "$STATE_DIR/local_digest_$key"
        [[ $image_tag != develop ]] || printf '%s\n' "$REMOTE_DIGEST" > "$STATE_DIR/local_digest"
        if [[ ${PULL_SAME_IMAGE:-0} == 1 ]]; then
            cat "$STATE_DIR/update_source_image_id" > "$STATE_DIR/local_image_$key"
        else
            printf '%s\n' "$PULLED_IMAGE_ID" > "$STATE_DIR/local_image_$key"
        fi
        [[ $image_tag != develop ]] || cat "$STATE_DIR/local_image_$key" > "$STATE_DIR/develop_image_id"
        [[ ${PULL_FAIL:-0} != 1 ]] || exit 1
        [[ ${PULL_INTERRUPT:-0} != 1 ]] || exit 99
    elif [[ " $* " == *' pull '* ]]; then
        image_tag=${OSPOS_IMAGE_TAG:-develop}
        key=$(image_tag_key "hassanshamseddine/osposlb:$image_tag")
        printf '%s\n' "$PULLED_IMAGE_ID" > "$STATE_DIR/local_image_$key"
        printf '%s\n' "$REMOTE_DIGEST" > "$STATE_DIR/local_digest_$key"
        if [[ $image_tag == develop ]]; then
            printf '%s\n' "$PULLED_IMAGE_ID" > "$STATE_DIR/develop_image_id"
            printf '%s\n' "$REMOTE_DIGEST" > "$STATE_DIR/local_digest"
        fi
    fi
    for arg in "$@"; do
        case $arg in
            up)
                printf 'COMPOSE_UP\n' >> "$EVENTS"
                if [[ " $* " == *' ospos '* || " $* " != *' mysql '* ]]; then
                    printf 'true\n' > "$STATE_DIR/ospos_running"
                    printf '0\n' > "$STATE_DIR/ospos_exit_code"
                fi
                if [[ " $* " == *' mysql '* || " $* " != *' ospos '* ]]; then
                    printf 'true\n' > "$STATE_DIR/mysql_running"
                    printf '0\n' > "$STATE_DIR/mysql_exit_code"
                fi
                image_tag=${OSPOS_IMAGE_TAG:-develop}
                if [[ $image_tag == rollback ]]; then
                    cat "$STATE_DIR/rollback_image_id" > "$STATE_DIR/app_image_id"
                else
                    local_image_id "hassanshamseddine/osposlb:$image_tag" > "$STATE_DIR/app_image_id"
                    local_image_digest "hassanshamseddine/osposlb:$image_tag" > "$STATE_DIR/app_digest"
                fi
                ;;
            stop)
                if [[ ${OPEN_DURING_CLOSE:-0} == 1 && " $* " == *' ospos '* ]]; then
                    if ./shop open-request >/dev/null 2>&1; then open_status=0; else open_status=$?; fi
                    printf 'OPEN_DURING_CLOSE exit=%s\n' "$open_status" >> "$EVENTS"
                fi
                printf 'COMPOSE_STOP\n' >> "$EVENTS"
                if [[ -n ${OSPOS_PROGRESS_DIR:-} && -f ${OSPOS_PROGRESS_DIR}/shop-progress.json ]]; then
                    printf 'progress_on_stop=%s\n' "$(<"$OSPOS_PROGRESS_DIR/shop-progress.json")" >> "$EVENTS"
                fi
                if [[ " $* " == *' ospos '* ]]; then
                    [[ ${APP_STOP_FAIL:-0} != 1 ]] || exit 1
                    printf 'false\n' > "$STATE_DIR/ospos_running"
                    printf '%s\n' "${APP_PAUSED_AFTER_STOP:-false}" > "$STATE_DIR/ospos_paused"
                    printf '%s\n' "${APP_RESTARTING_AFTER_STOP:-false}" > "$STATE_DIR/ospos_restarting"
                    printf '0\n' > "$STATE_DIR/ospos_exit_code"
                elif [[ " $* " == *' mysql '* ]]; then
                    [[ ${MYSQL_STOP_STILL_RUNNING:-0} == 1 ]] || printf 'false\n' > "$STATE_DIR/mysql_running"
                    printf '%s\n' "${MYSQL_EXIT_CODE:-0}" > "$STATE_DIR/mysql_exit_code"
                fi
                ;;
            down) printf 'COMPOSE_DOWN\n' >> "$EVENTS" ;;
        esac
    done
    if { [[ ${OSPOS_IMAGE_TAG:-develop} == rollback && ${ROLLBACK_APP_UP_FAIL:-0} == 1 ]] || [[ ${OSPOS_IMAGE_TAG:-develop} != rollback && ${APP_UP_FAIL:-0} == 1 ]]; } && [[ " $* " == *' up '* && " $* " != *' mysql '* ]]; then
        exit 1
    fi
    exit 0
fi
exit 0
DOCKER
    cat > "$bin_dir/curl" <<'CURL'
#!/usr/bin/env bash
if [[ " $* " == *'https://'* && ${HTTPS_CURL_FAIL:-0} == 1 ]]; then printf '000'; else printf '200'; fi
CURL
    cat > "$bin_dir/git" <<'GIT'
#!/usr/bin/env bash
if [[ ${1:-} == pull ]]; then printf 'GIT_PULL\n' >> "$EVENTS"; fi
if [[ ${1:-} == pull && ${GIT_PULL_FAIL:-0} == 1 ]]; then exit 1; fi
if [[ ${1:-} == fetch ]]; then printf 'GIT_FETCH %s\n' "$*" >> "$EVENTS"; fi
if [[ ${1:-} == fetch && ${GIT_FETCH_FAIL:-0} == 1 ]]; then exit 1; fi
if [[ ${1:-} == switch ]]; then printf 'GIT_SWITCH %s\n' "$*" >> "$EVENTS"; fi
if [[ ${1:-} == checkout && ${2:-} == --detach && ${GIT_CHECKOUT_FAIL:-0} == 1 ]]; then exit 1; fi
exec "$REAL_GIT" "$@"
GIT
    cat > "$bin_dir/cat" <<'CAT'
#!/usr/bin/env bash
if [[ ${VANISH_OWNER_FILE:-0} == 1 && ${1:-} == "${OSPOS_DATA_DIR:-}/.shop-command.lock/command" ]]; then
    rm -f -- "$1"
    exit 1
fi
exec "$REAL_CAT" "$@"
CAT
    chmod +x "$bin_dir/docker" "$bin_dir/curl" "$bin_dir/git" "$bin_dir/cat"
    cat > "$bin_dir/powershell.exe" <<'POWERSHELL'
#!/usr/bin/env bash
set -euo pipefail
command_text="$*"
if [[ $command_text == *'-File'*'backup.ps1'* && $command_text != *'schedule-backup.ps1'* ]]; then
    kind='scheduled'
    [[ $command_text != *'--kind manual'* ]] || kind=manual
    [[ $command_text != *'--kind update'* ]] || kind=update
    [[ $command_text != *'--kind handover'* ]] || kind=handover
    printf 'BACKUP\nBACKUP_KIND=%s\n' "$kind" >> "$EVENTS"
    mkdir -p -- "$OSPOS_DATA_DIR/backups"
    [[ $kind == scheduled ]] || printf '%s\n' "$kind" > "$OSPOS_DATA_DIR/backups/ospos-backup-20260924-010101.tar.gz.kind"
    printf '2026-09-24T07:17:21Z result=ok archive=ospos-backup-20260924-010101.tar.gz size=1 deleted=0 copy=%s copy_deleted=0 message=ok\n' \
        "${BACKUP_COPY_VALUE:-none}" >> "$OSPOS_DATA_DIR/backups/backup.log"
    exit 0
fi
if [[ $command_text == *'-File'*'protect-client.ps1'* ]]; then
    printf 'PROTECT_CLIENT %s\n' "$command_text" >> "$EVENTS"
    exit "${PS_PROTECT_STATUS:-0}"
fi
if [[ $command_text == *'-File'*'schedule-backup.ps1'* ]]; then
    printf 'SCHEDULE_BACKUP %s\n' "$command_text" >> "$EVENTS"
    exit "${PS_SCHEDULE_STATUS:-0}"
fi
if [[ $command_text == *'-File'*'shop-tasks.ps1'* ]]; then
    printf 'SHOP_TASKS %s\n' "$command_text" >> "$EVENTS"
    exit 0
fi
if [[ $command_text == *'Get-Volume'* ]]; then printf 'NTFS\r\n'; exit 0; fi
if [[ $command_text == *'Get-NetTCPConnection'* ]]; then exit "${PS_LISTENER_STATUS:-0}"; fi
if [[ $command_text == *'Get-NetIPAddress'* ]]; then printf '%s\r\n' "${PS_SHOP_ADDRESS:-missing}"; exit 0; fi
if [[ $command_text == *'Get-Acl'* ]]; then
    case ${PS_ACL_MODE:-ok} in
        ok) printf 'ok\r\n' ;;
        inherited) printf 'inherited\r\n' ;;
        everyone) printf 'S-1-1-0\r\n' ;;
        authenticated) printf 'S-1-5-11\r\n' ;;
        users) printf 'S-1-5-32-545\r\n' ;;
        other) printf 'other:SHOP-PC\\Staff\r\n' ;;
        deny) printf 'deny\r\n' ;;
        unreadable) exit 1 ;;
    esac
    exit 0
fi
if [[ $command_text == *'ConvertFrom-Json'* ]]; then
    case ${PS_DOCKER_SETTING:-true} in
        true|false) printf '%s\r\n' "$PS_DOCKER_SETTING" ;;
        *) exit 1 ;;
    esac
    exit 0
fi
if [[ $command_text == *'Get-ScheduledTaskInfo'* ]]; then
    case ${PS_TASK_MODE:-present} in
        present) printf 'present|2026-12-15 15:00:00|0\r\n' ;;
        missing) printf 'missing\r\n' ;;
        failed) exit 1 ;;
    esac
    exit 0
fi
if [[ $command_text == *'OSPOS daily backup'* && $command_text == *'OSPOS hourly backup'* ]]; then
    if [[ ${PS_DAILY_TASK_MODE:-missing} == present || ${PS_TASK_MODE:-present} != present ]]; then
        printf 'needs-update\r\n'
    else
        printf 'current\r\n'
    fi
    exit 0
fi
if [[ $command_text == *'Get-ScheduledTask'* ]]; then
    if [[ $command_text == *'OSPOS daily backup'* ]]; then
        [[ ${PS_DAILY_TASK_MODE:-missing} == present ]] && printf 'present\r\n' || printf 'missing\r\n'
        exit 0
    fi
    if [[ $command_text == *'OSPOS hourly backup'* ]]; then
        case ${PS_TASK_MODE:-present} in
            missing) exit 1 ;;
            failed) exit 1 ;;
            *) exit 0 ;;
        esac
    fi
    case ${PS_TASK_MODE:-present} in
        missing) printf 'missing\r\n'; exit 0 ;;
        failed) exit 1 ;;
        *) printf 'present\r\n'; exit 0 ;;
    esac
fi
exit 0
POWERSHELL
    cat > "$bin_dir/cygpath" <<'CYGPATH'
#!/usr/bin/env bash
set -euo pipefail
case $1 in
    -w)
        case $2 in
            *schedule-backup.ps1) printf 'C:\\shop\\scripts\\schedule-backup.ps1\r\n' ;;
            *backup.ps1) printf 'C:\\shop\\scripts\\backup.ps1\r\n' ;;
            *protect-client.ps1) printf 'C:\\shop\\scripts\\protect-client.ps1\r\n' ;;
            *shop-tasks.ps1) printf 'C:\\shop\\scripts\\shop-tasks.ps1\r\n' ;;
            *) printf 'C:\\OSPOS\\Client\\secrets\r\n' ;;
        esac
        ;;
    -u) printf '%s\r\n' "${COPY_FOLDER_LOCAL:-$2}" ;;
    *) exit 1 ;;
esac
CYGPATH
    cat > "$bin_dir/shutdown.exe" <<'SHUTDOWN'
#!/usr/bin/env bash
set -euo pipefail
lock_directory="$OSPOS_DATA_DIR/.shop-command.lock"
lock_state=free
lock_command=none
if [[ -d $lock_directory ]]; then
    lock_state=held
    [[ ! -r $lock_directory/command ]] || lock_command=$(<"$lock_directory/command")
fi
printf 'SHUTDOWN %s lock=%s command=%s' "$*" "$lock_state" "$lock_command" >> "$EVENTS"
if [[ -n ${OSPOS_PROGRESS_DIR:-} && -f ${OSPOS_PROGRESS_DIR}/shop-progress.json ]]; then
    printf ' progress=%s' "$(<"$OSPOS_PROGRESS_DIR/shop-progress.json")" >> "$EVENTS"
fi
if [[ " $* " == *' -s -t 60 '* ]]; then
    if [[ -f $OSPOS_DATA_DIR/shop-shutdown-pending ]]; then
        printf ' pending=%s' "$(<"$OSPOS_DATA_DIR/shop-shutdown-pending")" >> "$EVENTS"
    else
        printf ' pending=missing' >> "$EVENTS"
    fi
fi
printf '\n' >> "$EVENTS"
if [[ ${OPEN_DURING_SHUTDOWN:-0} == 1 && " $* " == *' -s '* ]]; then
    if ./shop open-request >/dev/null 2>&1; then open_status=0; else open_status=$?; fi
    printf 'OPEN_DURING_SHUTDOWN exit=%s\n' "$open_status" >> "$EVENTS"
fi
exit "${SHUTDOWN_EXIT_CODE:-0}"
SHUTDOWN
    cat > "$bin_dir/uname" <<'UNAME'
#!/usr/bin/env bash
set -euo pipefail
if [[ ${WINDOWS_MODE:-0} == 1 ]]; then printf 'MINGW64_NT-10.0\n'; else exec "${REAL_UNAME:-/usr/bin/uname}" "$@"; fi
UNAME
    cat > "$bin_dir/ss" <<'SS'
#!/usr/bin/env bash
exit 0
SS
    chmod +x "$bin_dir/powershell.exe" "$bin_dir/cygpath" "$bin_dir/shutdown.exe" "$bin_dir/uname" "$bin_dir/ss"
    printf '%s\n' "$old_image_id" > "$state_dir/app_image_id"
    printf '%s\n' "$old_image_id" > "$state_dir/develop_image_id"
    printf '%s\n' "$old_image_id" > "$state_dir/rollback_image_id"
    printf '%s\n' "$old_image_id" > "$state_dir/update_source_image_id"
    printf '%s\n' "$digest_old" > "$state_dir/local_digest"
    printf '%s\n' "$digest_old" > "$state_dir/app_digest"
    : > "$event_file"
    : > "$docker_log"
}

# Convert an image tag into the safe filename used by the fake Docker registry.
test_tag_key() {
    local tag=${1#hassanshamseddine/osposlb:}
    tag=${tag//[^a-zA-Z0-9]/_}
    printf '%s' "$tag"
}

# Publish one moving or fixed tag in the fake Docker registry.
publish_image_tag() {
    local tag=$1 digest=$2 key
    key=$(test_tag_key "$tag")
    printf '%s\n' "$digest" > "$state_dir/remote_digest_$key"
}

# Publish a moving branch tag and the fixed image for one source commit.
publish_branch_tip() {
    local branch=$1 commit=$2 digest=$3
    publish_image_tag "hassanshamseddine/osposlb:$branch" "$digest"
    publish_image_tag "hassanshamseddine/osposlb:$branch-${commit:0:7}" "$digest"
}

# Give a branch image a local ID and digest in the fake Docker daemon.
set_local_branch_image() {
    local branch=$1 image_id=$2 digest=$3 key
    key=$(test_tag_key "hassanshamseddine/osposlb:$branch")
    printf '%s\n' "$image_id" > "$state_dir/local_image_$key"
    printf '%s\n' "$digest" > "$state_dir/local_digest_$key"
}

# Install the requested and followed branch values in a test client.
set_wanted_branch() {
    local branch=$1
    sed -i '/^OSPOS_BRANCH=/d' "$data_dir/ospos.conf"
    if [[ $branch != develop ]]; then
        printf 'OSPOS_BRANCH=%s\n' "$branch" >> "$data_dir/ospos.conf"
    fi
}

# Install the requested and followed branch values in a test client.
set_shop_branch() {
    local branch=$1
    set_wanted_branch "$branch"
    if [[ $branch != develop ]]; then
        printf 'INSTALLED_BRANCH=%s\n' "$branch" > "$data_dir/installed-branch.conf"
    else
        rm -f -- "$data_dir/installed-branch.conf"
    fi
    set_local_branch_image "$branch" "$old_image_id" "$digest_old"
    printf '%s\n' "$old_image_id" > "$state_dir/app_image_id"
    printf '%s\n' "$digest_old" > "$state_dir/app_digest"
}

# Write the setup command used by first-install branch tests.
write_first_install_stub() {
    cat > "$checkout/scripts/setup-client.sh" <<'SETUP'
#!/usr/bin/env bash
set -euo pipefail
printf 'OSPOS_HTTP_PORT=18080\nOSPOS_BACKUP_DESTINATION=backups\n' > "$OSPOS_DATA_DIR/ospos.conf"
mkdir -p -- "$OSPOS_DATA_DIR/uploads" "$OSPOS_DATA_DIR/backups" "$OSPOS_DATA_DIR/secrets"
printf 'database.default.database=ospos\n' > "$OSPOS_DATA_DIR/secrets/app.env"
printf 'New shop\n' > "$OSPOS_DATA_DIR/db-state.txt"
SETUP
    chmod +x "$checkout/scripts/setup-client.sh"
}

# Create and publish a remote mislmani branch based on the current develop tip.
make_mislmani_history() {
    "$real_git" -C "$seed_repo" switch -c mislmani "$latest_commit" >/dev/null 2>&1
    printf 'mislmani feature\n' > "$seed_repo/branch.txt"
    "$real_git" -C "$seed_repo" add branch.txt
    "$real_git" -C "$seed_repo" commit -m 'mislmani feature' >/dev/null
    mislmani_commit=$("$real_git" -C "$seed_repo" rev-parse HEAD)
    "$real_git" -C "$seed_repo" push origin mislmani >/dev/null 2>&1
    publish_branch_tip mislmani "$mislmani_commit" "$digest_new"
}

# Merge the published branch into develop with the merge history used by the switch guard.
merge_mislmani_into_develop() {
    "$real_git" -C "$seed_repo" switch develop >/dev/null 2>&1
    "$real_git" -C "$seed_repo" merge --no-ff mislmani -m 'Merge mislmani into develop' >/dev/null 2>&1
    "$real_git" -C "$seed_repo" push origin develop >/dev/null 2>&1
    latest_commit=$("$real_git" -C "$seed_repo" rev-parse HEAD)
    publish_branch_tip develop "$latest_commit" "$digest_new"
}

# Create shop settings, the uploads folder, and simulated database state for one test.
prepare_client_data() {
    mkdir -p -- "$data_dir/backups" "$data_dir/rollback" "$data_dir/secrets" "$data_dir/uploads"
    printf 'OSPOS_HTTP_PORT=18080\nOSPOS_BACKUP_DESTINATION=backups\n' > "$data_dir/ospos.conf"
    printf 'database.default.database=ospos\n' > "$data_dir/secrets/app.env"
    printf 'Monday sale\n' > "$data_dir/db-state.txt"
    create_backup_archive "$data_dir/backups/ospos-backup-20260924-010001.tar.gz" "$data_dir/db-state.txt"
}

# Prepare the fixed Windows client path inside the throwaway checkout.
prepare_windows_client() {
    windows_client_dir="$checkout/C:/OSPOS/Client"
    mkdir -p -- "$windows_client_dir/backups" "$windows_client_dir/rollback" "$windows_client_dir/secrets"
    printf "OSPOS_HTTP_PORT=18080\nOSPOS_BACKUP_DESTINATION=backups\nOSPOS_BACKUP_COPY_TO=''\n" > "$windows_client_dir/ospos.conf"
    printf 'database.default.database=ospos\ndatabase.default.username=admin\ndatabase.default.password=shop-test-secret\ndatabase.default.DBPrefix=ospos_\n' \
        > "$windows_client_dir/secrets/app.env"
    printf 'Windows shop test\n' > "$windows_client_dir/db-state.txt"
}

# Fail if an output file contains text that should be absent.
assert_not_contains() {
    local file=$1 unexpected=$2
    if grep -Fq -- "$unexpected" "$file"; then
        printf 'Expected not to find %s in %s\n' "$unexpected" "$file" >&2
        cat "$file" >&2
        exit 1
    fi
}

# Create a backup archive with the restore files and an optional database name.
create_backup_archive() {
    local archive_path=$1 database_source=$2 database_name=${3:-ospos} stage_dir checksum_line checksum
    stage_dir="$case_root/archive-seed"
    rm -rf -- "$stage_dir"
    mkdir -p -- "$stage_dir/uploads/item_pics"
    cp -- "$database_source" "$stage_dir/database.sql"
    checksum_line=$(sha256sum "$stage_dir/database.sql")
    checksum=${checksum_line%% *}
    cat > "$stage_dir/manifest.txt" <<MANIFEST
Backup format: 1
Database name: $database_name
Contents: database.sql, uploads/
Database SHA-256: $checksum
MANIFEST
    tar -czf "$archive_path" -C "$stage_dir" database.sql manifest.txt uploads
    rm -rf -- "$stage_dir"
}

# Add a hard link whose archive target is missing.
create_dangling_hardlink_archive() {
    local archive_path=$1 database_source=$2 stage_dir checksum_line checksum raw_archive
    stage_dir="$case_root/dangling-hardlink-seed"
    raw_archive="$case_root/dangling-hardlink.tar"
    rm -rf -- "$stage_dir"
    mkdir -p -- "$stage_dir/uploads/item_pics"
    cp -- "$database_source" "$stage_dir/database.sql"
    checksum_line=$(sha256sum "$stage_dir/database.sql")
    checksum=${checksum_line%% *}
    cat > "$stage_dir/manifest.txt" <<MANIFEST
Backup format: 1
Database name: ospos
Contents: database.sql, uploads/
Database SHA-256: $checksum
MANIFEST
    printf 'image bytes\n' > "$stage_dir/uploads/item_pics/a-target"
    ln -- "$stage_dir/uploads/item_pics/a-target" "$stage_dir/uploads/item_pics/z-dangling"
    tar --no-recursion -cf "$raw_archive" -C "$stage_dir" \
        database.sql manifest.txt uploads uploads/item_pics uploads/item_pics/a-target uploads/item_pics/z-dangling
    tar --delete --file="$raw_archive" uploads/item_pics/a-target
    if ! tar -tvf "$raw_archive" | awk '$1 ~ /^h/ && index($0, "uploads/item_pics/z-dangling link to uploads/item_pics/a-target") { found = 1 } END { exit !found }'; then
        printf 'Could not create the expected dangling hard-link archive entry.\n' >&2
        exit 1
    fi
    if grep -Fqx 'uploads/item_pics/a-target' < <(tar -tf "$raw_archive"); then
        printf 'The dangling hard-link archive still contains its target.\n' >&2
        exit 1
    fi
    gzip -c "$raw_archive" > "$archive_path"
    rm -rf -- "$stage_dir" "$raw_archive"
}

# Save a valid archived rollback point, checksums, and optional source image ID.
write_rollback_record() {
    local commit=$1 active=$2 pending=$3 from_commit=$4 from_digest=$5 from_image_id=${6:-} archive hash archive_path
    archive=ospos-backup-20260924-000001.tar.gz
    archive_path="$data_dir/rollback/$archive"
    create_backup_archive "$archive_path" "$data_dir/db-state.txt"
    hash=$(sha256sum "$archive_path")
    hash=${hash%% *}
    cat > "$data_dir/rollback.conf" <<RECORD
ROLLBACK_COMMIT=$commit
ROLLBACK_ARCHIVE=$archive
ROLLBACK_ARCHIVE_SHA256=$hash
ROLLBACK_DATE=2026-09-24 07:17:21 EEST
ROLLBACK_IMAGE=$old_image_id
ROLLBACK_ACTIVE=$active
UPDATE_PENDING=$pending
ROLLBACK_FROM_COMMIT=$from_commit
ROLLBACK_FROM_DIGEST=$from_digest
ROLLBACK_FROM_IMAGE_ID=$from_image_id
RECORD
}

# Run the shop command with the test stubs and save its output.
run_shop() {
    local target=$1
    shift
    (
        cd "$checkout"
        REAL_GIT="$real_git" REAL_UNAME="$real_uname" REAL_CAT="$real_cat" REAL_MKDIR="$real_mkdir" STATE_DIR="$state_dir" DOCKER_LOG="$docker_log" EVENTS="$event_file" \
            REMOTE_DIGEST="$remote_digest" PULLED_IMAGE_ID="${PULLED_IMAGE_ID_OVERRIDE:-$new_image_id}" \
            OSPOS_DATA_DIR="$data_dir" OSPOS_PROGRESS_DIR="${OSPOS_PROGRESS_DIR-}" HOME="$case_root/home" PATH="${SHOP_TEST_PATH:-$bin_dir:$PATH}" \
            ./shop "$target" "$@"
    ) > "$output_file" 2>&1
}

# Run the shop command with a typed line on standard input.
run_shop_with_input() {
    local input=$1 target=$2
    shift 2
    (
        cd "$checkout"
        printf '%s\n' "$input" | REAL_GIT="$real_git" REAL_UNAME="$real_uname" STATE_DIR="$state_dir" DOCKER_LOG="$docker_log" EVENTS="$event_file" \
            REMOTE_DIGEST="$remote_digest" PULLED_IMAGE_ID="${PULLED_IMAGE_ID_OVERRIDE:-$new_image_id}" \
            OSPOS_DATA_DIR="$data_dir" HOME="$case_root/home" PATH="${SHOP_TEST_PATH:-$bin_dir:$PATH}" \
            ./shop "$target" "$@"
    ) > "$output_file" 2>&1
}

# Fail with a short message when an expected output line is missing.
assert_contains() {
    local file=$1 expected=$2
    if ! grep -Fq -- "$expected" "$file"; then
        printf 'Expected to find %s in %s\n' "$expected" "$file" >&2
        cat "$file" >&2
        exit 1
    fi
}

# Write an old lock record without asking the shop to judge its owner process.
write_old_lock() {
    mkdir -p -- "$data_dir/.shop-command.lock"
    printf '987654321\n' > "$data_dir/.shop-command.lock/pid"
    printf '%s\n' "$(hostname 2>/dev/null || uname -n)" > "$data_dir/.shop-command.lock/host"
    printf 'backup\n' > "$data_dir/.shop-command.lock/command"
    printf '2026-09-24T07:17:21Z\n' > "$data_dir/.shop-command.lock/started"
    printf '%s\n' "$(( $(date +%s) - 90 ))" > "$data_dir/.shop-command.lock/started_epoch"
}

# Return the first event line number for an exact event name.
event_line() {
    awk -v event="$1" '$0 == event { print NR; exit }' "$event_file"
}

# Ensure an update after rollback saves a fresh point with the sales made since rollback.
test_update_after_rollback_saves_fresh_point() {
    make_case update-after-rollback
    printf 'Tuesday sale\nWednesday sale\nThursday sale\nFriday sale\n' >> "$data_dir/db-state.txt"
    write_rollback_record "$base_commit" 1 0 "$middle_commit" "$digest_old"
    remote_digest=$digest_new
    if ! run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_ARCHIVE=ospos-backup-20260924-010101.tar.gz"
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_IMAGE=$old_image_id"
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_ACTIVE=0"
    tar -xOzf "$data_dir/rollback/ospos-backup-20260924-010101.tar.gz" database.sql > "$case_root/saved-db.txt"
    assert_contains "$case_root/saved-db.txt" 'Tuesday sale'
    assert_contains "$case_root/saved-db.txt" 'sale during image pull'
    [[ $(cat "$state_dir/rollback_image_id") == "$old_image_id" ]]
}

# Ensure the backup is taken after the image download but before Git updates code.
test_update_backup_follows_image_pull() {
    make_case update-backup-order
    local pull_count
    remote_digest=$digest_new
    if ! run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$event_file" 'BACKUP_KIND=update'
    tar -xOzf "$data_dir/rollback/ospos-backup-20260924-010101.tar.gz" database.sql > "$case_root/saved-db.txt"
    assert_contains "$case_root/saved-db.txt" 'sale during image pull'
    if ! grep -Fq 'pull ospos' "$docker_log"; then
        printf 'Update did not pull only the ospos image.\n' >&2
        cat "$docker_log" >&2
        exit 1
    fi
    pull_line=$(event_line PULL)
    backup_line=$(event_line BACKUP)
    git_line=$(event_line GIT_PULL)
    up_line=$(event_line COMPOSE_UP)
    (( pull_line > 0 && pull_line < backup_line && backup_line < git_line && git_line < up_line ))
    pull_count=$(grep -Ec 'compose .* pull' "$docker_log" || true)
    [[ $pull_count == 1 ]] || { printf 'Update must pull exactly one service.\n' >&2; cat "$docker_log" >&2; exit 1; }
}

# Check that an interrupted update blocks start, keeps the old image pinned, and can retry.
check_interrupted_update_recovery() {
    assert_contains "$data_dir/update.in-progress" "UPDATE_SOURCE_IMAGE_ID=$old_image_id"
    [[ $(cat "$state_dir/update_source_image_id") == "$old_image_id" ]]
    : > "$event_file"
    : > "$docker_log"
    if run_shop start; then
        printf 'Expected start to refuse while an update is incomplete.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Recovery command: ./shop update'
    [[ $(cat "$state_dir/app_image_id") == "$old_image_id" ]]
    if grep -Fq 'COMPOSE_UP' "$event_file"; then
        printf 'Start ran Compose up while the update was incomplete.\n' >&2
        exit 1
    fi
    if ! run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
    [[ ! -e $data_dir/update.in-progress ]]
    [[ $(cat "$state_dir/rollback_image_id") == "$old_image_id" ]]
    [[ $(cat "$state_dir/app_image_id") == "$new_image_id" ]]
}

# Keep the old app image safe when the image pull fails after changing its local tag.
test_pull_failure_blocks_start_and_retries() {
    make_case pull-failure
    remote_digest=$digest_new
    if PULL_FAIL=1 run_shop update --yes; then
        printf 'Expected the simulated partial image pull to fail.\n' >&2
        exit 1
    fi
    check_interrupted_update_recovery
}

# Keep the old app image safe when the backup fails after the image pull.
test_backup_failure_blocks_start_and_retries() {
    make_case backup-failure
    remote_digest=$digest_new
    if BACKUP_FAIL=1 run_shop update --yes; then
        printf 'Expected the simulated backup to fail.\n' >&2
        exit 1
    fi
    check_interrupted_update_recovery
}

# Keep the old app image safe when the update stops after a successful image pull.
test_interruption_after_pull_blocks_start_and_retries() {
    make_case interrupted-after-pull
    remote_digest=$digest_new
    if PULL_INTERRUPT=1 run_shop update --yes; then
        printf 'Expected the simulated interruption after pull to fail.\n' >&2
        exit 1
    fi
    check_interrupted_update_recovery
}

# Keep start blocked after the rollback point is saved but the code pull fails.
test_code_pull_failure_blocks_start_and_retries() {
    make_case code-pull-failure
    remote_digest=$digest_new
    if GIT_PULL_FAIL=1 run_shop update --yes; then
        printf 'Expected the simulated code pull to fail.\n' >&2
        exit 1
    fi
    assert_contains "$data_dir/rollback.conf" 'UPDATE_PENDING=1'
    assert_contains "$data_dir/rollback.conf" 'ROLLBACK_ARCHIVE=ospos-backup-20260924-010101.tar.gz'
    : > "$event_file"
    : > "$docker_log"
    if run_shop start; then
        printf 'Expected start to refuse after the code pull failed.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Recovery command: ./shop rollback'
    [[ $(cat "$state_dir/app_image_id") == "$old_image_id" ]]
    if grep -Fq 'COMPOSE_UP' "$event_file"; then
        printf 'Start ran Compose up while the update was pending.\n' >&2
        exit 1
    fi
    if ! run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$data_dir/rollback.conf" 'UPDATE_PENDING=0'
    assert_contains "$data_dir/rollback.conf" 'ROLLBACK_ARCHIVE=ospos-backup-20260924-010101.tar.gz'
    [[ ! -e $data_dir/update.in-progress ]]
}

# Ensure a second rollback refuses before it stops the running app.
test_second_rollback_is_refused() {
    make_case second-rollback
    write_rollback_record "$base_commit" 1 0 "$middle_commit" "$digest_old"
    if run_shop rollback --yes; then
        printf 'Expected the second rollback to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'A rollback is already active'
    assert_contains "$output_file" 'Nothing was changed. Safe next step: ./shop start'
    [[ ! -s $docker_log ]]
    [[ ! -e $data_dir/rollback.unfinished ]]
    if ! run_shop restore ARCHIVE=ospos-backup-20260924-010001.tar.gz --yes; then cat "$output_file" >&2; exit 1; fi
}

# Ensure a damaged rollback archive fails gzip validation before the app is stopped.
test_damaged_rollback_archive_is_checked_first() {
    make_case damaged-rollback
    local archive hash
    archive=ospos-backup-20260924-000001.tar.gz
    printf 'truncated gzip data' > "$data_dir/rollback/$archive"
    hash=$(sha256sum "$data_dir/rollback/$archive")
    hash=${hash%% *}
    cat > "$data_dir/rollback.conf" <<RECORD
ROLLBACK_COMMIT=$base_commit
ROLLBACK_ARCHIVE=$archive
ROLLBACK_ARCHIVE_SHA256=$hash
ROLLBACK_DATE=2026-09-24 07:17:21 EEST
ROLLBACK_IMAGE=$old_image_id
ROLLBACK_ACTIVE=0
UPDATE_PENDING=0
RECORD
    if run_shop rollback --yes; then
        printf 'Expected the damaged rollback archive to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'not a valid gzip archive'
    [[ ! -s $docker_log ]]
    [[ ! -e $data_dir/rollback.unfinished ]]
}

# Refuse an invalid archive before a plain restore stops the running app.
test_restore_validates_archive_before_stopping() {
    make_case invalid-restore-archive
    printf 'not a backup\n' > "$case_root/unexpected.txt"
    tar -czf "$data_dir/backups/ospos-backup-20260924-010002.tar.gz" -C "$case_root" unexpected.txt
    if run_shop restore ARCHIVE=ospos-backup-20260924-010002.tar.gz --yes; then
        printf 'Expected a plain restore with invalid archive contents to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'unexpected member: unexpected.txt'
    [[ ! -s $docker_log ]]
    [[ ! -e $data_dir/restore.unfinished ]]
}

# Refuse a backup for a different configured database before stopping the app.
test_restore_refuses_archive_for_another_database() {
    make_case restore-database-mismatch
    create_backup_archive "$data_dir/backups/ospos-backup-20260924-010002.tar.gz" \
        "$data_dir/db-state.txt" other_shop
    if run_shop restore ARCHIVE=ospos-backup-20260924-010002.tar.gz --yes; then
        printf 'Expected a backup for another database to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'belongs to database other_shop, not the configured shop database ospos'
    [[ ! -s $docker_log ]]
    [[ ! -e $data_dir/restore.unfinished ]]
}

# Never let a plain restore remove the marker for an unfinished rollback.
test_restore_does_not_clear_unfinished_rollback() {
    make_case restore-keeps-rollback-marker
    write_rollback_record "$base_commit" 0 0 '' ''
    : > "$data_dir/rollback.unfinished"
    if run_shop restore ARCHIVE=ospos-backup-20260924-010001.tar.gz --yes; then
        printf 'Expected restore to refuse while rollback is unfinished.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'A rollback did not finish'
    assert_contains "$output_file" 'Recovery command: ./shop rollback'
    [[ -e $data_dir/rollback.unfinished ]]
    [[ ! -s $docker_log ]]
}

# Refuse a valid gzip archive that does not contain a restorable backup before stopping.
test_rollback_rejects_archive_without_backup_entries() {
    make_case incomplete-backup-archive
    local archive hash
    archive=ospos-backup-20260924-000001.tar.gz
    write_rollback_record "$base_commit" 0 0 '' ''
    printf 'not a backup\n' > "$case_root/unexpected.txt"
    tar -czf "$data_dir/rollback/$archive" -C "$case_root" unexpected.txt
    hash=$(sha256sum "$data_dir/rollback/$archive")
    hash=${hash%% *}
    sed -i "s/^ROLLBACK_ARCHIVE_SHA256=.*/ROLLBACK_ARCHIVE_SHA256=$hash/" "$data_dir/rollback.conf"
    if run_shop rollback --yes; then
        printf 'Expected an archive without database.sql to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'unexpected member: unexpected.txt'
    [[ ! -s $docker_log ]]
    [[ ! -e $data_dir/rollback.unfinished ]]
}

# Reject a legacy archive whose SQL dump no longer matches its manifest checksum.
test_legacy_rollback_rejects_bad_manifest_checksum() {
    make_case legacy-bad-manifest
    local archive stage_dir
    archive=ospos-backup-20260924-000001.tar.gz
    write_rollback_record "$base_commit" 0 0 '' ''
    stage_dir="$case_root/bad-manifest"
    mkdir -p -- "$stage_dir"
    tar -xzf "$data_dir/rollback/$archive" -C "$stage_dir"
    printf 'changed dump\n' > "$stage_dir/database.sql"
    tar -czf "$data_dir/rollback/$archive" -C "$stage_dir" database.sql manifest.txt uploads
    sed -i '/^ROLLBACK_ARCHIVE_SHA256=/d' "$data_dir/rollback.conf"
    if run_shop rollback --yes; then
        printf 'Expected a legacy archive with a bad database checksum to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'database checksum does not match its manifest'
    if grep -Fq 'ROLLBACK_ARCHIVE_SHA256=' "$data_dir/rollback.conf"; then
        printf 'An invalid legacy archive must not receive a saved checksum.\n' >&2
        exit 1
    fi
    [[ ! -s $docker_log ]]
}

# Require the archive uploads entry to be a directory before stopping the app.
test_rollback_rejects_non_directory_uploads_entry() {
    make_case invalid-uploads-entry
    local archive stage_dir hash
    archive=ospos-backup-20260924-000001.tar.gz
    write_rollback_record "$base_commit" 0 0 '' ''
    stage_dir="$case_root/bad-uploads"
    mkdir -p -- "$stage_dir"
    tar -xzf "$data_dir/rollback/$archive" -C "$stage_dir"
    rm -rf -- "$stage_dir/uploads"
    printf 'not a directory\n' > "$stage_dir/uploads"
    tar -czf "$data_dir/rollback/$archive" -C "$stage_dir" database.sql manifest.txt uploads
    hash=$(sha256sum "$data_dir/rollback/$archive")
    hash=${hash%% *}
    sed -i "s/^ROLLBACK_ARCHIVE_SHA256=.*/ROLLBACK_ARCHIVE_SHA256=$hash/" "$data_dir/rollback.conf"
    if run_shop rollback --yes; then
        printf 'Expected a non-directory uploads entry to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'uploads/ entry is not a directory'
    [[ ! -s $docker_log ]]
}

# Refuse a dangling upload hard link before any restore command runs.
test_rollback_rejects_dangling_upload_hardlink() {
    make_case dangling-upload-hardlink
    local archive hash
    archive=ospos-backup-20260924-000001.tar.gz
    write_rollback_record "$base_commit" 0 0 '' ''
    create_dangling_hardlink_archive "$data_dir/rollback/$archive" "$data_dir/db-state.txt"
    hash=$(sha256sum "$data_dir/rollback/$archive")
    hash=${hash%% *}
    sed -i "s/^ROLLBACK_ARCHIVE_SHA256=.*/ROLLBACK_ARCHIVE_SHA256=$hash/" "$data_dir/rollback.conf"
    if run_shop rollback --yes; then
        printf 'Expected a dangling upload hard link to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'could not be fully extracted'
    [[ ! -s $docker_log ]]
    [[ ! -e $data_dir/rollback.unfinished ]]
}

# Add a checksum to a valid legacy rollback record that predates checksum storage.
test_legacy_rollback_record_gets_checksum() {
    make_case legacy-rollback-checksum
    local hash
    write_rollback_record "$base_commit" 0 0 '' ''
    sed -i '/^ROLLBACK_ARCHIVE_SHA256=/d' "$data_dir/rollback.conf"
    hash=$(sha256sum "$data_dir/rollback/ospos-backup-20260924-000001.tar.gz")
    hash=${hash%% *}
    if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'old rollback record had no archive checksum'
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_ARCHIVE_SHA256=$hash"
}

# Keep an invalid legacy rollback record unchanged when its image check fails.
test_legacy_checksum_waits_for_rollback_validation() {
    make_case legacy-checksum-late-write
    write_rollback_record "$base_commit" 0 0 '' ''
    sed -i '/^ROLLBACK_ARCHIVE_SHA256=/d' "$data_dir/rollback.conf"
    printf '%s\n' "$new_image_id" > "$state_dir/rollback_image_id"
    if run_shop rollback --yes; then
        printf 'Expected the mismatched rollback image to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'rollback image tag does not match'
    if grep -Fq 'ROLLBACK_ARCHIVE_SHA256=' "$data_dir/rollback.conf"; then
        printf 'An invalid legacy rollback record must not receive a saved checksum.\n' >&2
        exit 1
    fi
    [[ ! -s $docker_log ]] || ! grep -Fq 'compose ' "$docker_log"
}

# Treat an empty checksum field as a damaged record instead of a legacy record.
test_rollback_rejects_empty_checksum_field() {
    make_case empty-rollback-checksum
    write_rollback_record "$base_commit" 0 0 '' ''
    sed -i 's/^ROLLBACK_ARCHIVE_SHA256=.*/ROLLBACK_ARCHIVE_SHA256=/' "$data_dir/rollback.conf"
    if run_shop rollback --yes; then
        printf 'Expected an empty rollback checksum field to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'saved rollback archive checksum is invalid'
    [[ ! -s $docker_log ]]
}

# Check update and rollback tools before contacting Docker or changing the shop.
test_archive_tools_are_checked_before_update_and_rollback() {
    make_case missing-archive-tools
    restricted_path="$case_root/restricted-bin"
    mkdir -p -- "$restricted_path"
    for utility in bash uname dirname basename mkdir rm rmdir; do
        ln -s "$(type -P "$utility")" "$restricted_path/$utility"
    done
    if SHOP_TEST_PATH=$restricted_path run_shop update --yes; then
        printf 'Expected update to refuse when archive tools are missing.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Missing required update and rollback tools: sha256sum gzip tar'
    [[ ! -s $docker_log ]]
    : > "$output_file"
    if SHOP_TEST_PATH=$restricted_path run_shop rollback --yes; then
        printf 'Expected rollback to refuse when archive tools are missing.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Missing required update and rollback tools: sha256sum gzip tar'
    [[ ! -s $docker_log ]]
}

# Refuse tracked edits and non-ignored untracked files before update or rollback work.
test_update_and_rollback_refuse_untracked_files() {
    make_case update-untracked
    printf 'local file\n' > "$checkout/operator-notes.txt"
    if run_shop update --yes; then
        printf 'Expected update to refuse a non-ignored untracked file.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'operator-notes.txt'
    assert_contains "$output_file" 'Move or delete these files'
    [[ ! -s $docker_log ]]

    make_case rollback-untracked
    write_rollback_record "$base_commit" 0 0 '' ''
    printf 'local file\n' > "$checkout/operator-notes.txt"
    if run_shop rollback --yes; then
        printf 'Expected rollback to refuse a non-ignored untracked file.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'operator-notes.txt'
    assert_contains "$output_file" 'Move or delete these files'
    [[ ! -s $docker_log ]]
}

# Allow ignored files because git status does not report them as local work.
test_update_allows_ignored_untracked_files() {
    make_case ignored-untracked
    printf 'shop-test-ignored\n' >> "$checkout/.git/info/exclude"
    printf 'ignored file\n' > "$checkout/shop-test-ignored"
    remote_digest=$digest_new
    if ! run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Updated to commit:'
}

# Preserve restore phase codes and classify uncertain Docker exits without Docker.
test_restore_launcher_preserves_database_phase_status() {
    make_case restore-launcher-phase
    mkdir -p -- "$data_dir/uploads" "$data_dir/secrets"
    : > "$data_dir/secrets/app.env"
    local status=0
    if OSPOS_DATA_DIR="$data_dir" DOCKER_LOG="$docker_log" PATH="$bin_dir:$PATH" \
        bash "$source_root/scripts/restore.sh" --archive "$case_root/missing.tar.gz" --yes > "$output_file" 2>&1; then
        printf 'Expected local restore validation to return its pre-database phase code.\n' >&2
        exit 1
    else
        status=$?
    fi
    [[ $status == 20 ]]
    [[ ! -s $docker_log ]]
    printf 'stub archive\n' > "$case_root/restore.tar.gz"
    status=0
    if RESTORE_DOCKER_EXIT=20 OSPOS_DATA_DIR="$data_dir" DOCKER_LOG="$docker_log" PATH="$bin_dir:$PATH" \
        bash "$source_root/scripts/restore.sh" --archive "$case_root/restore.tar.gz" --yes > "$output_file" 2>&1; then
        printf 'Expected the restore launcher to preserve exit code 20.\n' >&2
        exit 1
    else
        status=$?
    fi
    [[ $status == 20 ]]
    [[ ! -e $data_dir/restore.unfinished ]]
    : > "$data_dir/restore.unfinished"
    status=0
    if RESTORE_DOCKER_EXIT=20 OSPOS_DATA_DIR="$data_dir" DOCKER_LOG="$docker_log" PATH="$bin_dir:$PATH" \
        bash "$source_root/scripts/restore.sh" --archive "$case_root/restore.tar.gz" --yes > "$output_file" 2>&1; then
        printf 'Expected code 20 to preserve an earlier restore marker.\n' >&2
        exit 1
    else
        status=$?
    fi
    [[ $status == 20 ]]
    [[ -f $data_dir/restore.unfinished ]]
    rm -f -- "$data_dir/restore.unfinished"
    status=0
    if RESTORE_DOCKER_EXIT=125 OSPOS_DATA_DIR="$data_dir" DOCKER_LOG="$docker_log" PATH="$bin_dir:$PATH" bash "$source_root/scripts/restore.sh" --archive "$case_root/restore.tar.gz" --yes > "$output_file" 2>&1; then
        printf 'Expected a container launch failure to map to exit code 21.\n' >&2
        exit 1
    else
        status=$?
    fi
    [[ $status == 21 ]]
    [[ -f $data_dir/restore.unfinished ]]
    status=0
    if RESTORE_DOCKER_EXIT=137 OSPOS_DATA_DIR="$data_dir" DOCKER_LOG="$docker_log" PATH="$bin_dir:$PATH" \
        bash "$source_root/scripts/restore.sh" --archive "$case_root/restore.tar.gz" --yes > "$output_file" 2>&1; then
        printf 'Expected a killed restore container to map to exit code 21.\n' >&2
        exit 1
    else
        status=$?
    fi
    [[ $status == 21 ]]
    [[ -f $data_dir/restore.unfinished ]]
    status=0
    if RESTORE_DOCKER_EXIT=21 OSPOS_DATA_DIR="$data_dir" DOCKER_LOG="$docker_log" PATH="$bin_dir:$PATH" \
        bash "$source_root/scripts/restore.sh" --archive "$case_root/restore.tar.gz" --yes > "$output_file" 2>&1; then
        printf 'Expected the restore launcher to return the database-phase exit code.\n' >&2
        exit 1
    else
        status=$?
    fi
    [[ $status == 21 ]]
    [[ -f $data_dir/restore.unfinished ]]
    status=0
    if RESTORE_DOCKER_EXIT=0 OSPOS_DATA_DIR="$data_dir" DOCKER_LOG="$docker_log" PATH="$bin_dir:$PATH" \
        bash "$source_root/scripts/restore.sh" --archive "$case_root/restore.tar.gz" --yes > "$output_file" 2>&1; then
        status=0
    else
        status=$?
        cat "$output_file" >&2
        exit 1
    fi
    [[ $status == 0 ]]
    [[ ! -e $data_dir/restore.unfinished ]]
    [[ ! -e $data_dir/.shop-command.lock ]]
}

# Use the shop lock, marker owner, and default client folder for direct restores.
test_direct_restore_lock_marker_and_default_directory() {
    make_case direct-restore-lock
    local status=0 default_home default_client
    mkdir -p -- "$data_dir/uploads" "$data_dir/secrets"
    : > "$data_dir/secrets/app.env"
    printf 'stub archive\n' > "$case_root/restore.tar.gz"
    mkdir -p -- "$data_dir/.shop-command.lock"
    : > "$data_dir/restore.unfinished"
    : > "$docker_log"
    if RESTORE_DOCKER_EXIT=0 OSPOS_DATA_DIR="$data_dir" DOCKER_LOG="$docker_log" PATH="$bin_dir:$PATH" \
        bash "$source_root/scripts/restore.sh" --archive "$case_root/restore.tar.gz" --yes > "$output_file" 2>&1; then
        printf 'Expected a direct restore to stop when the shared lock is held.\n' >&2
        exit 1
    else
        status=$?
    fi
    [[ $status == 20 ]]
    assert_contains "$output_file" 'Another shop command or backup is running'
    [[ ! -s $docker_log ]]
    [[ -f $data_dir/restore.unfinished ]]
    rmdir -- "$data_dir/.shop-command.lock"

    mkdir -p -- "$data_dir/.shop-command.lock"
    printf '12345\n' > "$data_dir/.shop-command.lock/pid"
    : > "$docker_log"
    status=0
    if OSPOS_SHOP_LOCK_HELD=1 RESTORE_DOCKER_EXIT=0 OSPOS_DATA_DIR="$data_dir" DOCKER_LOG="$docker_log" PATH="$bin_dir:$PATH" \
        bash "$source_root/scripts/restore.sh" --archive "$case_root/restore.tar.gz" --yes > "$output_file" 2>&1; then
        status=0
    else
        status=$?
        cat "$output_file" >&2
        exit 1
    fi
    [[ $status == 0 ]]
    [[ -f $data_dir/.shop-command.lock/pid ]]
    [[ -f $data_dir/restore.unfinished ]]
    [[ -s $docker_log ]]
    rm -rf -- "$data_dir/.shop-command.lock" "$data_dir/restore.unfinished"

    default_home="$case_root/default-home"
    default_client="$case_root/C:/OSPOS/Client"
    mkdir -p -- "$default_client/uploads" "$default_client/secrets"
    : > "$default_client/secrets/app.env"
    status=0
    if (cd "$case_root" && env -u OSPOS_DATA_DIR HOME="$default_home" RESTORE_DOCKER_EXIT=21 DOCKER_LOG="$docker_log" PATH="$bin_dir:$PATH" \
        bash "$source_root/scripts/restore.sh" --archive "$case_root/restore.tar.gz" --yes > "$output_file" 2>&1); then
        printf 'Expected the default-folder restore stub to preserve its failure status.\n' >&2
        exit 1
    else
        status=$?
    fi
    [[ $status == 21 ]]
    [[ -f $default_client/restore.unfinished ]]
    [[ ! -e $default_client/.shop-command.lock ]]
}

# Refuse direct shell restores during unfinished update and rollback recovery.
test_direct_restore_refuses_update_and_rollback_recovery() {
    make_case direct-restore-recovery
    mkdir -p -- "$data_dir/uploads" "$data_dir/secrets"
    : > "$data_dir/secrets/app.env"
    printf 'stub archive\n' > "$case_root/restore.tar.gz"
    local status=0

    : > "$data_dir/rollback.unfinished"
    if OSPOS_SHOP_LOCK_HELD=1 OSPOS_DATA_DIR="$data_dir" DOCKER_LOG="$docker_log" PATH="$bin_dir:$PATH" \
        bash "$source_root/scripts/restore.sh" --archive "$case_root/restore.tar.gz" --yes > "$output_file" 2>&1; then
        printf 'Expected direct restore to refuse an unfinished rollback.\n' >&2
        exit 1
    else
        status=$?
    fi
    [[ $status == 20 ]]
    assert_contains "$output_file" 'Error: A rollback did not finish, so the database state is unknown.'
    assert_contains "$output_file" 'Recovery command: ./shop rollback'
    [[ ! -s $docker_log ]]
    rm -f -- "$data_dir/rollback.unfinished"

    : > "$data_dir/update.in-progress"
    if OSPOS_DATA_DIR="$data_dir" DOCKER_LOG="$docker_log" PATH="$bin_dir:$PATH" \
        bash "$source_root/scripts/restore.sh" --archive "$case_root/restore.tar.gz" --yes > "$output_file" 2>&1; then
        printf 'Expected direct restore to refuse an unfinished update.\n' >&2
        exit 1
    else
        status=$?
    fi
    [[ $status == 20 ]]
    assert_contains "$output_file" 'Nothing was changed. Safe next step: ./shop update'
    [[ ! -s $docker_log ]]

    printf 'UPDATE_PENDING=1\n' > "$data_dir/rollback.conf"
    if OSPOS_DATA_DIR="$data_dir" DOCKER_LOG="$docker_log" PATH="$bin_dir:$PATH" \
        bash "$source_root/scripts/restore.sh" --archive "$case_root/restore.tar.gz" --yes > "$output_file" 2>&1; then
        printf 'Expected direct restore to advise rollback when its point is saved.\n' >&2
        exit 1
    else
        status=$?
    fi
    [[ $status == 20 ]]
    assert_contains "$output_file" 'Nothing was changed. Safe next step: ./shop rollback'
    [[ ! -s $docker_log ]]
}

# Block backup and retention during partial restore or rollback states only.
test_backup_refuses_partial_database_state() {
    make_case backup-partial-state
    mkdir -p -- "$data_dir/uploads" "$data_dir/secrets"
    : > "$data_dir/secrets/app.env"
    local marker status=0
    for marker in restore.unfinished rollback.unfinished; do
        : > "$data_dir/$marker"
        : > "$docker_log"
        if OSPOS_DATA_DIR="$data_dir" DOCKER_LOG="$docker_log" EVENTS="$event_file" PATH="$bin_dir:$PATH" \
            bash "$source_root/scripts/backup.sh" > "$output_file" 2>&1; then
            printf 'Expected backup to refuse an unfinished database operation.\n' >&2
            exit 1
        fi
        assert_contains "$output_file" 'backup and retention were not run'
        assert_contains "$data_dir/backups/backup.log" 'result=failed'
        [[ ! -s $docker_log ]]
        [[ ! -e $data_dir/.shop-command.lock ]]
        rm -f -- "$data_dir/$marker"
    done

    : > "$data_dir/update.in-progress"
    : > "$docker_log"
    if OSPOS_DATA_DIR="$data_dir" DOCKER_LOG="$docker_log" EVENTS="$event_file" PATH="$bin_dir:$PATH" \
        bash "$source_root/scripts/backup.sh" > "$output_file" 2>&1; then
        status=0
    else
        status=$?
        cat "$output_file" >&2
        exit 1
    fi
    [[ $status == 0 ]]
    assert_contains "$docker_log" 'run'
}

# Return phase exit codes from restore.sh without calling a real database or Docker.
test_container_restore_reports_both_failure_phases() {
    make_case container-restore-phases
    local restore_bin archive_path real_tar status=0
    restore_bin="$case_root/restore-bin"
    archive_path="$case_root/good-backup.tar.gz"
    mkdir -p -- "$restore_bin" "$case_root/restore-uploads"
    cat > "$restore_bin/mysql" <<'MYSQL'
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "$*" >> "$MYSQL_LOG"
has_execute=0
for argument in "$@"; do
    [[ $argument != -e && $argument != --execute ]] || has_execute=1
done
(( has_execute == 1 )) && exit 0
[[ ${RESTORE_MYSQL_FAIL:-0} != 1 ]] || exit 1
cat >/dev/null
MYSQL
    chmod +x "$restore_bin/mysql"
    cat > "$case_root/restore.env" <<'ENV'
database.default.database = ospos
database.default.username = admin
database.default.password = stub-password
ENV
    printf 'invalid archive\n' > "$case_root/invalid-backup.tar.gz"
    cat > "$restore_bin/mktemp" <<'MKTEMP'
#!/usr/bin/env bash
exit 42
MKTEMP
    chmod +x "$restore_bin/mktemp"
    if MYSQL_LOG="$case_root/mysql.log" PATH="$restore_bin:$PATH" \
        bash "$source_root/scripts/container/restore.sh" --archive "$case_root/invalid-backup.tar.gz" \
            --uploads "$case_root/restore-uploads" --env "$case_root/restore.env" --db-host localhost --platform linux --yes \
            > "$output_file" 2>&1; then
        printf 'Expected temporary-folder creation to fail.\n' >&2
        exit 1
    else
        status=$?
    fi
    [[ $status == 20 ]]
    assert_contains "$output_file" 'Restore command failed with status'
    [[ ! -s $case_root/mysql.log ]]
    rm -f -- "$restore_bin/mktemp"

    if MYSQL_LOG="$case_root/mysql.log" PATH="$restore_bin:$PATH" \
        bash "$source_root/scripts/container/restore.sh" --archive "$case_root/invalid-backup.tar.gz" \
            --uploads "$case_root/restore-uploads" --env "$case_root/restore.env" --db-host localhost --platform linux --yes \
            > "$output_file" 2>&1; then
        printf 'Expected archive validation to fail before database restore.\n' >&2
        exit 1
    else
        status=$?
    fi
    [[ $status == 20 ]]
    [[ ! -s $case_root/mysql.log ]]
    create_backup_archive "$archive_path" "$data_dir/db-state.txt"
    real_tar=$(type -P tar)
    cat > "$restore_bin/tar" <<'TAR'
#!/usr/bin/env bash
[[ ${1:-} != -xzf ]] || exit 42
exec "$REAL_TAR" "$@"
TAR
    chmod +x "$restore_bin/tar"
    status=0
    if REAL_TAR="$real_tar" MYSQL_LOG="$case_root/mysql.log" PATH="$restore_bin:$PATH" \
        bash "$source_root/scripts/container/restore.sh" --archive "$archive_path" \
            --uploads "$case_root/restore-uploads" --env "$case_root/restore.env" --db-host localhost --platform linux --yes \
            > "$output_file" 2>&1; then
        printf 'Expected a raw archive extraction failure to map to exit code 20.\n' >&2
        exit 1
    else
        status=$?
    fi
    [[ $status == 20 ]]
    assert_contains "$output_file" 'Restore command failed with status'
    [[ ! -s $case_root/mysql.log ]]
    rm -f -- "$restore_bin/tar"
    status=0
    if MYSQL_LOG="$case_root/mysql.log" RESTORE_MYSQL_FAIL=1 PATH="$restore_bin:$PATH" \
        bash "$source_root/scripts/container/restore.sh" --archive "$archive_path" \
            --uploads "$case_root/restore-uploads" --env "$case_root/restore.env" --db-host localhost --platform linux --yes \
            > "$output_file" 2>&1; then
        printf 'Expected the simulated database import to fail.\n' >&2
        exit 1
    else
        status=$?
    fi
    [[ $status == 21 ]]
    assert_contains "$output_file" 'Database restore failed'
    assert_contains "$case_root/mysql.log" 'SELECT 1'
}

# Restore from the current checkout before switching to the saved rollback commit.
test_rollback_restores_before_checkout() {
    make_case rollback-restore-order
    write_rollback_record "$base_commit" 0 0 '' ''
    "$real_git" -C "$checkout" pull --ff-only origin develop >/dev/null 2>&1
    if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$event_file" "RESTORE_HEAD=$latest_commit"
    [[ $("$real_git" -C "$checkout" rev-parse HEAD) == "$base_commit" ]]
    assert_contains "$data_dir/rollback.conf" 'ROLLBACK_ACTIVE=1'
    [[ ! -e $data_dir/rollback.unfinished ]]
    [[ ! -e $data_dir/restore.unfinished ]]
}

# Finish the client recovery path without replacing its saved rolled-back-from values.
test_rollback_retry_keeps_recorded_source_values() {
    make_case rollback-retry-recorded-source
    write_rollback_record "$base_commit" 0 0 "$latest_commit" "$digest_new" "$new_image_id"
    "$real_git" -C "$checkout" checkout --detach "$base_commit" >/dev/null 2>&1
    : > "$data_dir/rollback.unfinished"
    "$real_git" -C "$checkout" switch develop >/dev/null 2>&1
    "$real_git" -C "$checkout" pull --ff-only origin develop >/dev/null 2>&1
    if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_FROM_COMMIT=$latest_commit"
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_FROM_DIGEST=$digest_new"
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_FROM_IMAGE_ID=$new_image_id"
    [[ $("$real_git" -C "$checkout" rev-parse HEAD) == "$base_commit" ]]
    [[ ! -e $data_dir/rollback.unfinished ]]
    [[ ! -e $data_dir/restore.unfinished ]]
}

# Keep rollback recovery state after checkout failure and finish on the next retry.
test_rollback_retries_after_checkout_failure() {
    make_case rollback-checkout-retry
    write_rollback_record "$base_commit" 0 0 '' ''
    "$real_git" -C "$checkout" pull --ff-only origin develop >/dev/null 2>&1
    if GIT_CHECKOUT_FAIL=1 run_shop rollback --yes; then
        printf 'Expected the saved-code checkout to fail after restore.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Recovery command: ./shop rollback'
    assert_not_contains "$output_file" 'Recovery command: git switch develop'
    assert_contains "$event_file" "RESTORE_HEAD=$latest_commit"
    [[ -e $data_dir/rollback.unfinished ]]
    [[ ! -e $data_dir/restore.unfinished ]]
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_FROM_COMMIT=$latest_commit"
    if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    [[ $("$real_git" -C "$checkout" rev-parse HEAD) == "$base_commit" ]]
    [[ ! -e $data_dir/rollback.unfinished ]]
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_FROM_COMMIT=$latest_commit"
}

# Recover after rollback checks out pre-fix code while local develop trails the fixed remote.
test_rollback_recovers_from_pre_fix_saved_code() {
    local pre_fix_commit fixed_commit restore_count expected_advice actual_advice
    make_case rollback-pre-fix-saved-code
    "$real_git" -C "$seed_repo" checkout -b pre-fix "$latest_commit" >/dev/null 2>&1
    "$real_git" -C "$source_root" show 693e31202:shop > "$seed_repo/shop"
    "$real_git" -C "$source_root" show 693e31202:scripts/restore.sh > "$seed_repo/scripts/restore.sh"
    chmod +x "$seed_repo/shop" "$seed_repo/scripts/restore.sh"
    "$real_git" -C "$seed_repo" add shop scripts/restore.sh
    "$real_git" -C "$seed_repo" commit -m 'pre-fix rollback recovery code' >/dev/null
    pre_fix_commit=$("$real_git" -C "$seed_repo" rev-parse HEAD)
    "$real_git" -C "$seed_repo" checkout develop >/dev/null 2>&1
    "$real_git" -C "$seed_repo" merge --ff-only pre-fix >/dev/null 2>&1
    "$real_git" -C "$seed_repo" push origin develop >/dev/null 2>&1
    cp -- "$source_root/shop" "$seed_repo/shop"
    cp -- "$source_root/scripts/restore.sh" "$seed_repo/scripts/restore.sh"
    chmod +x "$seed_repo/shop" "$seed_repo/scripts/restore.sh"
    "$real_git" -C "$seed_repo" add shop scripts/restore.sh
    "$real_git" -C "$seed_repo" commit -m 'restore fixed rollback recovery code' >/dev/null
    fixed_commit=$("$real_git" -C "$seed_repo" rev-parse HEAD)
    "$real_git" -C "$seed_repo" push origin develop >/dev/null 2>&1
    latest_commit=$fixed_commit
    "$real_git" -C "$checkout" fetch origin develop >/dev/null 2>&1
    "$real_git" -C "$checkout" reset --hard "$pre_fix_commit" >/dev/null 2>&1
    [[ $("$real_git" -C "$checkout" rev-parse develop) == "$pre_fix_commit" ]]
    [[ $("$real_git" -C "$checkout" rev-parse origin/develop) == "$fixed_commit" ]]
    if grep -Fq 'rollback_checkout_succeeded' < <("$real_git" -C "$checkout" show develop:shop); then
        printf 'Expected local develop to keep the pre-fix shop launcher.\n' >&2
        exit 1
    fi
    if grep -Fq 'OSPOS_RESTORE_FOR_ROLLBACK' < <("$real_git" -C "$checkout" show develop:scripts/restore.sh); then
        printf 'Expected local develop to keep the pre-fix restore guard.\n' >&2
        exit 1
    fi
    "$real_git" -C "$checkout" checkout --detach "$fixed_commit" >/dev/null 2>&1
    base_commit=$pre_fix_commit
    write_rollback_record "$base_commit" 0 0 "$latest_commit" "$digest_old" "$old_image_id"

    if ROLLBACK_APP_UP_FAIL=1 run_shop rollback --yes; then
        printf 'Expected the saved-image start to fail after checking out the pre-fix code.\n' >&2
        exit 1
    fi
    expected_advice=$'Recovery command: git switch develop\nRecovery command: git pull --ff-only origin develop\nRecovery command: ./shop rollback'
    actual_advice=$(grep -F 'Recovery command:' "$output_file")
    [[ $actual_advice == "$expected_advice" ]]
    [[ -z $("$real_git" -C "$checkout" symbolic-ref --quiet --short HEAD 2>/dev/null || true) ]]
    [[ $("$real_git" -C "$checkout" rev-parse HEAD) == "$pre_fix_commit" ]]
    [[ -e $data_dir/rollback.unfinished ]]
    [[ -z $("$real_git" -C "$checkout" status --porcelain --untracked-files=all) ]]
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_FROM_COMMIT=$latest_commit"

    "$real_git" -C "$checkout" switch develop >/dev/null 2>&1
    [[ $("$real_git" -C "$checkout" branch --show-current) == develop ]]
    [[ $("$real_git" -C "$checkout" rev-parse HEAD) == "$pre_fix_commit" ]]
    "$real_git" -C "$checkout" pull --ff-only origin develop >/dev/null 2>&1
    [[ $("$real_git" -C "$checkout" rev-parse HEAD) == "$fixed_commit" ]]
    if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    [[ $("$real_git" -C "$checkout" rev-parse HEAD) == "$pre_fix_commit" ]]
    [[ ! -e $data_dir/rollback.unfinished ]]
    [[ ! -e $data_dir/restore.unfinished ]]
    [[ ! -e $data_dir/update.in-progress ]]
    assert_contains "$data_dir/rollback.conf" 'ROLLBACK_ACTIVE=1'
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_FROM_COMMIT=$latest_commit"
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_FROM_DIGEST=$digest_old"
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_FROM_IMAGE_ID=$old_image_id"
    restore_count=$(grep -Fc "RESTORE_HEAD=$latest_commit" "$event_file")
    [[ $restore_count == 2 ]]
}

# Give detached saved-code checkouts the same recovery advice as post-checkout failures.
test_status_advises_switch_from_detached_saved_commit() {
    make_case status-detached-rollback-recovery
    write_rollback_record "$base_commit" 0 0 '' ''
    : > "$data_dir/rollback.unfinished"
    if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Recovery command: ./shop rollback'
    assert_not_contains "$output_file" 'Recovery command: git switch develop'

    "$real_git" -C "$checkout" checkout --detach "$base_commit" >/dev/null 2>&1
    if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Recovery command: git switch develop'
    assert_contains "$output_file" 'Recovery command: git pull --ff-only origin develop'
    assert_contains "$output_file" 'Recovery command: ./shop rollback'
}

# Recover an update that already saved a rollback point and clear its update marker.
test_rollback_recovers_update_pending() {
    make_case rollback-update-pending
    write_rollback_record "$base_commit" 0 1 '' ''
    printf 'UPDATE_SOURCE_IMAGE_ID=%s\n' "$old_image_id" > "$data_dir/update.in-progress"
    "$real_git" -C "$checkout" pull --ff-only origin develop >/dev/null 2>&1
    if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$event_file" "RESTORE_HEAD=$latest_commit"
    assert_contains "$data_dir/rollback.conf" 'UPDATE_PENDING=0'
    [[ ! -e $data_dir/update.in-progress ]]
    [[ ! -e $data_dir/rollback.unfinished ]]
    [[ ! -e $data_dir/restore.unfinished ]]
}

# Save the rolled-back code and image digests, and clear any restore marker on success.
test_rollback_records_source_version() {
    make_case rollback-source-record
    write_rollback_record "$base_commit" 0 0 '' ''
    : > "$data_dir/restore.unfinished"
    "$real_git" -C "$checkout" pull --ff-only origin develop >/dev/null 2>&1
    if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_FROM_COMMIT=$latest_commit"
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_FROM_DIGEST=$digest_old"
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_FROM_IMAGE_ID=$old_image_id"
    assert_contains "$data_dir/rollback.conf" 'ROLLBACK_ACTIVE=1'
    [[ ! -e $data_dir/rollback.unfinished ]]
    [[ ! -e $data_dir/restore.unfinished ]]
    [[ ! -e $data_dir/.shop-command.lock ]]
}

# Block an update when the rolled-back image digest is still published, even if code advanced.
test_update_blocks_rolled_back_image_digest() {
    make_case rolled-version-warning
    write_rollback_record "$base_commit" 1 0 "$middle_commit" "$digest_old"
    remote_digest=$digest_old
    if run_shop update --yes; then
        printf 'Expected update to stop while the rolled-back image digest is still published.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Update is blocked until the published image digest changes'
    assert_contains "$output_file" 'Nothing was changed. Safe next step: ./shop start'
    [[ ! -e $data_dir/backups/ospos-backup-20260924-010101.tar.gz ]]
    if grep -Fq 'PULL' "$event_file"; then
        printf 'Update pulled the rolled-back image.\n' >&2
        exit 1
    fi
}

# Clear a failed pre-backup update marker when the retry finds the old image still published.
test_update_retry_clears_marker_after_broken_image_guard() {
    make_case update-retry-rolled-image
    write_rollback_record "$base_commit" 1 0 "$middle_commit" "$digest_old"
    remote_digest=$digest_new
    if PULL_FAIL=1 run_shop update --yes; then
        printf 'Expected the first update pull to fail.\n' >&2
        exit 1
    fi
    [[ -e $data_dir/update.in-progress ]]
    assert_contains "$data_dir/update.in-progress" "UPDATE_SOURCE_IMAGE_ID=$old_image_id"
    [[ $(<"$state_dir/app_image_id") == "$old_image_id" ]]

    : > "$event_file"
    : > "$docker_log"
    remote_digest=$digest_old
    if run_shop update --yes; then
        printf 'Expected the update retry to stop while the rolled-back image is published.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Update is blocked until the published image digest changes'
    assert_contains "$output_file" 'Nothing was changed. Safe next step: ./shop start'
    [[ ! -e $data_dir/update.in-progress ]]
    if grep -Fq 'PULL' "$event_file"; then
        printf 'The retry pulled the rolled-back image after the guard fired.\n' >&2
        exit 1
    fi

    if ! run_shop start; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$event_file" 'COMPOSE_UP'
    [[ $(<"$state_dir/app_image_id") == "$old_image_id" ]]
}

# Keep restore refused during update recovery and use rollback when its point exists.
test_missing_update_source_image_requires_manual_recovery_and_rollback() {
    make_case missing-update-source
    write_rollback_record "$base_commit" 0 1 '' ''
    printf 'UPDATE_SOURCE_IMAGE_ID=%s\n' "$old_image_id" > "$data_dir/update.in-progress"
    if SOURCE_IMAGE_ID_MISSING=1 run_shop update --yes; then
        printf 'Expected update retry to stop when its pinned image is missing.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'pinned app image is missing'
    assert_contains "$output_file" 'docs/operations-runbook.md#recover-a-missing-pinned-image'
    assert_contains "$output_file" 'Recovery command: ./shop rollback'
    : > "$docker_log"
    if run_shop restore ARCHIVE=ospos-backup-20260924-010001.tar.gz --yes; then
        printf 'Restore must stay refused while the update marker exists.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Restore is refused while an update is unfinished'
    assert_contains "$output_file" 'Nothing was changed. Safe next step: ./shop rollback'
    if grep -Fq 'compose stop' "$docker_log"; then exit 1; fi
    [[ -e $data_dir/update.in-progress ]]
    [[ ! -e $data_dir/rollback.unfinished ]]
    if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    [[ ! -e $data_dir/update.in-progress ]]
    assert_contains "$data_dir/rollback.conf" 'UPDATE_PENDING=0'
    assert_contains "$event_file" RESTORE
    assert_contains "$event_file" COMPOSE_UP
}

# Use the saved image ID guard when the source digest is missing.
test_update_with_missing_rollback_digest_uses_image_id_guard() {
    make_case missing-rollback-digest
    write_rollback_record "$base_commit" 0 0 '' ''
    "$real_git" -C "$checkout" pull --ff-only origin develop >/dev/null 2>&1
    if ! SOURCE_DIGEST_MISSING=1 run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'current app image digest could not be recorded'
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_FROM_IMAGE_ID=$old_image_id"
    if ! grep -Fxq 'ROLLBACK_FROM_DIGEST=' "$data_dir/rollback.conf"; then
        printf 'Expected rollback to save an empty source digest.\n' >&2
        cat "$data_dir/rollback.conf" >&2
        exit 1
    fi
    remote_digest=$digest_new
    if PULL_SAME_IMAGE=1 run_shop update --yes; then
        printf 'Expected update to refuse the image that was rolled back.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'matches the image that was rolled back'
    [[ ! -e $data_dir/update.in-progress ]]
    if grep -Fq 'BACKUP' "$event_file"; then
        printf 'Update took a backup after pulling the rolled-back image.\n' >&2
        exit 1
    fi
    if ! run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$data_dir/rollback.conf" 'ROLLBACK_ACTIVE=0'
}

# Refuse --yes when rollback saved neither image identifier.
test_update_requires_typed_unknown_image_confirmation() {
    make_case unknown-rollback-image
    write_rollback_record "$base_commit" 0 0 '' ''
    "$real_git" -C "$checkout" pull --ff-only origin develop >/dev/null 2>&1
    if ! SOURCE_DIGEST_MISSING=1 SOURCE_IMAGE_ID_MISSING=1 run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$data_dir/rollback.conf" 'ROLLBACK_FROM_DIGEST='
    assert_contains "$data_dir/rollback.conf" 'ROLLBACK_FROM_IMAGE_ID='
    remote_digest=$digest_new
    if run_shop update --yes; then
        printf 'Expected --yes to be refused when both rollback image identifiers are missing.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" '--yes cannot override this check'
    if grep -Fq 'PULL' "$event_file"; then
        printf 'Update pulled an image without either rollback image identifier.\n' >&2
        exit 1
    fi
    if run_shop update --yes --allow-unknown-image; then
        printf 'Expected a typed confirmation to require an interactive terminal.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Run update in a terminal with --allow-unknown-image'
    if grep -Fq 'PULL' "$event_file"; then
        printf 'Update pulled an image without a typed unknown-image confirmation.\n' >&2
        exit 1
    fi
}

# Restart after a first pre-import failure and keep earlier or uncertain restore markers.
test_restore_failure_hints_match_restore_phase() {
    make_case restore-failure
    if RESTORE_EXIT_CODE=20 run_shop restore ARCHIVE=ospos-backup-20260924-010001.tar.gz --yes; then
        printf 'Expected the pre-database restore stub to fail.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Nothing was changed; restarting the shop'
    [[ ! -e $data_dir/restore.unfinished ]]
    assert_contains "$event_file" 'COMPOSE_UP'

    : > "$event_file"
    if RESTORE_EXIT_CODE=21 run_shop restore ARCHIVE=ospos-backup-20260924-010001.tar.gz --yes; then
        printf 'Expected the post-database restore stub to fail.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'The database may be partial'
    assert_contains "$output_file" 'Recovery command: ./shop restore ARCHIVE=<known-good-backup>'
    [[ -f $data_dir/restore.unfinished ]]
    : > "$event_file"
    : > "$docker_log"
    if grep -Fq 'then run ./shop start' "$output_file"; then
        printf 'Restore suggested starting after database work may have begun.\n' >&2
        exit 1
    fi
    if RESTORE_EXIT_CODE=20 run_shop restore ARCHIVE=ospos-backup-20260924-010001.tar.gz --yes; then
        printf 'Expected a pre-database restore retry to fail.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Restore did not complete'
    assert_contains "$output_file" 'Recovery command: ./shop restore ARCHIVE=<known-good-backup>'
    [[ -f $data_dir/restore.unfinished ]]
    if grep -Fq 'up -d --pull never ospos' "$docker_log"; then
        printf 'A pre-import retry started the app while an earlier restore marker existed.\n' >&2
        exit 1
    fi
    if grep -Fq 'then run ./shop start' "$output_file"; then
        printf 'Restore suggested starting after an earlier partial restore.\n' >&2
        exit 1
    fi
    if RESTORE_EXIT_CODE=1 run_shop restore ARCHIVE=ospos-backup-20260924-010001.tar.gz --yes; then
        printf 'Expected an unclassified restore stub failure.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'The database may be partial'
    [[ -f $data_dir/restore.unfinished ]]
    if grep -Fq 'then run ./shop start' "$output_file"; then
        printf 'Restore suggested starting after an unclassified failure.\n' >&2
        exit 1
    fi
    [[ ! -e $data_dir/.shop-command.lock ]]
}

# Suggest a restore when an active rollback makes another rollback unavailable.
test_restore_advice_during_active_rollback() {
    make_case restore-advice-active-rollback
    write_rollback_record "$base_commit" 1 0 "$middle_commit" "$digest_old"
    : > "$data_dir/restore.unfinished"
    if run_shop start; then
        printf 'Expected start to refuse the unfinished restore.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Recovery command: ./shop restore ARCHIVE=<known-good-backup>'
    if grep -Fq './shop rollback' "$output_file"; then
        printf 'Restore recovery advice suggested a rollback that is blocked while rollback is active.\n' >&2
        exit 1
    fi

    : > "$docker_log"
    if run_shop rollback; then
        printf 'Expected another rollback to be refused while rollback is active.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'A rollback is already active'
    [[ ! -s $docker_log ]]

    if ! RESTORE_EXIT_CODE=0 run_shop restore ARCHIVE=ospos-backup-20260924-010001.tar.gz --yes; then
        cat "$output_file" >&2
        exit 1
    fi
    [[ ! -e $data_dir/restore.unfinished ]]
}

# Keep a failed restore blocked from start and update until a later restore succeeds.
test_restore_marker_blocks_start_and_update_until_success() {
    make_case restore-marker-retry
    if RESTORE_EXIT_CODE=21 run_shop restore ARCHIVE=ospos-backup-20260924-010001.tar.gz --yes; then
        printf 'Expected a possibly partial restore to fail.\n' >&2
        exit 1
    fi
    [[ -f $data_dir/restore.unfinished ]]
    : > "$docker_log"
    if run_shop start; then
        printf 'Expected start to refuse an unfinished restore.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'restore did not complete successfully'
    [[ ! -s $docker_log ]]
    : > "$docker_log"
    if run_shop update --yes; then
        printf 'Expected update to refuse an unfinished restore.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'restore did not complete successfully'
    [[ ! -s $docker_log ]]
    if ! RESTORE_EXIT_CODE=0 run_shop restore ARCHIVE=ospos-backup-20260924-010001.tar.gz --yes; then
        cat "$output_file" >&2
        exit 1
    fi
    [[ ! -e $data_dir/restore.unfinished ]]
    assert_contains "$docker_log" 'compose'
    [[ ! -e $data_dir/.shop-command.lock ]]
}

# Leave a persistent marker when the restore process is interrupted after launch.
test_interrupted_restore_leaves_marker() {
    make_case interrupted-restore
    if RESTORE_EXIT_CODE=137 run_shop restore ARCHIVE=ospos-backup-20260924-010001.tar.gz --yes; then
        printf 'Expected an interrupted restore to fail.\n' >&2
        exit 1
    fi
    [[ -f $data_dir/restore.unfinished ]]
    assert_contains "$output_file" 'Recovery command: ./shop restore ARCHIVE=<known-good-backup>'
    [[ ! -e $data_dir/.shop-command.lock ]]
}

# Ensure Windows always uses the agreed client folder even when the environment sets another path.
test_windows_client_path_ignores_environment() {
    make_case windows-client-path
    cat > "$bin_dir/uname" <<'UNAME'
#!/usr/bin/env bash
printf 'MINGW64_NT-10.0\n'
UNAME
    cat > "$bin_dir/powershell.exe" <<'POWERSHELL'
#!/usr/bin/env bash
if [[ $* == *Get-Volume* ]]; then printf 'NTFS\n'; fi
POWERSHELL
    chmod +x "$bin_dir/uname" "$bin_dir/powershell.exe"
    (
        cd "$checkout"
        REAL_GIT="$real_git" STATE_DIR="$state_dir" DOCKER_LOG="$docker_log" EVENTS="$event_file" \
            REMOTE_DIGEST="$digest_new" PULLED_IMAGE_ID="$new_image_id" \
            OSPOS_DATA_DIR="$case_root/wrong-data" HOME="$case_root/home" PATH="$bin_dir:$PATH" \
            ./shop check
    ) > "$output_file" 2>&1 || { cat "$output_file" >&2; exit 1; }
    [[ -d $checkout/C:/OSPOS/Client ]]
    [[ ! -e $case_root/wrong-data ]]
}

# Validate archives under C:/OSPOS/Client with a tar that, like Git Bash tar, reads C: as a remote host without --force-local.
test_windows_archive_validation_uses_local_tar_paths() {
    make_case windows-archive-tar
    local real_tar
    real_tar=$(type -P tar)
    cat > "$bin_dir/uname" <<'UNAME'
#!/usr/bin/env bash
printf 'MINGW64_NT-10.0\n'
UNAME
    cat > "$bin_dir/powershell.exe" <<'POWERSHELL'
#!/usr/bin/env bash
if [[ $* == *Get-Volume* ]]; then printf 'NTFS\n'; fi
POWERSHELL
    cat > "$bin_dir/tar" <<TAR
#!/usr/bin/env bash
force_local=0
for argument in "\$@"; do
    [[ \$argument == --force-local ]] && force_local=1
done
if (( force_local == 0 )); then
    for argument in "\$@"; do
        if [[ \$argument =~ ^[A-Za-z]: ]]; then
            printf 'tar (child): Cannot connect to %s: resolve failed\n' "\${argument%%:*}" >&2
            exit 2
        fi
    done
fi
exec "$real_tar" "\$@"
TAR
    chmod +x "$bin_dir/uname" "$bin_dir/powershell.exe" "$bin_dir/tar"
    data_dir="$checkout/C:/OSPOS/Client"
    prepare_client_data
    create_backup_archive "$data_dir/backups/ospos-backup-20260924-010002.tar.gz" \
        "$data_dir/db-state.txt" other_shop
    if run_shop restore ARCHIVE=ospos-backup-20260924-010002.tar.gz --yes; then
        printf 'Expected a backup for another database to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'belongs to database other_shop, not the configured shop database ospos'
    if grep -Fq 'Cannot connect to' "$output_file"; then
        cat "$output_file" >&2
        exit 1
    fi
    [[ ! -s $docker_log ]]
}

# Let status inspect a held lock, log a failed scheduled backup, and protect a live owner's lock.
test_shared_lock_blocks_parallel_commands() {
    make_case shared-lock
    mkdir -p -- "$data_dir/.shop-command.lock"
    printf '%s\n' "$$" > "$data_dir/.shop-command.lock/pid"
    printf '%s\n' "$(hostname 2>/dev/null || uname -n)" > "$data_dir/.shop-command.lock/host"
    printf 'update\n' > "$data_dir/.shop-command.lock/command"
    printf '2026-09-24T07:17:21Z\n' > "$data_dir/.shop-command.lock/started"
    printf '%s\n' "$(date +%s)" > "$data_dir/.shop-command.lock/started_epoch"
    if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Shop command lock: held'
    assert_contains "$output_file" 'age='
    assert_contains "$output_file" "pid=$$"
    assert_contains "$output_file" 'host='
    assert_contains "$output_file" 'command=update'
    mkdir -p -- "$data_dir/uploads" "$data_dir/secrets"
    : > "$data_dir/secrets/app.env"
    : > "$docker_log"
    if OSPOS_DATA_DIR="$data_dir" DOCKER_LOG="$docker_log" PATH="$bin_dir:$PATH" \
        bash "$source_root/scripts/backup.sh" > "$output_file" 2>&1; then
        printf 'Expected the scheduled backup launcher to respect the active lock.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Another shop command or backup is running'
    assert_contains "$output_file" 'age:'
    assert_contains "$data_dir/backups/backup.log" 'result=failed'
    assert_contains "$data_dir/backups/backup.log" 'age_'
    assert_contains "$data_dir/backups/backup.log" 'shop_unlock'
    [[ ! -s $docker_log ]]
    if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Last backup: '
    assert_contains "$output_file" 'result=failed'
    if run_shop unlock --yes < /dev/null; then
        printf 'Expected --yes to be insufficient to clear a lock.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Shop command lock: held'
    assert_contains "$output_file" "pid=$$"
    assert_contains "$output_file" 'No lock confirmation was given'
    [[ -d $data_dir/.shop-command.lock ]]
    if ! run_shop_with_input 'UNLOCK SHOP LOCK' unlock --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Shop command lock cleared.'
    [[ ! -e $data_dir/.shop-command.lock ]]
}

# Skip scheduled launcher runs before Docker when outside opening hours or while the shop lock is held.
test_scheduled_backup_launcher_skips() {
    make_case scheduled-backup-skips
    local launcher="$source_root/scripts/backup.sh"
    if ! (cd "$checkout" && OSPOS_DATA_DIR="$data_dir" OSPOS_BACKUP_NOW_EPOCH=1797300000 \
        DOCKER_LOG="$docker_log" PATH="$bin_dir:$PATH" bash "$launcher" --scheduled --wait-for-docker 300) \
        > "$output_file" 2>&1; then
        cat "$output_file" >&2
        exit 1
    fi
    assert_contains "$data_dir/backups/backup.log" 'result=skipped'
    assert_contains "$data_dir/backups/backup.log" 'message=outside_opening_hours'
    [[ ! -s $docker_log ]]
    : > "$data_dir/backups/backup.log"
    mkdir -p -- "$data_dir/.shop-command.lock"
    if ! (cd "$checkout" && OSPOS_DATA_DIR="$data_dir" OSPOS_BACKUP_NOW_EPOCH=1797336900 \
        DOCKER_LOG="$docker_log" PATH="$bin_dir:$PATH" bash "$launcher" --scheduled --wait-for-docker 300) \
        > "$output_file" 2>&1; then
        cat "$output_file" >&2
        exit 1
    fi
    assert_contains "$data_dir/backups/backup.log" 'result=skipped'
    assert_contains "$data_dir/backups/backup.log" 'message=shop_lock_held'
    [[ ! -s $docker_log ]]
}

# Check recovery advice for all marker, rollback, update, and lock state combinations.
test_recovery_advice_commands_are_allowed() {
    make_case recovery-advice-matrix
    local update_flag rollback_flag restore_flag lock_flag active_flag pending_flag expected archive app_image_id code_version
    archive=ospos-backup-20260924-010001.tar.gz
    create_backup_archive "$data_dir/backups/$archive" "$data_dir/db-state.txt"
    for update_flag in 0 1; do
        for rollback_flag in 0 1; do
            for restore_flag in 0 1; do
                for active_flag in 0 1; do
                    for pending_flag in 0 1; do
                        for lock_flag in 0 1; do
                            "$real_git" -C "$checkout" checkout -f develop >/dev/null 2>&1
                            "$real_git" -C "$checkout" reset --hard "$base_commit" >/dev/null
                            printf '%s\n' "$old_image_id" > "$state_dir/app_image_id"
                            printf '%s\n' "$old_image_id" > "$state_dir/develop_image_id"
                            printf '%s\n' "$old_image_id" > "$state_dir/rollback_image_id"
                            printf '%s\n' "$old_image_id" > "$state_dir/update_source_image_id"
                            printf '%s\n' "$digest_old" > "$state_dir/local_digest"
                            printf '%s\n' "$digest_old" > "$state_dir/app_digest"
                            : > "$event_file"
                            : > "$docker_log"
                            rm -f -- "$data_dir/update.in-progress" "$data_dir/rollback.unfinished" \
                                "$data_dir/restore.unfinished" "$data_dir/rollback.conf"
                            rm -rf -- "$data_dir/rollback" "$data_dir/.shop-command.lock"
                            mkdir -p -- "$data_dir/rollback"
                            (( update_flag == 0 )) || printf 'UPDATE_SOURCE_IMAGE_ID=%s\n' "$old_image_id" > "$data_dir/update.in-progress"
                            (( restore_flag == 0 )) || : > "$data_dir/restore.unfinished"
                            if (( rollback_flag == 1 || active_flag == 1 || pending_flag == 1 )); then
                                write_rollback_record "$base_commit" "$active_flag" "$pending_flag" "$middle_commit" "$digest_old" "$old_image_id"
                            fi
                            (( rollback_flag == 0 )) || : > "$data_dir/rollback.unfinished"
                            if (( lock_flag == 1 )); then write_old_lock; fi
                            if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
                            if (( lock_flag == 1 )); then
                                assert_contains "$output_file" 'Shop command lock: held'
                                assert_contains "$output_file" 'age=1m'
                                assert_contains "$output_file" 'pid=987654321'
                                assert_contains "$output_file" 'host='
                                assert_contains "$output_file" 'command=backup'
                                expected='./shop unlock'
                                assert_contains "$output_file" "Recovery command: $expected"
                                if ! run_shop_with_input 'UNLOCK SHOP LOCK' unlock; then cat "$output_file" >&2; exit 1; fi
                                if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
                            fi
                            if (( rollback_flag == 1 || pending_flag == 1 )); then
                                expected='./shop rollback'
                            elif (( restore_flag == 1 && update_flag == 1 )); then
                                expected='./shop status'
                            elif (( restore_flag == 1 )); then
                                expected='./shop restore ARCHIVE=<known-good-backup>'
                            elif (( update_flag == 1 )); then
                                expected='./shop update'
                            elif (( active_flag == 1 )); then
                                expected='./shop start'
                            else
                                expected=''
                            fi
                            if [[ -n $expected ]]; then
                                assert_contains "$output_file" "Recovery command: $expected"
                                case $expected in
                                    './shop rollback')
                                        if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
                                        ;;
                                    './shop restore ARCHIVE=<known-good-backup>')
                                        if ! run_shop restore "ARCHIVE=$archive" --yes; then cat "$output_file" >&2; exit 1; fi
                                        ;;
                                    './shop update')
                                        if ! run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
                                        ;;
                                    './shop start')
                                        if ! run_shop start; then cat "$output_file" >&2; exit 1; fi
                                        ;;
                                    './shop status')
                                        if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
                                        ;;
                                esac
                            elif grep -Fq 'Recovery command:' "$output_file"; then
                                printf 'Unexpected recovery advice with no recovery state.\n' >&2
                                cat "$output_file" >&2
                                exit 1
                            fi
                            if (( update_flag == 1 )); then
                                app_image_id=$(<"$state_dir/app_image_id")
                                code_version=$(<"$checkout/version.txt")
                                if [[ $app_image_id == "$new_image_id" && $code_version != latest ]]; then
                                    printf 'Recovery started the new image with old code.\n' >&2
                                    cat "$output_file" >&2
                                    exit 1
                                fi
                            fi
                        done
                    done
                done
            done
        done
    done
}

# Hold the client lock before setup so a second first install cannot enter setup.
test_concurrent_first_installs_share_the_lock() {
    make_case concurrent-first-install
    local first_pid
    rm -rf -- "$data_dir"
    cat > "$checkout/scripts/setup-client.sh" <<'SETUP'
#!/usr/bin/env bash
set -euo pipefail
[[ -d $OSPOS_DATA_DIR/.shop-command.lock && -f $OSPOS_DATA_DIR/.shop-command.lock/pid ]] || exit 91
count=0
[[ ! -f $SETUP_STATE ]] || count=$(<"$SETUP_STATE")
count=$((count + 1))
printf '%s\n' "$count" > "$SETUP_STATE"
if (( count == 1 )); then
    : > "$SETUP_ENTERED"
    while [[ ! -e $SETUP_RELEASE ]]; do sleep 0.02; done
else
    exit 92
fi
printf 'OSPOS_HTTP_PORT=18080\nOSPOS_BACKUP_DESTINATION=backups\n' > "$OSPOS_DATA_DIR/ospos.conf"
mkdir -p -- "$OSPOS_DATA_DIR/uploads" "$OSPOS_DATA_DIR/backups"
SETUP
    chmod +x "$checkout/scripts/setup-client.sh"
    cat > "$bin_dir/ss" <<'SS'
#!/usr/bin/env bash
exit 0
SS
    chmod +x "$bin_dir/ss"
    (
        cd "$checkout"
        REAL_GIT="$real_git" STATE_DIR="$state_dir" DOCKER_LOG="$docker_log" EVENTS="$event_file" \
            REMOTE_DIGEST="$remote_digest" PULLED_IMAGE_ID="$new_image_id" \
            OSPOS_DATA_DIR="$data_dir" HOME="$case_root/home" PATH="$bin_dir:$PATH" \
            SETUP_STATE="$case_root/setup-count" SETUP_ENTERED="$case_root/setup-entered" \
            SETUP_RELEASE="$case_root/setup-release" ./shop install --yes
    ) > "$case_root/first-install.log" 2>&1 &
    first_pid=$!
    for ((attempt = 1; attempt <= 200; attempt++)); do
        [[ -e $case_root/setup-entered ]] && break
        sleep 0.02
    done
    [[ -e $case_root/setup-entered ]] || { cat "$case_root/first-install.log" >&2; exit 1; }
    if run_shop install --yes; then
        printf 'Expected a second first install to stop at the shared lock.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Another shop command or backup is running'
    [[ $(<"$case_root/setup-count") == 1 ]]
    : > "$case_root/setup-release"
    if ! wait "$first_pid"; then cat "$case_root/first-install.log" >&2; exit 1; fi
    assert_contains "$case_root/first-install.log" 'Manual steps:'
    [[ -f $data_dir/ospos.conf ]]
    [[ ! -e $data_dir/.shop-command.lock ]]
}

# Let Linux setup populate a client folder that contains only the active lock.
test_locked_first_install_setup_accepts_lock_folder() {
    make_case locked-first-install-setup
    local setup_dir="$case_root/locked-client"
    mkdir -p -- "$setup_dir/.shop-command.lock"
    printf '12345\n' > "$setup_dir/.shop-command.lock/pid"
    bash "$source_root/scripts/container/setup-client.sh" \
        --data-directory "$setup_dir" --host-data-directory "$setup_dir" --platform linux --locked-directory \
        > "$output_file" 2>&1 || { cat "$output_file" >&2; exit 1; }
    [[ -f $setup_dir/ospos.conf ]]
    [[ -f $setup_dir/secrets/app.env ]]
    [[ -f $setup_dir/uploads/item_pics/.keep ]] || [[ -d $setup_dir/uploads/item_pics ]]
    [[ -d $setup_dir/.shop-command.lock ]]
}

# Keep Windows ACL warnings from blocking check or install prerequisites.
test_windows_secrets_folder_check() {
    make_case windows-secrets-check
    prepare_windows_client
    if ! WINDOWS_MODE=1 PS_ACL_MODE=ok run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'ok: the secrets folder is limited to the shop account.'
    assert_contains "$output_file" 'ok: the client folder is limited to SYSTEM, Administrators and the shop account.'
    if ! WINDOWS_MODE=1 PS_ACL_MODE=ok PS_DAILY_TASK_MODE=present run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'warning: the old daily backup task is still present; run ./shop schedule-backup to switch to hourly backups.'
    if ! WINDOWS_MODE=1 PS_ACL_MODE=inherited run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'warning: the secrets folder has inherited access rules; sign in to the Windows account that installed the shop and run ./shop install'
    assert_contains "$output_file" 'warning: the client folder has inherited access rules'
    assert_not_contains "$output_file" 'icacls command'
    if ! WINDOWS_MODE=1 PS_ACL_MODE=authenticated run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'warning: the client folder grants access to Authenticated Users'
    if ! WINDOWS_MODE=1 PS_ACL_MODE=other run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'warning: the client folder also gives access to SHOP-PC\Staff'
    if ! WINDOWS_MODE=1 PS_ACL_MODE=deny run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'warning: the secrets folder has a deny rule'
    if ! WINDOWS_MODE=1 PS_ACL_MODE=everyone run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'warning: the secrets folder grants access to Everyone'
    rm -rf -- "$windows_client_dir/secrets"
    if ! WINDOWS_MODE=1 run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'warning: no secrets folder yet'
}

# Repair the access of an existing Windows client folder on install, and keep installing when the repair refuses.
test_windows_install_protects_existing_client() {
    make_case windows-install-protect
    prepare_windows_client
    if ! WINDOWS_MODE=1 run_shop install --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$event_file" 'PROTECT_CLIENT'
    assert_contains "$event_file" '--data-directory C:/OSPOS/Client'
    assert_not_contains "$output_file" 'access of the client folder was not changed'
    : > "$event_file"
    if ! WINDOWS_MODE=1 PS_PROTECT_STATUS=1 run_shop install --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$event_file" 'PROTECT_CLIENT'
    assert_contains "$output_file" 'warning: the access of the client folder was not changed or not finished'
    assert_contains "$output_file" 'Manual steps:'
    : > "$event_file"
    if ! WINDOWS_MODE=1 PS_TASK_MODE=missing run_shop install --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$event_file" 'SCHEDULE_BACKUP'
    assert_contains "$event_file" '--hourly'
    assert_not_contains "$event_file" 'SHOP_TASKS'
    assert_not_contains "$event_file" 'shop-tasks.ps1'
    : > "$event_file"
    if ! WINDOWS_MODE=1 run_shop schedule-backup TIME=; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'TIME is ignored; hourly backups use the configured opening hours.'
    assert_contains "$event_file" '--hourly'
    : > "$event_file"
    if ! WINDOWS_MODE=1 run_shop schedule-backup REMOVE=1; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$event_file" '--remove'
}

# Check empty, present, and missing backup-copy folders without changing check status.
test_backup_copy_folder_check() {
    make_case backup-copy-check
    local copy_folder="$case_root/usb-backups"
    if ! run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_not_contains "$output_file" 'backup copy folder'
    mkdir -p -- "$copy_folder"
    printf "OSPOS_HTTP_PORT=18080\nOSPOS_BACKUP_DESTINATION=backups\nOSPOS_BACKUP_COPY_TO='%s'\n" "$copy_folder" > "$data_dir/ospos.conf"
    if ! run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" "ok: backup copy folder $copy_folder exists."
    printf "OSPOS_HTTP_PORT=18080\nOSPOS_BACKUP_DESTINATION=backups\nOSPOS_BACKUP_COPY_TO='%s/missing'\n" "$copy_folder" > "$data_dir/ospos.conf"
    if ! run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'warning: backup copy folder'
    printf "OSPOS_HTTP_PORT=18080\nOSPOS_BACKUP_DESTINATION=backups\nOSPOS_BACKUP_COPY_TO='a'\nOSPOS_BACKUP_COPY_TO='b'\n" > "$data_dir/ospos.conf"
    if ! run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_not_contains "$output_file" 'backup copy folder'
}

# Convert Windows USB paths through cygpath before checking for their folders.
test_windows_backup_copy_folder_check() {
    make_case windows-copy-folder-check
    prepare_windows_client
    local copy_folder="$case_root/windows-usb"
    mkdir -p -- "$copy_folder"
    printf "OSPOS_HTTP_PORT=18080\nOSPOS_BACKUP_DESTINATION=backups\nOSPOS_BACKUP_COPY_TO='E:\\OSPOS-Backups'\n" \
        > "$windows_client_dir/ospos.conf"
    if ! COPY_FOLDER_LOCAL="$copy_folder" WINDOWS_MODE=1 run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'ok: backup copy folder E:\OSPOS-Backups exists.'
    if ! COPY_FOLDER_LOCAL="$copy_folder/missing" WINDOWS_MODE=1 run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'warning: backup copy folder E:\OSPOS-Backups is missing.'
}

# Show backup copy results and warn only when a configured copy did not work.
test_backup_copy_reporting() {
    make_case backup-copy-report
    printf "OSPOS_HTTP_PORT=18080\nOSPOS_BACKUP_DESTINATION=backups\nOSPOS_BACKUP_COPY_TO=''\n" > "$data_dir/ospos.conf"
    if ! BACKUP_COPY_VALUE=- run_shop backup; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$event_file" 'BACKUP_KIND=manual'
    assert_contains "$output_file" 'Backup copy: -'
    assert_not_contains "$output_file" 'warning: the backup copy did not succeed'
    printf "OSPOS_HTTP_PORT=18080\nOSPOS_BACKUP_DESTINATION=backups\nOSPOS_BACKUP_COPY_TO='/media/usb'\n" > "$data_dir/ospos.conf"
    if ! BACKUP_COPY_VALUE=ok run_shop backup; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Backup copy: ok'
    assert_not_contains "$output_file" 'warning: the backup copy did not succeed'
    if ! BACKUP_COPY_VALUE=missing run_shop backup; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Backup copy: missing'
    assert_contains "$output_file" 'warning: the backup copy did not succeed'
}

# Remind Windows operators to share the USB folder with Docker Desktop after a failed copy.
test_windows_backup_copy_warning() {
    make_case windows-backup-copy-warning
    prepare_windows_client
    printf "OSPOS_HTTP_PORT=18080\nOSPOS_BACKUP_DESTINATION=backups\nOSPOS_BACKUP_COPY_TO='E:\\OSPOS-Backups'\n" \
        > "$windows_client_dir/ospos.conf"
    if ! WINDOWS_MODE=1 BACKUP_COPY_VALUE=missing run_shop backup; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Backup copy: missing'
    assert_contains "$output_file" 'Docker Desktop > Settings > Resources > File Sharing'
}

# Report Windows restart policies and Docker Desktop sign-in startup as checks only.
test_restart_policy_and_docker_autostart_check() {
    make_case restart-policy-check
    prepare_windows_client
    if ! WINDOWS_MODE=1 PS_DOCKER_SETTING=true OSPOS_RESTART_POLICY=always MYSQL_RESTART_POLICY=always run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'ok: the ospos container restart policy is always.'
    assert_contains "$output_file" 'ok: the mysql container restart policy is always.'
    assert_contains "$output_file" 'ok: Docker Desktop starts at login.'
    if ! WINDOWS_MODE=1 PS_DOCKER_SETTING=false OSPOS_RESTART_POLICY=no MYSQL_RESTART_POLICY=no run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'warning: the ospos container may not restart after a reboot'
    assert_contains "$output_file" 'warning: the mysql container may not restart after a reboot'
    assert_contains "$output_file" 'warning: turn on Docker Desktop > Settings > General > Start Docker Desktop when you sign in.'
    if ! WINDOWS_MODE=1 PS_DOCKER_SETTING=unreadable run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'warning: could not read the Docker Desktop start setting'
}

# Show the Windows daily backup task without making status fail when PowerShell cannot read it.
test_status_backup_task() {
    make_case status-backup-task
    prepare_windows_client
    if ! WINDOWS_MODE=1 PS_TASK_MODE=present OSPOS_BACKUP_NOW_EPOCH=1797336900 run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Backup task: present, next run 2026-12-15 15:00:00, last result 0'
    assert_contains "$output_file" 'Next hourly backup: 2026-12-15 15:00 (Beirut)'
    if ! WINDOWS_MODE=1 PS_TASK_MODE=missing PS_DAILY_TASK_MODE=present OSPOS_BACKUP_NOW_EPOCH=1797336900 run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Backup task: missing'
    assert_contains "$output_file" 'warning: run ./shop schedule-backup to create the hourly backup task.'
    assert_contains "$output_file" 'warning: the old daily backup task is still present; run ./shop schedule-backup to switch to hourly backups.'
    if ! WINDOWS_MODE=1 PS_TASK_MODE=failed run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Backup task: unknown'
}

# List newest archives first with the shared retention reasons and readable settings.
test_backups_lists_retention_reasons() {
    make_case backups-retention-reasons
    local archive hour newest_line oldest_line
    for archive in \
        ospos-backup-20261215-110000.tar.gz \
        ospos-backup-20261214-110000.tar.gz \
        ospos-backup-20261213-110000.tar.gz \
        ospos-backup-20261201-060000.tar.gz \
        ospos-backup-20261101-060000.tar.gz \
        ospos-backup-20261001-060000.tar.gz \
        ospos-backup-20260901-060000.tar.gz \
        ospos-backup-20260801-060000.tar.gz \
        ospos-backup-20260701-060000.tar.gz \
        ospos-backup-20260101-060000.tar.gz \
        ospos-backup-20260102-060000.tar.gz; do
        : > "$data_dir/backups/$archive"
    done
    for hour in 00 01 02 03 04 05 06 07 08 09 10 11 12 13 14 15 16 17 18 19 20 21 22 23; do
        archive="ospos-backup-20261214-${hour}0000.tar.gz"
        : > "$data_dir/backups/$archive"
    done
    printf 'update\n' > "$data_dir/backups/ospos-backup-20261214-110000.tar.gz.kind"
    printf 'manual\n' > "$data_dir/backups/ospos-backup-20261213-110000.tar.gz.kind"
    printf 'handover\n' > "$data_dir/backups/ospos-backup-20260901-060000.tar.gz.kind"
    printf 'ROLLBACK_ARCHIVE=ospos-backup-20260102-060000.tar.gz\n' > "$data_dir/rollback.conf"
    OSPOS_BACKUP_NOW_EPOCH=1797336900 run_shop backups
    assert_contains "$output_file" 'Opening hours: 08:00-23:00 (Beirut)'
    assert_contains "$output_file" 'Retention in use: hourly=24 daily=7 weekly=4 monthly=6 manual-days=30'
    assert_contains "$output_file" 'ospos-backup-20261215-110000.tar.gz'
    assert_contains "$output_file" 'ospos-backup-20261214-210000.tar.gz'
    assert_contains "$output_file" 'hourly, daily, weekly'
    assert_contains "$output_file" 'update until 2027-01-13'
    assert_contains "$output_file" 'manual until 2027-01-12'
    assert_contains "$output_file" 'ospos-backup-20260901-060000.tar.gz'
    assert_contains "$output_file" 'handover'
    assert_contains "$output_file" 'ospos-backup-20260102-060000.tar.gz'
    assert_contains "$output_file" 'rollback'
    assert_contains "$output_file" 'ospos-backup-20260101-060000.tar.gz'
    assert_contains "$output_file" 'will be deleted at the next backup'
    newest_line=$(grep -n 'ospos-backup-20261215-110000.tar.gz' "$output_file" | cut -d: -f1)
    oldest_line=$(grep -n 'ospos-backup-20260101-060000.tar.gz' "$output_file" | cut -d: -f1)
    (( newest_line < oldest_line ))
}

# Show the newest saved archive as Last backup, and a skipped or failed latest run on its own line.
test_status_last_backup_and_last_run() {
    make_case status-last-backup
    local log="$data_dir/backups/backup.log"
    local ok_old='2026-12-15T19:00:01Z result=ok archive=ospos-backup-20261215-210001.tar.gz size=1000 deleted=0 copy=none copy_deleted=0 message=-'
    local ok_new='2026-12-15T21:00:01Z result=ok archive=ospos-backup-20261215-230001.tar.gz size=1200 deleted=0 copy=none copy_deleted=0 message=-'
    local skip_hours='2026-12-15T23:00:00Z result=skipped archive=- size=- deleted=0 copy=- copy_deleted=0 message=outside_opening_hours'
    local skip_lock='2026-12-16T08:00:00Z result=skipped archive=- size=- deleted=0 copy=- copy_deleted=0 message=shop_lock_held'
    local failed='2026-12-16T09:00:00Z result=failed archive=- size=- deleted=0 copy=- copy_deleted=0 message=docker_not_running'
    mkdir -p -- "$data_dir/backups"
    rm -f -- "$log"
    if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Last backup: No backup log.'
    assert_not_contains "$output_file" 'Last run:'

    printf '%s\n' "$skip_hours" > "$log"
    if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Last backup: none saved yet'
    assert_contains "$output_file" "Last run: $skip_hours"
    assert_not_contains "$output_file" 'warning: the last backup run failed'

    printf '%s\n%s\n' "$ok_old" "$ok_new" > "$log"
    if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" "Last backup: $ok_new"
    assert_not_contains "$output_file" 'Last run:'

    printf '%s\n%s\n%s\n' "$ok_old" "$ok_new" "$skip_hours" > "$log"
    if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" "Last backup: $ok_new"
    assert_contains "$output_file" "Last run: $skip_hours"
    assert_not_contains "$output_file" 'warning: the last backup run failed'

    printf '%s\r\n%s\r\n' "$ok_new" "$skip_lock" > "$log"
    if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" "Last backup: $ok_new"
    assert_contains "$output_file" "Last run: $skip_lock"
    assert_not_contains "$output_file" $'\r'
    assert_not_contains "$output_file" 'warning: the last backup run failed'

    printf '%s\r\n%s\r\n\r\n' "$ok_new" "$failed" > "$log"
    if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" "Last backup: $ok_new"
    assert_contains "$output_file" "Last run: $failed"
    assert_contains "$output_file" 'warning: the last backup run failed'
}

# Warn in status and check once two scheduled hourly runs in a row saved nothing; closed hours never count (#381).
test_status_and_check_warn_stale_backup() {
    make_case stale-backup-warning
    local log="$data_dir/backups/backup.log"
    # Saved 23:00:30 Beirut on 15 Dec; 08:00 and 09:00 must both miss, so the warning starts at 09:30 (epoch 1797406200).
    local ok='2026-12-15T21:00:40Z result=ok archive=ospos-backup-20261215-210030.tar.gz size=1000 deleted=0 copy=none copy_deleted=0 message=-'
    local closed='2026-12-16T03:00:00Z result=skipped archive=- size=- deleted=0 copy=- copy_deleted=0 message=outside_opening_hours'
    local warning='warning: no backup saved since 2026-12-15 23:00 (Beirut)'
    mkdir -p -- "$data_dir/backups"
    rm -f -- "$log"
    if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'warning: no backup has been saved yet'

    printf '%s\n%s\n' "$ok" "$closed" > "$log"
    if ! OSPOS_BACKUP_NOW_EPOCH=1797406199 run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_not_contains "$output_file" "$warning"
    assert_not_contains "$output_file" 'no backup has been saved yet'
    if ! OSPOS_BACKUP_NOW_EPOCH=1797406200 run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" "$warning"
    assert_contains "$output_file" 'cron line from ./shop schedule-backup'

    OSPOS_BACKUP_NOW_EPOCH=1797406199 run_shop check || true
    assert_contains "$output_file" 'ok: last backup saved 2026-12-15 23:00 (Beirut).'
    assert_not_contains "$output_file" "$warning"
    OSPOS_BACKUP_NOW_EPOCH=1797406200 run_shop check || true
    assert_contains "$output_file" "$warning"

    # Later opening hours move the deadline: with 10 to 23, 10:00 and 11:00 must miss first.
    printf 'OSPOS_BACKUP_FIRST_HOUR=10\n' >> "$data_dir/ospos.conf"
    if ! OSPOS_BACKUP_NOW_EPOCH=1797406200 run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_not_contains "$output_file" "$warning"
    if ! OSPOS_BACKUP_NOW_EPOCH=$((1797406200 + 2 * 3600)) run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" "$warning"
}

# Keep Linux status output free of the Windows scheduled-task row.
test_linux_status_has_no_backup_task_row() {
    make_case linux-status-backup-task
    if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_not_contains "$output_file" 'Backup task:'
}

# Report restored row counts and duration, while treating a failed count query as a warning.
test_restore_counts_and_elapsed_time() {
    make_case restore-counts
    printf 'database.default.database=ospos\ndatabase.default.username=admin\ndatabase.default.password=shop-test-secret\ndatabase.default.DBPrefix=ospos_\n' \
        > "$data_dir/secrets/app.env"
    if ! RESTORE_COUNTS='12 34 56' run_shop restore ARCHIVE=ospos-backup-20260924-010001.tar.gz --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Restored items: 12'
    assert_contains "$output_file" 'Restored sales: 34'
    assert_contains "$output_file" 'Restored employees: 56'
    assert_contains "$output_file" 'Restore took '
    assert_not_contains "$output_file" 'shop-test-secret'
    assert_not_contains "$docker_log" 'shop-test-secret'
    if ! RESTORE_COUNTS_FAIL=1 run_shop restore ARCHIVE=ospos-backup-20260924-010001.tar.gz --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'warning: could not count restored database rows; the restore succeeded.'
    assert_contains "$output_file" 'Restore took '
}

# Keep a shop with no branch setting on develop and avoid creating the branch record.
test_default_branch_remains_develop() {
    make_case default-branch
    if ! run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
    [[ ! -e $data_dir/installed-branch.conf ]]
    assert_contains "$event_file" 'GIT_FETCH fetch origin develop'
    assert_not_contains "$event_file" 'refs/heads/mislmani'
    assert_contains "$docker_log" 'hassanshamseddine/osposlb:develop'
    assert_not_contains "$docker_log" 'hassanshamseddine/osposlb:mislmani'
    assert_contains "$data_dir/rollback.conf" 'ROLLBACK_BRANCH=develop'
}

# Advance an installed mislmani branch and update its app image and code together.
test_mislmani_ordinary_update() {
    make_case mislmani-ordinary-update
    make_mislmani_history
    "$real_git" -C "$checkout" fetch origin "+refs/heads/mislmani:refs/remotes/origin/mislmani" >/dev/null 2>&1
    "$real_git" -C "$checkout" switch -c mislmani refs/remotes/origin/mislmani >/dev/null 2>&1
    printf 'mislmani next change\n' >> "$seed_repo/branch.txt"
    "$real_git" -C "$seed_repo" commit -am 'mislmani next change' >/dev/null
    mislmani_commit=$("$real_git" -C "$seed_repo" rev-parse HEAD)
    "$real_git" -C "$seed_repo" push origin mislmani >/dev/null 2>&1
    publish_branch_tip mislmani "$mislmani_commit" "$digest_new"
    set_shop_branch mislmani
    if ! run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
    [[ $("$real_git" -C "$checkout" branch --show-current) == mislmani ]]
    assert_contains "$data_dir/rollback.conf" 'ROLLBACK_BRANCH=mislmani'
    assert_contains "$output_file" 'mislmani image ID:'
    [[ $(<"$state_dir/app_image_id") == "$new_image_id" ]]
}

# Switch from develop when the checkout is still on develop.
test_develop_to_mislmani_from_develop_checkout() {
    make_case develop-to-mislmani
    make_mislmani_history
    set_wanted_branch mislmani
    "$real_git" -C "$checkout" config remote.origin.fetch '+refs/heads/develop:refs/remotes/origin/develop'
    if ! NO_OSPOS_CONTAINER=1 run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
    [[ $("$real_git" -C "$checkout" branch --show-current) == mislmani ]]
    assert_contains "$event_file" '+refs/heads/mislmani:refs/remotes/origin/mislmani'
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_COMMIT=$base_commit"
    assert_contains "$data_dir/rollback.conf" 'ROLLBACK_BRANCH=develop'
    assert_contains "$data_dir/installed-branch.conf" 'INSTALLED_BRANCH=mislmani'
    assert_contains "$data_dir/ospos.conf" 'OSPOS_BRANCH=mislmani'
    assert_contains "$data_dir/db-state.txt" 'Monday sale'
    assert_contains "$data_dir/db-state.txt" 'sale during image pull'
    assert_not_contains "$event_file" 'RESTORE'
}

# Switch to mislmani when the checkout is already on the desired branch.
test_develop_to_mislmani_from_target_checkout() {
    make_case develop-to-mislmani-target-checkout
    make_mislmani_history
    "$real_git" -C "$checkout" fetch origin "+refs/heads/mislmani:refs/remotes/origin/mislmani" >/dev/null 2>&1
    "$real_git" -C "$checkout" switch -c mislmani refs/remotes/origin/mislmani >/dev/null 2>&1
    set_wanted_branch mislmani
    if ! run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
    [[ $("$real_git" -C "$checkout" branch --show-current) == mislmani ]]
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_COMMIT=$base_commit"
    assert_contains "$data_dir/installed-branch.conf" 'INSTALLED_BRANCH=mislmani'
}

# Switch a merged mislmani shop back to develop without restoring its backup.
test_mislmani_to_develop_after_merge_keeps_shop_data() {
    make_case mislmani-to-develop
    make_mislmani_history
    "$real_git" -C "$checkout" fetch origin "+refs/heads/mislmani:refs/remotes/origin/mislmani" >/dev/null 2>&1
    "$real_git" -C "$checkout" switch -c mislmani refs/remotes/origin/mislmani >/dev/null 2>&1
    set_shop_branch mislmani
    merge_mislmani_into_develop
    set_wanted_branch develop
    if ! run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
    [[ $("$real_git" -C "$checkout" branch --show-current) == develop ]]
    [[ ! -e $data_dir/installed-branch.conf ]]
    assert_contains "$data_dir/ospos.conf" 'OSPOS_HTTP_PORT=18080'
    assert_not_contains "$data_dir/ospos.conf" 'OSPOS_BRANCH='
    assert_contains "$data_dir/db-state.txt" 'Monday sale'
    assert_contains "$data_dir/db-state.txt" 'sale during image pull'
    assert_not_contains "$event_file" 'RESTORE'
}

# Refuse a switch to develop until it contains the installed mislmani commit.
test_mislmani_to_develop_refuses_before_merge() {
    make_case mislmani-to-develop-before-merge
    make_mislmani_history
    "$real_git" -C "$checkout" fetch origin "+refs/heads/mislmani:refs/remotes/origin/mislmani" >/dev/null 2>&1
    "$real_git" -C "$checkout" switch -c mislmani refs/remotes/origin/mislmani >/dev/null 2>&1
    set_shop_branch mislmani
    set_wanted_branch develop
    if run_shop update --yes; then
        printf 'Expected develop to refuse the unmerged mislmani commit.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'does not contain this shop'
    assert_no_pull_stop_backup
}

# Refuse a switch while the moving image has no matching fixed image for the source version.
test_branch_switch_refuses_stale_image() {
    make_case branch-stale-image
    make_mislmani_history
    set_wanted_branch mislmani
    publish_image_tag "hassanshamseddine/osposlb:mislmani-${mislmani_commit:0:7}" "$digest_old"
    if run_shop update --yes; then
        printf 'Expected the stale moving image to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'does not contain this shop'
    assert_no_pull_stop_backup
}

# Reject unsafe branch settings before asking Docker to pull or stop anything.
test_unsafe_branch_names_are_refused_without_changes() {
    local branch index=0
    for branch in 'bad/name' 'bad..name' '-bad' 'two words' 'bad;touch /tmp/shop-branch-name-ran' rollback; do
        index=$((index + 1))
        make_case "unsafe-branch-$index"
        printf "OSPOS_BRANCH='%s'\n" "$branch" >> "$data_dir/ospos.conf"
        if run_shop update --yes; then
            printf 'Expected unsafe branch name %s to be refused.\n' "$branch" >&2
            exit 1
        fi
        assert_contains "$output_file" 'OSPOS_BRANCH'
        [[ ! -e /tmp/shop-branch-name-ran ]]
        assert_no_pull_stop_backup
    done
}

# Refuse an unpublished branch image before the update backup or service stop.
test_unpublished_branch_image_is_refused() {
    make_case unpublished-branch
    make_mislmani_history
    rm -f -- "$state_dir/remote_digest_mislmani" "$state_dir/remote_digest_mislmani_${mislmani_commit:0:7}"
    set_wanted_branch mislmani
    if run_shop update --yes; then
        printf 'Expected an unpublished branch image to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'No published app image was found for branch mislmani'
    assert_no_pull_stop_backup
}

# Install a new mislmani client only from that checkout and only with its published image.
test_first_install_with_branch_setting() {
    make_case first-install-mislmani
    make_mislmani_history
    "$real_git" -C "$checkout" fetch origin "+refs/heads/mislmani:refs/remotes/origin/mislmani" >/dev/null 2>&1
    "$real_git" -C "$checkout" switch -c mislmani refs/remotes/origin/mislmani >/dev/null 2>&1
    rm -rf -- "$data_dir"
    write_first_install_stub
    if ! run_shop install BRANCH=mislmani --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$data_dir/ospos.conf" 'OSPOS_BRANCH=mislmani'
    assert_contains "$data_dir/installed-branch.conf" 'INSTALLED_BRANCH=mislmani'
    [[ $(<"$state_dir/app_image_id") == "$new_image_id" ]]

    make_case first-install-default-from-other-branch
    "$real_git" -C "$checkout" switch -c feature/test >/dev/null 2>&1
    rm -rf -- "$data_dir"
    write_first_install_stub
    if ! run_shop install --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'checkout is on feature/test, but the shop will use the develop image'
    [[ ! -e $data_dir/installed-branch.conf ]]
    assert_not_contains "$data_dir/ospos.conf" 'OSPOS_BRANCH='
    assert_contains "$docker_log" 'COMPOSE_IMAGE_TAG=develop'

    make_case first-install-wrong-checkout
    make_mislmani_history
    rm -rf -- "$data_dir"
    write_first_install_stub
    if run_shop install BRANCH=mislmani --yes; then
        printf 'Expected a first install from the wrong checkout to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'requires this checkout on that branch'
    [[ ! -e $data_dir/ospos.conf ]]
    assert_no_pull_stop_backup

    make_case first-install-stale-image
    make_mislmani_history
    "$real_git" -C "$checkout" fetch origin "+refs/heads/mislmani:refs/remotes/origin/mislmani" >/dev/null 2>&1
    "$real_git" -C "$checkout" switch -c mislmani refs/remotes/origin/mislmani >/dev/null 2>&1
    rm -f -- "$state_dir/remote_digest_mislmani_${mislmani_commit:0:7}"
    rm -rf -- "$data_dir"
    write_first_install_stub
    if run_shop install BRANCH=mislmani --yes; then printf 'Expected a stale image to be refused.\n' >&2; exit 1; fi
    assert_contains "$output_file" 'does not match this checkout'
    [[ ! -e $data_dir/ospos.conf ]]
    publish_branch_tip mislmani "$mislmani_commit" "$digest_new"
    "$real_git" -C "$checkout" -c user.name=T -c user.email=t@example.invalid commit --allow-empty \
        -m 'Merge pull request #1 from HassanMSh/docs/note' >/dev/null
    if ! run_shop install BRANCH=mislmani --yes; then cat "$output_file" >&2; exit 1; fi

    make_case first-install-no-image
    make_mislmani_history
    "$real_git" -C "$checkout" fetch origin "+refs/heads/mislmani:refs/remotes/origin/mislmani" >/dev/null 2>&1
    "$real_git" -C "$checkout" switch -c mislmani refs/remotes/origin/mislmani >/dev/null 2>&1
    rm -f -- "$state_dir/remote_digest_mislmani"
    rm -rf -- "$data_dir"
    write_first_install_stub
    if run_shop install BRANCH=mislmani --yes; then
        printf 'Expected a first install without a published image to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'No published app image was found for branch mislmani'
    [[ ! -e $data_dir/ospos.conf ]]
    assert_no_pull_stop_backup
}

# Refuse start, restore, and install after an operator edits the wanted branch by hand.
test_hand_edited_branch_setting_is_refused() {
    make_case hand-edited-branch
    if run_shop install BRANCH=mislmani --yes; then
        printf 'Expected BRANCH to match the configured setting on an existing client.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'BRANCH=mislmani does not match OSPOS_BRANCH=develop'
    assert_no_pull_stop_backup
    set_wanted_branch mislmani
    if run_shop start; then printf 'Expected start to refuse a changed branch setting.\n' >&2; exit 1; fi
    assert_contains "$output_file" 'OSPOS_BRANCH changed from develop to mislmani'
    assert_no_pull_stop_backup
    : > "$docker_log"
    if run_shop restore ARCHIVE=ospos-backup-20260924-010001.tar.gz --yes; then
        printf 'Expected restore to refuse a changed branch setting.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'OSPOS_BRANCH changed from develop to mislmani'
    assert_no_pull_stop_backup
    : > "$docker_log"
    if run_shop install --yes; then
        printf 'Expected install on an existing client to refuse a changed branch setting.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'OSPOS_BRANCH changed from develop to mislmani'
    assert_no_pull_stop_backup
}

# Keep safe operations on the installed branch even when OSPOS_BRANCH contains a typo.
test_branch_typo_does_not_block_recovery_or_backup_commands() {
    make_case branch-typo-safe-commands
    set_shop_branch mislmani
    set_wanted_branch 'bad/name'
    if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Following branch: mislmani'
    assert_contains "$output_file" 'Wanted branch: bad/name'
    if ! run_shop stop; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$docker_log" 'COMPOSE_IMAGE_TAG=mislmani'
    if ! run_shop logs; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$docker_log" 'COMPOSE_IMAGE_TAG=mislmani'
    if ! run_shop backup; then cat "$output_file" >&2; exit 1; fi
    if ! run_shop backups; then cat "$output_file" >&2; exit 1; fi
    if ! run_shop check; then cat "$output_file" >&2; exit 1; fi
    if ! run_shop schedule-backup TIME=; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" "0 * * * * OSPOS_DATA_DIR=$data_dir $checkout/scripts/backup.sh --scheduled"
    assert_contains "$output_file" 'Replace the old daily backup line; do not keep both lines.'
    assert_contains "$output_file" 'TIME is ignored; hourly backups use the configured opening hours.'
    write_old_lock
    if ! run_shop_with_input 'UNLOCK SHOP LOCK' unlock; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Shop command lock cleared.'

    make_case branch-typo-rollback
    set_shop_branch mislmani
    set_wanted_branch "'bad;touch x'"
    write_rollback_record "$base_commit" 0 0 '' ''
    printf 'ROLLBACK_BRANCH=mislmani\n' >> "$data_dir/rollback.conf"
    if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Rollback is active.'
    assert_not_contains "$output_file" 'git switch'
    assert_contains "$data_dir/rollback.conf" 'ROLLBACK_FROM_BRANCH=mislmani'
}

# Keep rollback metadata defaulted for older rollback records without branch keys.
test_legacy_rollback_record_defaults_to_develop() {
    make_case legacy-branch-record
    write_rollback_record "$base_commit" 0 0 '' ''
    if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$data_dir/rollback.conf" 'ROLLBACK_BRANCH=develop'
    assert_contains "$data_dir/rollback.conf" 'UPDATE_BRANCH=develop'
    assert_contains "$data_dir/rollback.conf" 'ROLLBACK_FROM_BRANCH=develop'
    [[ ! -e $data_dir/installed-branch.conf ]]
}

# Refuse a setting change while an update is pending on another branch.
test_changed_branch_setting_during_pending_update_is_refused() {
    make_case pending-branch-setting
    write_rollback_record "$base_commit" 0 1 "$latest_commit" "$digest_old"
    printf 'ROLLBACK_BRANCH=develop\nUPDATE_BRANCH=mislmani\nROLLBACK_FROM_BRANCH=mislmani\n' >> "$data_dir/rollback.conf"
    if run_shop update --yes; then
        printf 'Expected a pending update to refuse a different OSPOS_BRANCH.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'database may already have been changed by mislmani'
    assert_contains "$output_file" 'Safe next step: ./shop rollback'
    assert_no_pull_stop_backup
}

# Keep all three failed update paths and their rollback retry on the installed mislmani branch.
test_mislmani_failed_updates_rollback_and_retry() {
    local failure name target_digest target_id
    for failure in image-pull git-pull app-start; do
        name="mislmani-failure-$failure"
        make_case "$name"
        make_mislmani_history
        "$real_git" -C "$checkout" fetch origin "+refs/heads/mislmani:refs/remotes/origin/mislmani" >/dev/null 2>&1
        "$real_git" -C "$checkout" switch -c mislmani refs/remotes/origin/mislmani >/dev/null 2>&1
        set_shop_branch mislmani
        if [[ $failure == image-pull ]]; then
            write_rollback_record "$mislmani_commit" 0 0 '' ''
            printf 'ROLLBACK_BRANCH=mislmani\n' >> "$data_dir/rollback.conf"
            if PULL_FAIL=1 run_shop update --yes; then
                printf 'Expected the mislmani image pull to fail.\n' >&2
                exit 1
            fi
            assert_contains "$data_dir/rollback.conf" 'ROLLBACK_BRANCH=mislmani'
        elif [[ $failure == git-pull ]]; then
            if GIT_PULL_FAIL=1 run_shop update --yes; then
                printf 'Expected the mislmani Git pull to fail.\n' >&2
                exit 1
            fi
            assert_contains "$data_dir/rollback.conf" 'UPDATE_BRANCH=mislmani'
        else
            if APP_UP_FAIL=1 run_shop update --yes; then
                printf 'Expected the mislmani app start to fail.\n' >&2
                exit 1
            fi
            assert_contains "$data_dir/rollback.conf" 'UPDATE_BRANCH=mislmani'
        fi
        if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
        [[ $("$real_git" -C "$checkout" rev-parse HEAD) == "$mislmani_commit" ]]
        assert_contains "$data_dir/rollback.conf" 'ROLLBACK_BRANCH=mislmani'
        assert_contains "$data_dir/rollback.conf" 'ROLLBACK_FROM_BRANCH=mislmani'
        assert_contains "$data_dir/installed-branch.conf" 'INSTALLED_BRANCH=mislmani'
        target_digest="sha256:$(printf '7%.0s' {1..64})"
        target_id="sha256:$(printf '8%.0s' {1..64})"
        remote_digest=$target_digest
        publish_branch_tip mislmani "$mislmani_commit" "$target_digest"
        if ! PULLED_IMAGE_ID_OVERRIDE=$target_id run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
        [[ $("$real_git" -C "$checkout" branch --show-current) == mislmani ]]
        assert_contains "$data_dir/installed-branch.conf" 'INSTALLED_BRANCH=mislmani'
        assert_contains "$data_dir/rollback.conf" 'ROLLBACK_BRANCH=mislmani'
        assert_contains "$data_dir/rollback.conf" 'UPDATE_PENDING=0'
        [[ $(<"$state_dir/app_image_id") == "$target_id" ]]
        assert_not_contains "$docker_log" 'COMPOSE_IMAGE_TAG=develop'
        assert_not_contains "$docker_log" 'osposlb:develop'
        assert_not_contains "$event_file" 'origin develop'
    done
}

# Advise a failed rollback retry on the recorded mislmani branch in the command and in status.
test_failed_rollback_advises_mislmani_branch() {
    local expected_advice actual_advice
    make_case mislmani-rollback-advice
    make_mislmani_history
    "$real_git" -C "$checkout" fetch origin "+refs/heads/mislmani:refs/remotes/origin/mislmani" >/dev/null 2>&1
    "$real_git" -C "$checkout" switch -c mislmani refs/remotes/origin/mislmani >/dev/null 2>&1
    write_rollback_record "$base_commit" 0 1 "$latest_commit" "$digest_old"
    printf 'ROLLBACK_BRANCH=develop\nUPDATE_BRANCH=mislmani\nROLLBACK_FROM_BRANCH=mislmani\n' >> "$data_dir/rollback.conf"
    if ROLLBACK_APP_UP_FAIL=1 run_shop rollback --yes; then
        printf 'Expected the rollback app start to fail after checkout.\n' >&2
        exit 1
    fi
    expected_advice=$'Recovery command: git switch mislmani\nRecovery command: git pull --ff-only origin mislmani\nRecovery command: ./shop rollback'
    actual_advice=$(grep -F 'Recovery command:' "$output_file")
    [[ $actual_advice == "$expected_advice" ]]
    if run_shop status; then :; else cat "$output_file" >&2; exit 1; fi
    actual_advice=$(grep -F 'Recovery command:' "$output_file")
    [[ $actual_advice == "$expected_advice" ]]
}

# Reset the installed-branch record after a failed switch is rolled back to develop.
test_failed_switch_rollback_resets_develop_record() {
    make_case failed-switch-rollback
    make_mislmani_history
    set_wanted_branch mislmani
    if GIT_PULL_FAIL=1 run_shop update --yes; then
        printf 'Expected the branch switch Git pull to fail.\n' >&2
        exit 1
    fi
    assert_contains "$data_dir/rollback.conf" 'ROLLBACK_BRANCH=develop'
    assert_contains "$data_dir/rollback.conf" 'UPDATE_BRANCH=mislmani'
    if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    [[ ! -e $data_dir/installed-branch.conf ]]
    assert_contains "$data_dir/rollback.conf" 'ROLLBACK_BRANCH=develop'
    assert_contains "$output_file" 'The shop is back on develop while OSPOS_BRANCH says mislmani'
    assert_contains "$output_file" 'git switch mislmani'
}

# Run the workflow's actual tag script for develop and mislmani and guard against cross-tagging.
test_workflow_tags_follow_the_pushed_branch() {
    local script_file output_path
    make_case workflow-tags
    script_file="$case_root/workflow-tag-script.sh"
    output_path="$case_root/workflow-tags.out"
    awk '
        /- name: Set image tags/ { found = 1; next }
        found && /run: \|/ { script = 1; next }
        script && /^          / { sub(/^          /, ""); print; next }
        script { exit }
    ' "$source_root/.github/workflows/main.yml" > "$script_file"
    [[ -s $script_file ]]
    : > "$output_path"
    REF_NAME=develop SHORT_SHA=abc1234 IS_BRANCH_TIP=true GITHUB_OUTPUT="$output_path" bash "$script_file"
    assert_contains "$output_path" 'hassanshamseddine/osposlb:develop-abc1234'
    assert_contains "$output_path" 'hassanshamseddine/osposlb:develop'
    : > "$output_path"
    REF_NAME=mislmani SHORT_SHA=def5678 IS_BRANCH_TIP=true GITHUB_OUTPUT="$output_path" bash "$script_file"
    assert_contains "$output_path" 'hassanshamseddine/osposlb:mislmani-def5678'
    assert_contains "$output_path" 'hassanshamseddine/osposlb:mislmani'
    assert_not_contains "$output_path" 'osposlb:develop'
    : > "$output_path"
    REF_NAME=mislmani SHORT_SHA=def5678 IS_BRANCH_TIP=false GITHUB_OUTPUT="$output_path" bash "$script_file"
    assert_contains "$output_path" 'hassanshamseddine/osposlb:mislmani-def5678'
    if grep -Fxq 'hassanshamseddine/osposlb:mislmani' "$output_path"; then
        printf 'The workflow moved mislmani before its commit was the branch tip.\n' >&2
        exit 1
    fi
}

# Refuse pull, stop, or backup operations in a branch switch that is not ready.
assert_no_pull_stop_backup() {
    if grep -Eq '^(PULL|COMPOSE_STOP|BACKUP)$' "$event_file"; then
        printf 'A refused branch operation pulled, stopped, or backed up the shop.\n' >&2
        cat "$event_file" >&2
        exit 1
    fi
    if grep -Eq 'compose .* (pull|stop)( |$)' "$docker_log"; then
        printf 'A refused branch operation invoked Compose pull or stop.\n' >&2
        cat "$docker_log" >&2
        exit 1
    fi
}

# Retry a first mislmani update after a failed pull, before any rollback point exists.
test_mislmani_pull_failure_retries_on_mislmani() {
    make_case mislmani-pull-retry
    make_mislmani_history
    "$real_git" -C "$checkout" fetch origin "+refs/heads/mislmani:refs/remotes/origin/mislmani" >/dev/null 2>&1
    "$real_git" -C "$checkout" switch -c mislmani refs/remotes/origin/mislmani >/dev/null 2>&1
    set_shop_branch mislmani
    if PULL_FAIL=1 run_shop update --yes; then printf 'Expected the image pull to fail.\n' >&2; exit 1; fi
    assert_contains "$output_file" 'Recovery command: ./shop update'
    if run_shop start; then printf 'Expected start to stay blocked.\n' >&2; exit 1; fi
    if ! run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_IMAGE=$old_image_id"
    assert_not_contains "$docker_log" 'COMPOSE_IMAGE_TAG=develop'
}

# Roll back a stopped shop by reading the installed branch image, not develop.
test_mislmani_rollback_without_container_uses_its_image() {
    make_case mislmani-rollback-stopped
    set_shop_branch mislmani
    set_local_branch_image mislmani "$new_image_id" "$digest_new"
    write_rollback_record "$base_commit" 0 0 '' ''
    printf 'ROLLBACK_BRANCH=mislmani\n' >> "$data_dir/rollback.conf"
    if ! NO_OSPOS_CONTAINER=1 run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$data_dir/rollback.conf" "ROLLBACK_FROM_IMAGE_ID=$new_image_id"
    assert_not_contains "$docker_log" 'osposlb:develop'
}

# Refuse an update from a detached checkout when no recovery is active.
test_update_refuses_detached_checkout() {
    make_case detached-update
    "$real_git" -C "$checkout" checkout --detach >/dev/null 2>&1
    if run_shop update --yes; then printf 'Expected a detached checkout to be refused.\n' >&2; exit 1; fi
    assert_contains "$output_file" 'Update requires the develop branch; current branch is detached HEAD.'
    assert_no_pull_stop_backup
}

# Finish an update on its first target when ospos.conf is edited while it runs.
test_setting_edited_during_update_keeps_target() {
    make_case setting-edited-mid-update
    make_mislmani_history
    set_wanted_branch mislmani
    # shellcheck disable=SC2016
    sed -i '1a sed -i "/^OSPOS_BRANCH=/d" "$OSPOS_DATA_DIR/ospos.conf"' "$bin_dir/git"
    if ! run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$data_dir/installed-branch.conf" 'INSTALLED_BRANCH=mislmani'
    assert_not_contains "$docker_log" 'COMPOSE_IMAGE_TAG=develop'
}

# Keep backups working when the rollback record is damaged.
test_backup_ignores_damaged_rollback_record() {
    make_case backup-damaged-record
    printf 'broken\n' > "$data_dir/rollback.conf"
    if ! run_shop backup; then cat "$output_file" >&2; exit 1; fi
}

# Roll back a finished switch in both directions and return to the branch it came from.
test_rollback_after_finished_switch_returns_to_source_branch() {
    make_case finished-switch-to-mislmani
    make_mislmani_history
    set_wanted_branch mislmani
    if ! run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
    if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    [[ ! -e $data_dir/installed-branch.conf ]]
    [[ $("$real_git" -C "$checkout" rev-parse HEAD) == "$base_commit" ]]
    assert_contains "$data_dir/rollback.conf" 'ROLLBACK_FROM_BRANCH=mislmani'

    make_case finished-switch-to-develop
    make_mislmani_history
    "$real_git" -C "$checkout" fetch origin "+refs/heads/mislmani:refs/remotes/origin/mislmani" >/dev/null 2>&1
    "$real_git" -C "$checkout" switch -c mislmani refs/remotes/origin/mislmani >/dev/null 2>&1
    set_shop_branch mislmani
    merge_mislmani_into_develop
    set_wanted_branch develop
    if ! run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
    [[ ! -e $data_dir/installed-branch.conf ]]
    if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$data_dir/installed-branch.conf" 'INSTALLED_BRANCH=mislmani'
    [[ $("$real_git" -C "$checkout" rev-parse HEAD) == "$mislmani_commit" ]]
    assert_contains "$output_file" 'The shop is back on mislmani while OSPOS_BRANCH says develop'
    if ! run_shop start; then cat "$output_file" >&2; exit 1; fi
}

# Recover a first switch whose saved develop code holds the ./shop from before branch choice.
test_first_switch_rolls_back_to_old_shop_script() {
    local old_shop_commit=0d60f2fdd1e28b609139d9b15b65d7156ca30205 recovery
    for recovery in printed old-status; do
        make_case "first-switch-old-shop-$recovery"
        "$real_git" -C "$source_root" show "$old_shop_commit:shop" > "$seed_repo/shop"
        "$real_git" -C "$seed_repo" commit -qam 'shop script before branch choice'
        latest_commit=$("$real_git" -C "$seed_repo" rev-parse HEAD)
        "$real_git" -C "$seed_repo" push origin develop >/dev/null 2>&1
        "$real_git" -C "$checkout" pull --ff-only origin develop >/dev/null 2>&1
        "$real_git" -C "$seed_repo" switch -qc mislmani
        cp -- "$source_root/shop" "$seed_repo/shop"
        "$real_git" -C "$seed_repo" commit -qam 'branch choice'
        mislmani_commit=$("$real_git" -C "$seed_repo" rev-parse HEAD)
        "$real_git" -C "$seed_repo" push origin mislmani >/dev/null 2>&1
        publish_branch_tip mislmani "$mislmani_commit" "$digest_new"
        "$real_git" -C "$checkout" fetch origin >/dev/null 2>&1
        "$real_git" -C "$checkout" switch mislmani >/dev/null 2>&1
        set_wanted_branch mislmani
        if APP_UP_FAIL=1 run_shop update --yes; then printf 'Expected the first switch to fail.\n' >&2; exit 1; fi
        assert_contains "$output_file" 'Recovery command: ./shop rollback'
        if ROLLBACK_APP_UP_FAIL=1 run_shop rollback --yes; then printf 'Expected the rollback to fail after checkout.\n' >&2; exit 1; fi
        assert_contains "$output_file" 'Recovery command: git switch mislmani'
        if [[ $recovery == printed ]]; then
            "$real_git" -C "$checkout" switch mislmani >/dev/null 2>&1
        else
            # The old script only knows develop; its advice must also finish the rollback.
            if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
            assert_contains "$output_file" 'Recovery command: git switch develop'
            "$real_git" -C "$checkout" switch develop >/dev/null 2>&1
        fi
        if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
        [[ ! -e $data_dir/rollback.unfinished && ! -e $data_dir/installed-branch.conf ]]
        [[ $("$real_git" -C "$checkout" rev-parse HEAD) == "$latest_commit" ]]
        [[ $(<"$state_dir/app_image_id") == "$old_image_id" ]]
        if ! run_shop start; then cat "$output_file" >&2; exit 1; fi
        # Retry the switch with the new script once a new image is published.
        remote_digest="sha256:$(printf '7%.0s' {1..64})"
        publish_branch_tip mislmani "$mislmani_commit" "$remote_digest"
        "$real_git" -C "$checkout" switch mislmani >/dev/null 2>&1
        if ! PULLED_IMAGE_ID_OVERRIDE="sha256:$(printf '8%.0s' {1..64})" run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
        assert_contains "$data_dir/installed-branch.conf" 'INSTALLED_BRANCH=mislmani'
        assert_contains "$data_dir/rollback.conf" "ROLLBACK_COMMIT=$latest_commit"
    done
}

# Set or clear the configured shop LAN address.
set_network_ip() {
    local value=$1
    sed -i '/^OSPOS_NETWORK_IP=/d' "$data_dir/ospos.conf"
    printf 'OSPOS_NETWORK_IP=%s\n' "$value" >> "$data_dir/ospos.conf"
}

# Create real test certificates with the host OpenSSL and no Docker wrapper.
create_real_certificate() {
    local address=$1
    bash "$source_root/scripts/container/certificate.sh" \
        --data-directory "$data_dir" --host-data-directory "$data_dir" --platform linux \
        --ip "$address" --https-port 443
}

# Return a stable file and mode listing for a certificate folder.
certificate_tree_state() {
    local directory=$1
    (
        cd "$directory"
        find . -printf '%P %y %m %s\n' | sort
        find . -type f -exec sha256sum {} + | sort
    )
}

# Keep the default local-only mode and exercise certificate, start, and switch-off.
test_network_default_and_switch() {
    make_case network-default
    if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Network: this computer only'
    [[ ! -e $data_dir/https ]]
    if ! run_shop start; then cat "$output_file" >&2; exit 1; fi
    assert_not_contains "$docker_log" 'docker-compose.network.yml'
    if ! run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_not_contains "$output_file" 'Network:'
    assert_not_contains "$output_file" 'HTTPS certificate'
    assert_not_contains "$output_file" 'HTTPS port'

    set_network_ip 192.168.50.10
    if ! run_shop certificate; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$docker_log" '--network none'
    assert_contains "$docker_log" 'scripts/container/certificate.sh'
    cp -- "$source_root/docker-compose.network.yml" "$checkout/docker-compose.network.yml"
    create_real_certificate 192.168.50.10 >/dev/null
    : > "$docker_log"
    if ! run_shop start; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$docker_log" 'docker-compose.network.yml'
    assert_contains "$output_file" 'The shop is available to other PCs at https://192.168.50.10/'
    printf 'OSPOS_HTTPS_PORT=8443\n' >> "$data_dir/ospos.conf"
    : > "$docker_log"
    if ! run_shop start; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$docker_log" 'docker-compose.network.yml'
    assert_contains "$output_file" 'The shop is available to other PCs at https://192.168.50.10:8443/'
    HTTPS_PUBLISHED_PORT=443 run_shop status
    assert_contains "$output_file" 'Network: open to the shop network at https://192.168.50.10:8443/'
    assert_contains "$output_file" 'the running app publishes HTTPS on port 443'

    sed -i '/^OSPOS_NETWORK_IP=/d' "$data_dir/ospos.conf"
    : > "$docker_log"
    if ! run_shop start; then cat "$output_file" >&2; exit 1; fi
    assert_not_contains "$docker_log" 'docker-compose.network.yml'
    HTTPS_PUBLISHED_PORT=443 run_shop status
    assert_contains "$output_file" 'Network: this computer only'
    assert_contains "$output_file" 'publishes HTTPS while OSPOS_NETWORK_IP is off'
}

# Refuse invalid network addresses before a command can create a lock or change the shop.
test_invalid_network_settings_do_not_block_recovery() {
    local address target port
    make_case network-invalid
    for address in 8.8.8.8 127.0.0.1 256.1.1.10 192.168.01.10 text 192.168.1.0 192.168.1.255; do
        set_network_ip "$address"
        for target in start update restore rollback install; do
            : > "$event_file"
            : > "$docker_log"
            if [[ $target == restore ]]; then
                if run_shop "$target" ARCHIVE=ospos-backup-20260924-010001.tar.gz --yes; then
                    printf 'Expected %s to refuse invalid network IP %s.\n' "$target" "$address" >&2
                    exit 1
                fi
            elif run_shop "$target" --yes; then
                printf 'Expected %s to refuse invalid network IP %s.\n' "$target" "$address" >&2
                exit 1
            fi
            assert_contains "$output_file" 'OSPOS_NETWORK_IP must be a private IPv4 address'
            [[ ! -s $event_file && ! -s $docker_log && ! -e $data_dir/.shop-command.lock ]]
        done
    done
    set_network_ip 192.168.1.10
    for port in 0 65536 text 18080; do
        sed -i '/^OSPOS_HTTPS_PORT=/d' "$data_dir/ospos.conf"
        printf 'OSPOS_HTTPS_PORT=%s\n' "$port" >> "$data_dir/ospos.conf"
        : > "$event_file"
        : > "$docker_log"
        if run_shop start; then printf 'Expected start to refuse HTTPS port %s.\n' "$port" >&2; exit 1; fi
        if [[ $port == 18080 ]]; then
            assert_contains "$output_file" 'OSPOS_HTTPS_PORT must be different from OSPOS_HTTP_PORT'
        else
            assert_contains "$output_file" 'OSPOS_HTTPS_PORT must be a number from 1 to 65535'
        fi
        [[ ! -s $event_file && ! -s $docker_log && ! -e $data_dir/.shop-command.lock ]]
    done
    if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Network: not known'
    if ! run_shop stop; then cat "$output_file" >&2; exit 1; fi
    if ! run_shop backup; then cat "$output_file" >&2; exit 1; fi
}

# Refuse missing and mismatched certificate files before starting the app.
test_network_certificate_required_for_start() {
    make_case network-certificate
    set_network_ip 192.168.50.10
    if run_shop start; then printf 'Expected start to refuse a missing HTTPS certificate.\n' >&2; exit 1; fi
    assert_contains "$output_file" 'The HTTPS certificate is missing or is for another IP'
    assert_contains "$output_file" './shop certificate'
    [[ ! -s $event_file && ! -s $docker_log ]]
    if run_shop check; then printf 'Expected check to report the missing HTTPS certificate.\n' >&2; exit 1; fi
    assert_contains "$output_file" 'missing: the HTTPS certificate is missing or is for another IP'
    assert_contains "$output_file" 'ok: HTTPS port 443 is free or used by this project'

    create_real_certificate 192.168.50.10 >/dev/null
    : > "$event_file"
    : > "$docker_log"
    sed -i "s/^CERTIFICATE_UNTIL=.*/CERTIFICATE_UNTIL=$(date -u -d '+30 days' '+%Y-%m-%d')/" "$data_dir/https/certificate.conf"
    if ! run_shop check; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'ends within 60 days'
    sed -i 's/^CERTIFICATE_UNTIL=.*/CERTIFICATE_UNTIL=2020-01-01/' "$data_dir/https/certificate.conf"
    if run_shop check; then printf 'Expected check to report an ended HTTPS certificate.\n' >&2; exit 1; fi
    assert_contains "$output_file" 'the HTTPS certificate ended on 2020-01-01'
    # Start and update refuse an ended certificate before changing anything (#342).
    for command in start update; do
        : > "$event_file"
        : > "$docker_log"
        if run_shop "$command"; then printf 'Expected %s to refuse an ended HTTPS certificate.\n' "$command" >&2; exit 1; fi
        assert_contains "$output_file" 'The HTTPS certificate ended on 2020-01-01'
        assert_contains "$output_file" "move $data_dir/https aside, run ./shop certificate"
        assert_contains "$output_file" "OSPOS_NETWORK_IP=''"
        [[ ! -s $event_file && ! -s $docker_log && ! -e $data_dir/.shop-command.lock ]]
    done
    if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'warning: the HTTPS certificate ended on 2020-01-01'
    : > "$event_file"
    : > "$docker_log"
    set_network_ip 192.168.50.11
    if run_shop start; then printf 'Expected start to refuse a certificate for another IP.\n' >&2; exit 1; fi
    assert_contains "$output_file" 'The HTTPS certificate is missing or is for another IP'
    assert_contains "$output_file" './shop certificate'
    [[ ! -s $event_file && ! -s $docker_log ]]
    if ! run_shop status; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'warning: the HTTPS certificate is missing or is for another IP'
}

# Use HTTPS for a network update, warn on a failed network probe, and roll back locally.
test_network_update_and_rollback_old_compose() {
    make_case network-update-rollback
    "$real_git" -C "$checkout" fetch origin >/dev/null 2>&1
    "$real_git" -C "$checkout" switch -C develop "$middle_commit" >/dev/null 2>&1
    set_network_ip 192.168.50.20
    create_real_certificate 192.168.50.20 >/dev/null
    if ! HTTPS_CURL_FAIL=1 run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$docker_log" 'docker-compose.network.yml'
    assert_contains "$output_file" 'HTTPS at https://192.168.50.20/ did not answer'
    assert_contains "$output_file" 'Updated to commit:'

    write_rollback_record "$base_commit" 0 0 '' ''
    : > "$docker_log"
    if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'this saved version has no HTTPS network Compose file'
    assert_not_contains "$docker_log" 'docker-compose.network.yml'
}

# Keep HTTPS open when the rollback goes back to a version that already supports it.
test_network_rollback_keeps_https() {
    make_case network-rollback-https
    "$real_git" -C "$checkout" fetch origin >/dev/null 2>&1
    "$real_git" -C "$checkout" switch -C develop "$middle_commit" >/dev/null 2>&1
    set_network_ip 192.168.50.20
    create_real_certificate 192.168.50.20 >/dev/null
    if ! run_shop update --yes; then cat "$output_file" >&2; exit 1; fi
    : > "$docker_log"
    if ! run_shop rollback --yes; then cat "$output_file" >&2; exit 1; fi
    [[ $("$real_git" -C "$checkout" rev-parse HEAD) == "$middle_commit" ]]
    assert_contains "$docker_log" 'docker-compose.network.yml'
    assert_contains "$output_file" 'The shop is available to other PCs at https://192.168.50.20/'
    assert_not_contains "$output_file" 'this saved version has no HTTPS network Compose file'
}

# Exercise real root and server certificate creation, renewal, and safe refusal paths.
test_certificate_generator_with_host_openssl() {
    local root_key root_cert server_key state saved_key saved_root_key wrong_key bad_key bad_csr bad_cert
    make_case certificate-openssl
    mkdir -p -- "$case_root/cert-client"
    cert_data="$case_root/cert-client"
    bash "$source_root/scripts/container/certificate.sh" --data-directory "$cert_data" --host-data-directory "$cert_data" \
        --platform linux --ip 192.168.50.30 --https-port 443 > "$output_file" 2>&1 || { cat "$output_file" >&2; exit 1; }
    root_key="$cert_data/https/private/root/root.key"
    root_cert="$cert_data/https/private/root/root.crt"
    server_key="$cert_data/https/private/server/server.key"
    server_cert="$cert_data/https/private/server/server.crt"
    [[ $(stat -c '%a' "$root_key") == 600 && $(stat -c '%a' "$server_key") == 600 ]]
    openssl verify -x509_strict -verify_ip 192.168.50.30 -CAfile "$cert_data/https/ospos-shop-root.crt" \
        -purpose sslserver "$server_cert" >/dev/null
    # Windows refuses a CN here because the root certificate limits DNS names.
    [[ $(openssl x509 -in "$server_cert" -noout -subject -nameopt RFC2253) == 'subject=O=OSPOS shop server' ]]
    state=$(certificate_tree_state "$cert_data/https")
    bash "$source_root/scripts/container/certificate.sh" --data-directory "$cert_data" --host-data-directory "$cert_data" \
        --platform linux --ip 192.168.50.30 --https-port 443 > "$output_file" 2>&1 || { cat "$output_file" >&2; exit 1; }
    [[ $state == "$(certificate_tree_state "$cert_data/https")" ]]
    assert_contains "$output_file" 'no certificate files were changed'

    root_key=$(sha256sum "$cert_data/https/private/root/root.key")
    root_cert=$(sha256sum "$cert_data/https/private/root/root.crt")
    server_key=$(sha256sum "$cert_data/https/private/server/server.key")
    bash "$source_root/scripts/container/certificate.sh" --data-directory "$cert_data" --host-data-directory "$cert_data" \
        --platform linux --ip 192.168.50.31 --https-port 443 > "$output_file" 2>&1 || { cat "$output_file" >&2; exit 1; }
    assert_contains "$output_file" 'do not need to trust anything new'
    [[ $root_key == "$(sha256sum "$cert_data/https/private/root/root.key")" ]]
    [[ $root_cert == "$(sha256sum "$cert_data/https/private/root/root.crt")" ]]
    [[ $server_key == "$(sha256sum "$cert_data/https/private/server/server.key")" ]]
    openssl verify -x509_strict -verify_ip 192.168.50.31 -CAfile "$cert_data/https/ospos-shop-root.crt" \
        -purpose sslserver "$cert_data/https/private/server/server.crt" >/dev/null

    bad_key="$case_root/outside.key"
    bad_csr="$case_root/outside.csr"
    bad_cert="$case_root/outside.crt"
    openssl ecparam -name prime256v1 -genkey -noout -out "$bad_key"
    openssl req -new -sha256 -key "$bad_key" -subj '/O=OSPOS shop server' -out "$bad_csr"
    cat > "$case_root/outside.cnf" <<'BAD_CERT'
[outside]
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature
extendedKeyUsage = serverAuth
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid,issuer
subjectAltName = IP:8.8.8.8
BAD_CERT
    openssl x509 -req -sha256 -in "$bad_csr" -CA "$cert_data/https/private/root/root.crt" \
        -CAkey "$cert_data/https/private/root/root.key" -set_serial 0x1234567890 -days 30 \
        -extfile "$case_root/outside.cnf" -extensions outside -out "$bad_cert" >/dev/null 2>&1
    if openssl verify -x509_strict -verify_ip 8.8.8.8 -CAfile "$cert_data/https/private/root/root.crt" \
        -purpose sslserver "$bad_cert" >/dev/null 2>&1; then
        printf 'The root accepted a server certificate outside its private IP ranges.\n' >&2
        exit 1
    fi

    saved_root_key="$case_root/saved-root.key"
    mv -- "$cert_data/https/private/root/root.key" "$saved_root_key"
    state=$(certificate_tree_state "$cert_data/https")
    if bash "$source_root/scripts/container/certificate.sh" --data-directory "$cert_data" --host-data-directory "$cert_data" \
        --platform linux --ip 192.168.50.31 --https-port 443 > "$output_file" 2>&1; then
        printf 'Expected a missing root key to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'root key or certificate is missing'
    [[ $state == "$(certificate_tree_state "$cert_data/https")" ]]
    mv -- "$saved_root_key" "$cert_data/https/private/root/root.key"

    saved_key="$case_root/saved-server.key"
    mv -- "$cert_data/https/private/server/server.key" "$saved_key"
    printf 'unreadable key\n' > "$cert_data/https/private/server/server.key"
    state=$(certificate_tree_state "$cert_data/https")
    if bash "$source_root/scripts/container/certificate.sh" --data-directory "$cert_data" --host-data-directory "$cert_data" \
        --platform linux --ip 192.168.50.31 --https-port 443 > "$output_file" 2>&1; then
        printf 'Expected an unreadable server key to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'server private key cannot be read'
    [[ $state == "$(certificate_tree_state "$cert_data/https")" ]]
    mv -- "$saved_key" "$cert_data/https/private/server/server.key"

    wrong_key="$case_root/wrong-root.key"
    mv -- "$cert_data/https/private/root/root.key" "$saved_root_key"
    openssl ecparam -name prime256v1 -genkey -noout -out "$wrong_key"
    cp -- "$wrong_key" "$cert_data/https/private/root/root.key"
    state=$(certificate_tree_state "$cert_data/https")
    if bash "$source_root/scripts/container/certificate.sh" --data-directory "$cert_data" --host-data-directory "$cert_data" \
        --platform linux --ip 192.168.50.31 --https-port 443 > "$output_file" 2>&1; then
        printf 'Expected a mismatched root key and certificate to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'root key and certificate are not a pair'
    [[ $state == "$(certificate_tree_state "$cert_data/https")" ]]
    mv -- "$saved_root_key" "$cert_data/https/private/root/root.key"

    mv -- "$cert_data/https/private/root" "$case_root/saved-root"
    state=$(certificate_tree_state "$cert_data/https")
    if bash "$source_root/scripts/container/certificate.sh" --data-directory "$cert_data" --host-data-directory "$cert_data" \
        --platform linux --ip 192.168.50.31 --https-port 443 > "$output_file" 2>&1; then
        printf 'Expected a missing root with a public copy to be refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'without a complete root CA'
    [[ $state == "$(certificate_tree_state "$cert_data/https")" ]]
}

# Run the certificate generator for a folder and address, with an optional PATH prefix of stand-in commands.
run_certificate_generator() {
    local folder=$1 address=$2 path_prefix=${3:-}
    PATH="${path_prefix:+$path_prefix:}$PATH" bash "$source_root/scripts/container/certificate.sh" \
        --data-directory "$folder" --host-data-directory "$folder" --platform linux --ip "$address" --https-port 443 > "$output_file" 2>&1
}

# Stop unless the server certificate verifies for an address and its settings name the same file.
assert_server_certificate() {
    local folder=$1 address=$2
    openssl verify -x509_strict -verify_ip "$address" -CAfile "$folder/https/ospos-shop-root.crt" \
        -purpose sslserver "$folder/https/private/server/server.crt" >/dev/null
    assert_contains "$folder/https/certificate.conf" "CERTIFICATE_IP=$address"
    assert_contains "$folder/https/certificate.conf" \
        "CERTIFICATE_SHA256=$(sha256sum "$folder/https/private/server/server.crt" | awk '{print $1}')"
}

# Renew a valid certificate that has the old name, once, and keep the old one when the renewal fails half way.
test_certificate_old_name_is_renewed() {
    local folder old_generator certificate stubs state keys step
    make_case certificate-old-name
    folder="$case_root/cert-client"
    certificate="$folder/https/private/server/server.crt"
    stubs="$case_root/stubs"
    mkdir -p -- "$folder" "$stubs"
    old_generator="$case_root/old-certificate.sh"
    sed 's/^O = \$server_name$/CN = OSPOS shop server/' "$source_root/scripts/container/certificate.sh" > "$old_generator"
    bash "$old_generator" --data-directory "$folder" --host-data-directory "$folder" --platform linux \
        --ip 192.168.50.40 --https-port 443 > "$output_file" 2>&1 || { cat "$output_file" >&2; exit 1; }
    [[ $(openssl x509 -in "$certificate" -noout -subject -nameopt RFC2253) == 'subject=CN=OSPOS shop server' ]]
    assert_server_certificate "$folder" 192.168.50.40
    keys=$(sha256sum "$folder/https/private/root/"* "$folder/https/private/server/server.key" "$folder/https/ospos-shop-root.crt")
    state=$(certificate_tree_state "$folder/https")

    # Each stand-in fails one step of the renewal: signing, the new certificate, then its settings.
    cat > "$stubs/openssl" <<'STUB'
#!/usr/bin/env bash
if [[ $FAIL_STEP == sign && " $* " == *' -CAkey '* ]]; then exit 1; fi
PATH=${PATH#*:} exec openssl "$@"
STUB
    cat > "$stubs/mv" <<'STUB'
#!/usr/bin/env bash
if [[ $FAIL_STEP == certificate && " $* " == *'/server.crt '*'/server/server.crt '* ]]; then exit 1; fi
if [[ $FAIL_STEP == settings && " $* " == *'/https/certificate.conf '* ]]; then exit 1; fi
PATH=${PATH#*:} exec mv "$@"
STUB
    chmod +x "$stubs/openssl" "$stubs/mv"
    for step in sign certificate settings; do
        if FAIL_STEP=$step run_certificate_generator "$folder" 192.168.50.40 "$stubs"; then
            printf 'Expected the renewal to fail at step %s.\n' "$step" >&2
            exit 1
        fi
        case $step in
            sign) assert_contains "$output_file" 'Could not sign the server certificate' ;;
            certificate) assert_contains "$output_file" 'Could not publish the server certificate' ;;
            settings) assert_contains "$output_file" 'Could not publish certificate settings' ;;
        esac
        [[ $state == "$(certificate_tree_state "$folder/https")" ]]
        assert_server_certificate "$folder" 192.168.50.40
    done

    run_certificate_generator "$folder" 192.168.50.40 || { cat "$output_file" >&2; exit 1; }
    assert_contains "$output_file" 'Created or renewed the HTTPS certificate for 192.168.50.40'
    assert_contains "$output_file" 'Next step: ./shop start'
    [[ $(openssl x509 -in "$certificate" -noout -subject -nameopt RFC2253) == 'subject=O=OSPOS shop server' ]]
    assert_server_certificate "$folder" 192.168.50.40
    [[ $keys == "$(sha256sum "$folder/https/private/root/"* "$folder/https/private/server/server.key" "$folder/https/ospos-shop-root.crt")" ]]

    state=$(certificate_tree_state "$folder/https")
    run_certificate_generator "$folder" 192.168.50.40 || { cat "$output_file" >&2; exit 1; }
    assert_contains "$output_file" 'no certificate files were changed'
    [[ $state == "$(certificate_tree_state "$folder/https")" ]]

    run_certificate_generator "$folder" 192.168.50.41 || { cat "$output_file" >&2; exit 1; }
    assert_contains "$output_file" 'do not need to trust anything new'
    [[ $(openssl x509 -in "$certificate" -noout -subject -nameopt RFC2253) == 'subject=O=OSPOS shop server' ]]
    assert_server_certificate "$folder" 192.168.50.41
    [[ $keys == "$(sha256sum "$folder/https/private/root/"* "$folder/https/private/server/server.key" "$folder/https/ospos-shop-root.crt")" ]]
}

# Run each isolated shop-command scenario without contacting a real Docker daemon.
# Run the shop command in a pseudo-terminal, so typed confirmations can be tested, with one typed line.
run_shop_in_terminal() {
    local input=$1 target=$2 command
    shift 2
    printf -v command '%q ' ./shop "$target" "$@"
    (
        cd "$checkout"
        printf '%s\n' "$input" | REAL_GIT="$real_git" REAL_UNAME="$real_uname" STATE_DIR="$state_dir" DOCKER_LOG="$docker_log" EVENTS="$event_file" \
            REMOTE_DIGEST="$remote_digest" PULLED_IMAGE_ID="${PULLED_IMAGE_ID_OVERRIDE:-$new_image_id}" \
            OSPOS_DATA_DIR="$data_dir" HOME="$case_root/home" PATH="${SHOP_TEST_PATH:-$bin_dir:$PATH}" \
            script -qec "$command" /dev/null
    ) > "$output_file" 2>&1
}

# Give the client a full database login with a non-default table prefix.
write_reset_login() {
    printf 'database.default.database=ospos\ndatabase.default.username=admin\ndatabase.default.password=reset-test-secret\ndatabase.default.DBPrefix=shop_\n' \
        > "$data_dir/secrets/app.env"
}

# Fail when the reset changed the database or stopped the app.
assert_reset_changed_nothing() {
    assert_not_contains "$event_file" 'RESET_SQL'
    assert_not_contains "$event_file" 'COMPOSE_STOP'
    [[ ! -e $data_dir/restore.unfinished ]] || { printf 'The reset left a restore marker.\n' >&2; exit 1; }
}

# Refuse the handover reset before any backup when it cannot be confirmed by typing or the shop is not in a safe state.
test_handover_reset_refusals_before_backup() {
    make_case handover-reset-refusals
    write_reset_login
    if run_shop_in_terminal 'RESET SHOP DATA' handover-reset --yes; then printf 'handover-reset accepted --yes\n' >&2; exit 1; fi
    assert_contains "$output_file" '--yes cannot be used with handover-reset'
    if run_shop_with_input 'RESET SHOP DATA' handover-reset; then printf 'handover-reset ran without a terminal\n' >&2; exit 1; fi
    assert_contains "$output_file" 'handover-reset needs a terminal'
    : > "$data_dir/restore.unfinished"
    if run_shop_in_terminal 'RESET SHOP DATA' handover-reset; then printf 'handover-reset ran after an unfinished restore\n' >&2; exit 1; fi
    assert_contains "$output_file" 'A restore did not finish'
    rm -f -- "$data_dir/restore.unfinished"
    : > "$data_dir/rollback.unfinished"
    if run_shop_in_terminal 'RESET SHOP DATA' handover-reset; then printf 'handover-reset ran after an unfinished rollback\n' >&2; exit 1; fi
    assert_contains "$output_file" 'A rollback did not finish'
    rm -f -- "$data_dir/rollback.unfinished"
    printf 'UPDATE_SOURCE_IMAGE_ID=%s\n' "$old_image_id" > "$data_dir/update.in-progress"
    if run_shop_in_terminal 'RESET SHOP DATA' handover-reset; then printf 'handover-reset ran during an update\n' >&2; exit 1; fi
    assert_contains "$output_file" 'An update did not finish'
    rm -f -- "$data_dir/update.in-progress"
    write_old_lock
    if run_shop_in_terminal 'RESET SHOP DATA' handover-reset; then printf 'handover-reset ran while the lock was held\n' >&2; exit 1; fi
    assert_contains "$output_file" 'Another shop command or backup is running'
    rm -rf -- "$data_dir/.shop-command.lock"
    if RESET_ADMIN_COUNT=0 run_shop_in_terminal 'RESET SHOP DATA' handover-reset; then printf 'handover-reset ran without admin\n' >&2; exit 1; fi
    assert_contains "$output_file" 'no active employee with the username admin'
    if RESET_OPEN_CARTS=2 run_shop_in_terminal 'RESET SHOP DATA' handover-reset; then printf 'handover-reset ran with open carts\n' >&2; exit 1; fi
    assert_contains "$output_file" '2 register(s) have a sale or receiving in progress'
    assert_not_contains "$event_file" 'BACKUP'
    assert_reset_changed_nothing
    [[ ! -d $data_dir/.shop-command.lock ]]
}

# Stop when the backup fails or the typed phrase is wrong, and name the backup before asking.
test_handover_reset_backup_failure_and_wrong_phrase() {
    make_case handover-reset-no-confirm
    write_reset_login
    if BACKUP_FAIL=1 run_shop_in_terminal 'RESET SHOP DATA' handover-reset; then printf 'handover-reset ran after a failed backup\n' >&2; exit 1; fi
    assert_contains "$output_file" 'The backup launcher failed'
    assert_not_contains "$output_file" 'Type RESET SHOP DATA'
    assert_reset_changed_nothing
    : > "$event_file"
    if run_shop_in_terminal 'reset shop data' handover-reset; then printf 'handover-reset accepted the wrong phrase\n' >&2; exit 1; fi
    assert_contains "$output_file" "Backup taken: $data_dir/backups/ospos-backup-20260924-010101.tar.gz"
    assert_contains "$output_file" 'Type RESET SHOP DATA to continue'
    assert_contains "$output_file" 'The confirmation did not match; the shop data was not changed.'
    assert_contains "$event_file" 'BACKUP'
    assert_reset_changed_nothing
}

# Back up, stop the app, run the reset SQL with the shop prefix, clear the marker, and start the shop again.
test_handover_reset_success_order() {
    make_case handover-reset-success
    write_reset_login
    if ! run_shop_in_terminal 'RESET SHOP DATA' handover-reset; then cat "$output_file" >&2; exit 1; fi
    local backup stop reset up
    backup=$(event_line BACKUP)
    stop=$(event_line COMPOSE_STOP)
    reset=$(event_line RESET_SQL)
    up=$(awk -v after="$reset" '$0 == "COMPOSE_UP" && NR > after { print NR; exit }' "$event_file")
    [[ -n $backup && -n $stop && -n $reset && -n $up ]] && (( backup < stop && stop < reset && reset < up )) \
        || { printf 'Unexpected handover reset order:\n' >&2; cat "$event_file" >&2; exit 1; }
    assert_contains "$output_file" 'Backup taken:'
    assert_contains "$output_file" 'Items: 0'
    assert_contains "$output_file" 'Employees: 1'
    assert_contains "$output_file" 'Handover reset finished.'
    assert_contains "$event_file" 'BACKUP_KIND=handover'
    [[ ! -e $data_dir/restore.unfinished ]]
    [[ $(sed -n '1p' "$state_dir/reset_sql_input") == reset-test-secret ]]
    assert_contains "$state_dir/reset_sql_input" 'DELETE FROM `shop_sales`;'
    assert_not_contains "$state_dir/reset_sql_input" '`ospos_'
    assert_not_contains "$docker_log" 'reset-test-secret'
}

# Keep the restore marker and name the backup when the reset SQL fails, and restart when a cart opened after the backup.
test_handover_reset_failure_and_late_cart() {
    make_case handover-reset-failure
    write_reset_login
    if RESET_SQL_FAIL=1 run_shop_in_terminal 'RESET SHOP DATA' handover-reset; then printf 'handover-reset hid a SQL failure\n' >&2; exit 1; fi
    assert_contains "$output_file" 'the reset stopped part way'
    assert_contains "$output_file" 'Recovery command: ./shop restore ARCHIVE=ospos-backup-20260924-010101.tar.gz'
    [[ -e $data_dir/restore.unfinished ]]
    local reset
    reset=$(event_line RESET_SQL)
    if awk -v after="$reset" '$0 == "COMPOSE_UP" && NR > after { found = 1 } END { exit !found }' "$event_file"; then
        printf 'The shop started after a failed reset.\n' >&2; exit 1
    fi
    if run_shop start; then printf 'The shop started with the reset marker present.\n' >&2; exit 1; fi
    make_case handover-reset-late-cart
    write_reset_login
    if RESET_OPEN_CARTS_AFTER_STOP=1 run_shop_in_terminal 'RESET SHOP DATA' handover-reset; then printf 'handover-reset ignored a late cart\n' >&2; exit 1; fi
    assert_contains "$output_file" '1 register(s) have a sale or receiving in progress'
    assert_not_contains "$event_file" 'RESET_SQL'
    [[ ! -e $data_dir/restore.unfinished ]]
    [[ $(tail -n 1 "$event_file") == COMPOSE_UP ]]
    : > "$event_file"
    if RESET_OPEN_CARTS_AFTER_STOP=1 APP_UP_FAIL=1 run_shop_in_terminal 'RESET SHOP DATA' handover-reset; then printf 'handover-reset hid a failed restart\n' >&2; exit 1; fi
    assert_contains "$output_file" 'Recovery command: ./shop start'
}

# Show the correction without a backup, then back up before the apply command.
test_correct_delivery_vat_show_and_apply_order() {
    make_case correct-delivery-vat-order
    if ! run_shop correct-delivery-vat; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$event_file" 'VAT_CHECK'
    assert_not_contains "$event_file" 'BACKUP'
    assert_contains "$docker_log" 'exec -T --user www-data ospos php spark receivings:correct-vat'
    assert_contains "$output_file" 'Nothing was changed.'

    : > "$event_file"
    if ! run_shop correct-delivery-vat --apply; then cat "$output_file" >&2; exit 1; fi
    local check backup apply
    check=$(event_line VAT_CHECK)
    backup=$(event_line BACKUP)
    apply=$(event_line VAT_APPLY)
    [[ -n $check && -n $backup && -n $apply ]] && (( check < backup && backup < apply )) \
        || { printf 'Unexpected delivery VAT correction order:\n' >&2; cat "$event_file" >&2; exit 1; }
    assert_contains "$event_file" 'BACKUP_KIND=manual'
    assert_contains "$output_file" "Backup taken: $data_dir/backups/ospos-backup-20260924-010101.tar.gz"
    assert_contains "$output_file" 'Restore it with: ./shop restore ARCHIVE=ospos-backup-20260924-010101.tar.gz'
    assert_contains "$output_file" 'Corrected 1 deliveries. Read back: all match.'
}

# Refuse before a backup when the check fails or finds no work; explain an old app image.
test_correct_delivery_vat_refusals_and_old_image() {
    make_case correct-delivery-vat-refusals
    if ! VAT_SHOW_OUTPUT=$'No deliveries need correction.\nNothing was changed.' run_shop correct-delivery-vat --apply; then
        printf 'A no-work VAT correction returned an error.\n' >&2
        exit 1
    fi
    assert_contains "$event_file" 'VAT_CHECK'
    assert_not_contains "$event_file" 'BACKUP'
    assert_not_contains "$event_file" 'VAT_APPLY'

    : > "$event_file"
    if VAT_SHOW_STATUS=1 VAT_SHOW_OUTPUT='The setting is off. No delivery was changed.' run_shop correct-delivery-vat --apply; then
        printf 'The shop applied after the VAT check refused.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'setting is off'
    assert_not_contains "$output_file" 'did not answer'
    assert_contains "$docker_log" 'receivings:correct-vat --check-open-returns'
    assert_not_contains "$event_file" 'BACKUP'
    assert_not_contains "$event_file" 'VAT_APPLY'

    if VAT_SHOW_STATUS=1 VAT_SHOW_OUTPUT='service "ospos" is not running' run_shop correct-delivery-vat --apply; then
        printf 'The delivery VAT correction ran with the app stopped.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'The shop app did not answer. No delivery was changed.'
    assert_contains "$output_file" './shop start'
    assert_not_contains "$event_file" 'BACKUP'

    if VAT_APPLY_STATUS=137 VAT_APPLY_OUTPUT='Killed' run_shop correct-delivery-vat --apply; then
        printf 'A killed delivery VAT correction returned success.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'The correction stopped before it could answer.'
    assert_not_contains "$output_file" 'No delivery was changed.'

    : > "$event_file"
    if VAT_OLD_IMAGE=1 run_shop correct-delivery-vat; then
        printf 'An old app image ran the VAT correction command.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Run ./shop update first.'
    assert_not_contains "$event_file" 'BACKUP'
    assert_not_contains "$event_file" 'VAT_APPLY'

    : > "$event_file"
    : > "$data_dir/restore.unfinished"
    if run_shop correct-delivery-vat; then
        printf 'The delivery VAT correction ran with an unfinished restore.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'A restore did not finish'
    assert_not_contains "$event_file" 'VAT_CHECK'
    rm -f -- "$data_dir/restore.unfinished"

    : > "$data_dir/rollback.unfinished"
    if run_shop correct-delivery-vat; then
        printf 'The delivery VAT correction ran with an unfinished rollback.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'A rollback did not finish'
    assert_not_contains "$event_file" 'VAT_CHECK'
    rm -f -- "$data_dir/rollback.unfinished"

    printf 'UPDATE_SOURCE_IMAGE_ID=%s\n' "$old_image_id" > "$data_dir/update.in-progress"
    if run_shop correct-delivery-vat; then
        printf 'The delivery VAT correction ran during an update.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'An update did not finish'
    assert_not_contains "$event_file" 'VAT_CHECK'
    rm -f -- "$data_dir/update.in-progress"

    set_shop_branch mislmani
    set_wanted_branch develop
    if run_shop correct-delivery-vat; then
        printf 'The delivery VAT correction ran with a branch mismatch.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'OSPOS_BRANCH changed from mislmani to develop'
    assert_not_contains "$event_file" 'VAT_CHECK'

    set_shop_branch develop
    : > "$event_file"
    write_old_lock
    if run_shop correct-delivery-vat; then
        printf 'The delivery VAT correction ran while the shop lock was held.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Another shop command or backup is running'
    assert_not_contains "$event_file" 'VAT_CHECK'
}

# Leave data unchanged if the automatic backup fails.
test_correct_delivery_vat_backup_failure() {
    make_case correct-delivery-vat-backup-failure
    if BACKUP_FAIL=1 run_shop correct-delivery-vat --apply; then
        printf 'The delivery VAT correction applied after the backup failed.\n' >&2
        exit 1
    fi
    assert_contains "$event_file" 'VAT_CHECK'
    assert_contains "$event_file" 'BACKUP_KIND=manual'
    assert_not_contains "$event_file" 'VAT_APPLY'
    assert_contains "$output_file" 'The backup launcher failed.'
    assert_contains "$output_file" 'No delivery was changed.'
}

# Use the same non-interactive app command and accepted backup kind from Windows mode.
test_windows_correct_delivery_vat() {
    make_case windows-correct-delivery-vat
    prepare_windows_client
    cat > "$bin_dir/powershell.exe" <<'POWERSHELL'
#!/usr/bin/env bash
if [[ $* == *backup.ps1* ]]; then
    printf 'BACKUP\nBACKUP_KIND=manual\n' >> "$EVENTS"
    mkdir -p -- "$OSPOS_DATA_DIR/backups"
    : > "$OSPOS_DATA_DIR/backups/ospos-backup-20261214-101010.tar.gz"
    printf 'manual\n' > "$OSPOS_DATA_DIR/backups/ospos-backup-20261214-101010.tar.gz.kind"
    printf '2026-12-14T10:10:10Z result=ok archive=ospos-backup-20261214-101010.tar.gz size=1 deleted=0 copy=none copy_deleted=0 message=ok\n' \
        >> "$OSPOS_DATA_DIR/backups/backup.log"
fi
POWERSHELL
    chmod +x "$bin_dir/powershell.exe"
    if ! WINDOWS_MODE=1 run_shop correct-delivery-vat --apply; then cat "$output_file" >&2; exit 1; fi
    local check backup apply
    check=$(event_line VAT_CHECK)
    backup=$(event_line BACKUP)
    apply=$(event_line VAT_APPLY)
    [[ -n $check && -n $backup && -n $apply ]] && (( check < backup && backup < apply )) \
        || { printf 'Unexpected Windows delivery VAT correction order:\n' >&2; cat "$event_file" >&2; exit 1; }
    assert_contains "$event_file" 'BACKUP_KIND=manual'
    assert_contains "$output_file" 'Backup taken: C:/OSPOS/Client/backups/ospos-backup-20261214-101010.tar.gz'
    assert_contains "$docker_log" 'exec -T --user www-data ospos php spark receivings:correct-vat'
}

# Run the handover reset with the fixed Windows client folder and the PowerShell backup launcher.
test_windows_handover_reset() {
    make_case windows-handover-reset
    prepare_windows_client
    cat > "$bin_dir/powershell.exe" <<'POWERSHELL'
#!/usr/bin/env bash
if [[ $* == *backup.ps1* ]]; then
    printf 'BACKUP\nBACKUP_KIND=handover\n' >> "$EVENTS"
    mkdir -p -- "$OSPOS_DATA_DIR/backups"
    : > "$OSPOS_DATA_DIR/backups/ospos-backup-20261214-101010.tar.gz"
    printf 'handover\n' > "$OSPOS_DATA_DIR/backups/ospos-backup-20261214-101010.tar.gz.kind"
    printf '2026-12-14T10:10:10Z result=ok archive=ospos-backup-20261214-101010.tar.gz size=1 deleted=0 copy=none copy_deleted=0 message=ok\n' \
        >> "$OSPOS_DATA_DIR/backups/backup.log"
fi
POWERSHELL
    chmod +x "$bin_dir/powershell.exe"
    if ! WINDOWS_MODE=1 run_shop_in_terminal 'RESET SHOP DATA' handover-reset; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Backup taken: C:/OSPOS/Client/backups/ospos-backup-20261214-101010.tar.gz'
    assert_contains "$output_file" 'Handover reset finished.'
    [[ $(sed -n '1p' "$state_dir/reset_sql_input") == shop-test-secret ]]
    assert_contains "$state_dir/reset_sql_input" 'DELETE FROM `ospos_sales`;'
    [[ ! -e $windows_client_dir/restore.unfinished ]]
    [[ ! -e $data_dir/restore.unfinished ]]
}

# Fail when a close refusal has already invoked a Compose stop.
assert_no_close_stop() {
    if grep -Eq '^compose .* stop( |$)' "$docker_log"; then
        printf 'A refused close stopped a container.\n' >&2
        cat "$docker_log" >&2
        exit 1
    fi
}

# Close both services in order, keep their containers, then start the shop again.
test_close_and_start_after_close() {
    make_case close-start
    if ! run_shop close --yes; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'The shop is closed. The database ended cleanly.'
    app_stop_line=$(grep -nE '^compose .* stop -t 60 ospos$' "$docker_log" | cut -d: -f1 | head -n 1)
    mysql_stop_line=$(grep -nE '^compose .* stop -t 60 mysql$' "$docker_log" | cut -d: -f1 | head -n 1)
    [[ -n $app_stop_line && -n $mysql_stop_line && $app_stop_line -lt $mysql_stop_line ]] || {
        printf 'close did not stop ospos before mysql, both with -t 60.\n' >&2
        cat "$docker_log" >&2
        exit 1
    }
    if grep -Eq '^(compose .* (down|rm|kill)( |$)|rm( |$)|kill( |$))' "$docker_log"; then
        printf 'close removed, killed, or brought down a container.\n' >&2
        cat "$docker_log" >&2
        exit 1
    fi
    [[ ! -e $data_dir/.shop-command.lock ]] || { printf 'close left its lock behind.\n' >&2; exit 1; }
    assert_contains "$data_dir/db-state.txt" 'Monday sale'
    if ! run_shop start; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$event_file" 'COMPOSE_UP'
}

# Reject a database that Docker had to kill after the stop timeout.
test_close_rejects_database_exit_137() {
    make_case close-db-timeout
    if MYSQL_EXIT_CODE=137 run_shop close; then
        printf 'close accepted database exit code 137.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'database did not end cleanly (exit code: 137)'
    assert_not_contains "$output_file" 'The shop is closed. The database ended cleanly.'
    assert_contains "$output_file" 'The containers and data are kept.'
    assert_contains "$output_file" './shop start'
}

# Keep reporting an unclean database exit until a later clean start and close.
test_close_rejects_database_exit_137_again() {
    make_case close-db-timeout-again
    if MYSQL_EXIT_CODE=137 run_shop close; then
        printf 'close accepted database exit code 137.\n' >&2
        exit 1
    fi
    if run_shop close; then
        printf 'second close accepted the previous database exit code 137.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'The database did not end cleanly the last time (exit code: 137).'
    [[ $(grep -cE '^compose .* stop -t 60 mysql$' "$docker_log") == 1 ]] \
        || { printf 'second close tried to stop the database again.\n' >&2; cat "$docker_log" >&2; exit 1; }
}

# Reject a database that is not exited even when Docker reports exit code zero.
test_close_rejects_database_without_clean_exit_state() {
    make_case close-db-created-state
    if MYSQL_FINAL_STATE=created run_shop close; then
        printf 'close accepted a database container that never ran.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'The database is not cleanly stopped (state: created).'
    assert_not_contains "$output_file" 'The shop is closed. The database ended cleanly.'
    [[ $(grep -Fc 'inspect --format {{.State.Status}}|{{.State.ExitCode}} mysql-container' "$docker_log") == 1 ]] \
        || { printf 'close did not make exactly one combined final database inspect.\n' >&2; cat "$docker_log" >&2; exit 1; }
    assert_not_contains "$docker_log" 'inspect --format {{.State.ExitCode}} mysql-container'

    make_case close-db-running-final-state
    if MYSQL_FINAL_STATE=running run_shop close; then
        printf 'close accepted a database that was running during the final check.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'The database is not cleanly stopped (state: running).'
    assert_not_contains "$output_file" 'The shop is closed. The database ended cleanly.'

    make_case close-db-exited-cr
    if ! MYSQL_FINAL_STATUS_CR=1 run_shop close; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'The shop is closed. The database ended cleanly.'
}

# Refuse to check containers under the checkout name when Compose is configured with another project name.
test_close_checks_configured_compose_project_name() {
    make_case close-compose-name-mismatch
    printf 'COMPOSE_PROJECT_NAME=other\n' >> "$data_dir/ospos.conf"
    printf 'false\n' > "$state_dir/ospos_running"
    printf 'false\n' > "$state_dir/mysql_running"
    if (unset COMPOSE_PROJECT_NAME; run_shop close); then
        printf 'close accepted an ospos.conf project name that differs from the default.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'COMPOSE_PROJECT_NAME in ospos.conf is "other", but this checkout uses "checkout".'
    assert_not_contains "$docker_log" 'ps -a'
    assert_no_close_stop

    make_case close-compose-name-export-mismatch
    printf '  export   COMPOSE_PROJECT_NAME = other\n' >> "$data_dir/ospos.conf"
    if (unset COMPOSE_PROJECT_NAME; run_shop close); then
        printf 'close accepted an exported ospos.conf project name that differs from the default.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'COMPOSE_PROJECT_NAME in ospos.conf is "other", but this checkout uses "checkout".'
    assert_not_contains "$docker_log" 'ps -a'
    assert_no_close_stop

    make_case close-compose-name-matches
    printf 'COMPOSE_PROJECT_NAME=checkout\n' >> "$data_dir/ospos.conf"
    if ! (unset COMPOSE_PROJECT_NAME; run_shop close); then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'The shop is closed. The database ended cleanly.'
    assert_contains "$docker_log" 'stop -t 60 mysql'
}

# Prefer status guidance over start guidance while an update recovery marker exists.
test_close_exit_137_with_update_marker_has_one_next_step() {
    make_case close-db-timeout-update-marker
    : > "$data_dir/update.in-progress"
    if MYSQL_EXIT_CODE=137 run_shop close; then
        printf 'close accepted database exit code 137 with an update marker.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'The database did not end cleanly (exit code: 137).'
    assert_contains "$output_file" 'Run ./shop status for the next step.'
    assert_not_contains "$output_file" 'Start the shop with ./shop start.'
    assert_not_contains "$output_file" 'Recovery command:'
    [[ $(grep -Fc 'Run ./shop status for the next step.' "$output_file") == 1 ]] \
        || { printf 'close printed more than one next step.\n' >&2; cat "$output_file" >&2; exit 1; }
}

# Use the rollback next step from shop start when only UPDATE_PENDING remains.
test_close_exit_137_with_update_pending_only_has_start_next_step() {
    make_case close-db-timeout-update-pending-only
    write_rollback_record "$base_commit" 0 1 "$middle_commit" "$digest_old" "$old_image_id"
    if MYSQL_EXIT_CODE=137 run_shop close; then
        printf 'close accepted database exit code 137 with UPDATE_PENDING only.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'Run ./shop rollback for the recovery step.'
    assert_not_contains "$output_file" 'Start the shop with ./shop start.'
    assert_not_contains "$output_file" 'Run ./shop status for the next step.'
    [[ $(grep -Fc 'Run ./shop rollback for the recovery step.' "$output_file") == 1 ]] \
        || { printf 'close printed more than one recovery next step.\n' >&2; cat "$output_file" >&2; exit 1; }
}

# Return success on a second close only when the previous database exit was clean.
test_close_second_clean_close_is_successful() {
    make_case close-clean-again
    if ! run_shop close; then cat "$output_file" >&2; exit 1; fi
    if ! run_shop close; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'The shop is already closed. The database ended cleanly.'
    [[ $(grep -cE '^compose .* stop -t 60 mysql$' "$docker_log") == 1 ]] \
        || { printf 'second clean close tried to stop the database again.\n' >&2; cat "$docker_log" >&2; exit 1; }
}

# Allow a manual close with no app container, but still require one database and at most one app.
test_close_requires_one_database_and_at_most_one_app() {
    make_case close-missing-app
    if ! NO_OSPOS_CONTAINER=1 run_shop close; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'The shop is closed. The database ended cleanly.'
    assert_contains "$docker_log" 'stop -t 60 mysql'
    assert_not_contains "$docker_log" 'stop -t 60 ospos'

    make_case close-missing-app-after-failure
    if NO_OSPOS_CONTAINER=1 MYSQL_EXIT_CODE=137 run_shop close; then
        printf 'close accepted database exit code 137 without an app container.\n' >&2
        exit 1
    fi
    if NO_OSPOS_CONTAINER=1 run_shop close; then
        printf 'second close without an app container accepted the earlier exit code 137.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'did not end cleanly the last time (exit code: 137)'

    make_case close-created-app
    if ! OSPOS_APP_STATUS=created run_shop close; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'The shop is closed. The database ended cleanly.'
    assert_contains "$docker_log" 'stop -t 60 mysql'

    make_case close-no-database
    if NO_MYSQL_CONTAINER=1 run_shop close; then
        printf 'close accepted a missing database container.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'The database container was not found.'
    assert_contains "$output_file" './shop start'
    assert_no_close_stop

    make_case close-no-containers
    if NO_OSPOS_CONTAINER=1 NO_MYSQL_CONTAINER=1 run_shop close; then
        printf 'close accepted a shop with no containers.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'The database container was not found.'
    assert_no_close_stop

    make_case close-multiple-apps
    printf 'false\n' > "$state_dir/ospos_running"
    if OSPOS_CONTAINER_IDS=$'app-container\napp-container-2' run_shop close; then
        printf 'close accepted two app containers.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'More than one app container was found.'
    assert_no_close_stop
}

# Refuse a database that remains active or an app that stays paused or restarting after stop.
test_close_rechecks_running_paused_and_restarting_states() {
    make_case close-database-still-running
    if MYSQL_STOP_STILL_RUNNING=1 run_shop close; then
        printf 'close accepted a database that remained running after stop.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'The database container is still running, paused, or restarting.'

    make_case close-app-paused-after-stop
    if APP_PAUSED_AFTER_STOP=true run_shop close; then
        printf 'close accepted an app container that remained paused after stop.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'The app container did not stop.'
    assert_not_contains "$docker_log" 'stop -t 60 mysql'

    make_case close-app-restarting-after-stop
    if APP_RESTARTING_AFTER_STOP=true run_shop close; then
        printf 'close accepted an app container that remained restarting after stop.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'The app container did not stop.'
    assert_not_contains "$docker_log" 'stop -t 60 mysql'
}

# Retry acquisition when a backup claims the lock between close attempts.
test_close_backup_takes_lock_between_retries() {
    local lock_directory lock_count
    make_case close-backup-lock-race
    lock_directory="$data_dir/.shop-command.lock"
    mkdir -p -- "$lock_directory"
    printf 'backup\n' > "$lock_directory/command"
    cat > "$bin_dir/mkdir" <<'MKDIR'
#!/usr/bin/env bash
lock_directory="$OSPOS_DATA_DIR/.shop-command.lock"
if [[ ${*: -1} == "$lock_directory" ]]; then
    count=0
    [[ ! -f $SHOP_TEST_CASE/lock-mkdir-count ]] || count=$(<"$SHOP_TEST_CASE/lock-mkdir-count")
    count=$((count + 1))
    printf '%s\n' "$count" > "$SHOP_TEST_CASE/lock-mkdir-count"
    if (( count == 2 )); then
        rm -f -- "$lock_directory/command"
        rmdir -- "$lock_directory"
        "$REAL_MKDIR" -p -- "$lock_directory"
        printf 'backup\n' > "$lock_directory/command"
    elif (( count == 3 )); then
        rm -f -- "$lock_directory/command"
        rmdir -- "$lock_directory"
    fi
fi
exec "$REAL_MKDIR" "$@"
MKDIR
    chmod +x "$bin_dir/mkdir"
    cat > "$bin_dir/sleep" <<'SLEEP'
#!/usr/bin/env bash
exit 0
SLEEP
    chmod +x "$bin_dir/sleep"
    if ! SHOP_TEST_CASE="$case_root" OSPOS_CLOSE_WAIT_SECONDS=4 OSPOS_CLOSE_POLL_SECONDS=1 run_shop close; then
        cat "$output_file" >&2
        exit 1
    fi
    assert_contains "$output_file" 'Waiting for the running backup to finish.'
    assert_contains "$output_file" 'The shop is closed. The database ended cleanly.'
    lock_count=$(<"$case_root/lock-mkdir-count")
    [[ $lock_count == 3 ]] || { printf 'close made %s lock attempts; expected 3.\n' "$lock_count" >&2; exit 1; }
}

# Strip CR and newline from backup ownership and survive the owner file vanishing while read.
test_close_backup_owner_file_edges() {
    local lock_directory
    make_case close-backup-owner-cr
    lock_directory="$data_dir/.shop-command.lock"
    mkdir -p -- "$lock_directory"
    printf 'backup\r\n' > "$lock_directory/command"
    cat > "$bin_dir/mkdir" <<'MKDIR'
#!/usr/bin/env bash
lock_directory="$OSPOS_DATA_DIR/.shop-command.lock"
if [[ ${*: -1} == "$lock_directory" ]]; then
    count=0
    [[ ! -f $SHOP_TEST_CASE/lock-mkdir-count ]] || count=$(<"$SHOP_TEST_CASE/lock-mkdir-count")
    count=$((count + 1))
    printf '%s\n' "$count" > "$SHOP_TEST_CASE/lock-mkdir-count"
    if (( count == 2 )); then
        rm -f -- "$lock_directory/command"
        rmdir -- "$lock_directory"
    fi
fi
exec "$REAL_MKDIR" "$@"
MKDIR
    chmod +x "$bin_dir/mkdir"
    cat > "$bin_dir/sleep" <<'SLEEP'
#!/usr/bin/env bash
exit 0
SLEEP
    chmod +x "$bin_dir/sleep"
    if ! SHOP_TEST_CASE="$case_root" OSPOS_CLOSE_WAIT_SECONDS=2 OSPOS_CLOSE_POLL_SECONDS=1 run_shop close; then
        cat "$output_file" >&2
        exit 1
    fi
    assert_contains "$output_file" 'Waiting for the running backup to finish.'
    assert_contains "$output_file" 'The shop is closed. The database ended cleanly.'

    make_case close-owner-vanishes
    lock_directory="$data_dir/.shop-command.lock"
    mkdir -p -- "$lock_directory"
    printf 'backup\n' > "$lock_directory/command"
    if VANISH_OWNER_FILE=1 run_shop close; then
        printf 'close accepted a lock whose owner file vanished while being read.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'command: unknown'
    assert_no_close_stop
}

# Leave the database running when the app does not stop.
test_close_app_stop_failure_keeps_database_running() {
    make_case close-app-failure
    if APP_STOP_FAIL=1 run_shop close; then
        printf 'close succeeded when the app stop failed.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'The app container did not stop.'
    assert_contains "$docker_log" 'stop -t 60 ospos'
    assert_not_contains "$docker_log" 'stop -t 60 mysql'
}

# Wait for a backup lock that disappears and refuse one that reaches the short timeout.
test_close_waits_for_backup_lock() {
    local backup_job
    make_case close-backup-waits
    mkdir -p -- "$data_dir/.shop-command.lock"
    printf 'backup' > "$data_dir/.shop-command.lock/command"
    (
        sleep 0.2
        rm -f -- "$data_dir/.shop-command.lock/command"
        rmdir -- "$data_dir/.shop-command.lock"
    ) &
    backup_job=$!
    if ! OSPOS_CLOSE_WAIT_SECONDS=2 OSPOS_CLOSE_POLL_SECONDS=1 run_shop close; then
        wait "$backup_job" || true
        cat "$output_file" >&2
        exit 1
    fi
    wait "$backup_job"
    assert_contains "$output_file" 'Waiting for the running backup to finish.'
    assert_contains "$output_file" 'The shop is closed. The database ended cleanly.'

    make_case close-backup-command-created
    mkdir -p -- "$data_dir/.shop-command.lock"
    (
        sleep 0.2
        printf 'backup' > "$data_dir/.shop-command.lock/command"
        sleep 1.5
        rm -f -- "$data_dir/.shop-command.lock/command"
        rmdir -- "$data_dir/.shop-command.lock"
    ) &
    backup_job=$!
    if ! OSPOS_CLOSE_WAIT_SECONDS=4 OSPOS_CLOSE_POLL_SECONDS=1 run_shop close; then
        wait "$backup_job" || true
        cat "$output_file" >&2
        exit 1
    fi
    wait "$backup_job"
    assert_contains "$output_file" 'Waiting for the running backup to finish.'
    assert_contains "$output_file" 'The shop is closed. The database ended cleanly.'

    make_case close-backup-times-out
    mkdir -p -- "$data_dir/.shop-command.lock"
    printf 'backup' > "$data_dir/.shop-command.lock/command"
    if OSPOS_CLOSE_WAIT_SECONDS=1 OSPOS_CLOSE_POLL_SECONDS=1 run_shop close; then
        printf 'close did not refuse the backup lock at its timeout.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'The backup is still running after 1 seconds (command: backup).'
    assert_no_close_stop
    [[ -d $data_dir/.shop-command.lock ]] || { printf 'close removed the backup lock.\n' >&2; exit 1; }
    assert_contains "$data_dir/.shop-command.lock/command" 'backup'
}

# Refuse other and incomplete locks without stopping or removing them.
test_close_refuses_other_and_incomplete_locks() {
    make_case close-update-lock
    mkdir -p -- "$data_dir/.shop-command.lock"
    printf 'update' > "$data_dir/.shop-command.lock/command"
    if run_shop close; then printf 'close accepted an update lock.\n' >&2; exit 1; fi
    assert_contains "$output_file" 'command: update'
    assert_not_contains "$output_file" 'Waiting for the running backup'
    assert_no_close_stop
    [[ -d $data_dir/.shop-command.lock ]] || { printf 'close removed the update lock.\n' >&2; exit 1; }
    assert_contains "$data_dir/.shop-command.lock/command" 'update'

    make_case close-incomplete-lock
    mkdir -p -- "$data_dir/.shop-command.lock"
    if OSPOS_CLOSE_WAIT_SECONDS=1 OSPOS_CLOSE_POLL_SECONDS=1 run_shop close; then
        printf 'close accepted a lock with no command file.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'command: unknown'
    assert_no_close_stop
    [[ -d $data_dir/.shop-command.lock ]] || { printf 'close removed the incomplete lock.\n' >&2; exit 1; }
    [[ ! -e $data_dir/.shop-command.lock/command ]] || { printf 'close changed the incomplete lock.\n' >&2; exit 1; }
}

# Preserve restore and rollback markers while refusing an unsafe close.
test_close_refuses_unfinished_restore_and_rollback() {
    make_case close-restore-marker
    : > "$data_dir/restore.unfinished"
    if run_shop close; then printf 'close accepted restore.unfinished.\n' >&2; exit 1; fi
    assert_contains "$output_file" 'A restore did not complete successfully.'
    [[ -e $data_dir/restore.unfinished ]] || { printf 'close removed restore.unfinished.\n' >&2; exit 1; }
    assert_no_close_stop

    make_case close-rollback-marker
    : > "$data_dir/rollback.unfinished"
    if run_shop close; then printf 'close accepted rollback.unfinished.\n' >&2; exit 1; fi
    assert_contains "$output_file" 'A rollback did not finish'
    [[ -e $data_dir/rollback.unfinished ]] || { printf 'close removed rollback.unfinished.\n' >&2; exit 1; }
    assert_no_close_stop
}

# Allow closing during an interrupted update without changing its marker.
test_close_keeps_update_marker() {
    make_case close-update-marker
    printf 'partial update source marker\n' > "$data_dir/update.in-progress"
    cp -- "$data_dir/update.in-progress" "$case_root/update-marker.before"
    if ! run_shop close; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'The shop is closed. The database ended cleanly.'
    cmp -s -- "$case_root/update-marker.before" "$data_dir/update.in-progress" \
        || { printf 'close changed update.in-progress.\n' >&2; exit 1; }
}

# Report an already stopped shop without issuing another stop.
test_close_when_already_closed() {
    make_case close-already-closed
    printf 'false\n' > "$state_dir/ospos_running"
    printf 'false\n' > "$state_dir/mysql_running"
    if ! run_shop close; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'The shop is already closed.'
    assert_no_close_stop
}

# Stop only the service that is still running.
test_close_when_only_one_service_runs() {
    make_case close-only-app
    printf 'false\n' > "$state_dir/mysql_running"
    if ! run_shop close; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'The shop is closed. The database ended cleanly.'
    assert_contains "$docker_log" 'stop -t 60 ospos'
    assert_not_contains "$docker_log" 'stop -t 60 mysql'

    make_case close-only-database
    printf 'false\n' > "$state_dir/ospos_running"
    if ! run_shop close; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'The shop is closed. The database ended cleanly.'
    assert_not_contains "$docker_log" 'stop -t 60 ospos'
    assert_contains "$docker_log" 'stop -t 60 mysql'
}

# Reject timing settings that are not whole seconds before stopping either service.
test_close_rejects_non_integer_wait_settings() {
    make_case close-bad-wait
    if OSPOS_CLOSE_WAIT_SECONDS=1.5 run_shop close; then
        printf 'close accepted a fractional wait setting.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'OSPOS_CLOSE_WAIT_SECONDS must be a whole number'
    assert_no_close_stop

    make_case close-long-wait
    if OSPOS_CLOSE_WAIT_SECONDS=601 run_shop close; then
        printf 'close accepted a wait longer than 600 seconds.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'must be from 0 to 600'
    assert_no_close_stop

    make_case close-bad-poll
    if OSPOS_CLOSE_POLL_SECONDS=0 run_shop close; then
        printf 'close accepted a zero poll setting.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'OSPOS_CLOSE_POLL_SECONDS from 1 to 600'
    assert_no_close_stop
}

# Keep the existing stop target as docker compose down.
test_stop_still_runs_down() {
    make_case stop-remains-down
    if ! run_shop stop; then cat "$output_file" >&2; exit 1; fi
    if ! grep -Eq '^compose .* down$' "$docker_log"; then
        printf 'stop no longer runs docker compose down.\n' >&2
        cat "$docker_log" >&2
        exit 1
    fi
}

# Run the close-specific checks alone when requested, or the whole suite by default.
run_close_tests() {
    test_close_and_start_after_close
    test_close_rejects_database_exit_137
    test_close_rejects_database_exit_137_again
    test_close_rejects_database_without_clean_exit_state
    test_close_checks_configured_compose_project_name
    test_close_exit_137_with_update_marker_has_one_next_step
    test_close_exit_137_with_update_pending_only_has_start_next_step
    test_close_second_clean_close_is_successful
    test_close_requires_one_database_and_at_most_one_app
    test_close_rechecks_running_paused_and_restarting_states
    test_close_backup_takes_lock_between_retries
    test_close_backup_owner_file_edges
    test_close_app_stop_failure_keeps_database_running
    test_close_waits_for_backup_lock
    test_close_refuses_other_and_incomplete_locks
    test_close_refuses_unfinished_restore_and_rollback
    test_close_keeps_update_marker
    test_close_when_already_closed
    test_close_when_only_one_service_runs
    test_close_rejects_non_integer_wait_settings
    test_stop_still_runs_down
    printf 'shop close command tests passed\n'
}

# Store one request in the fake container cache for a run-request test.
write_shop_request() {
    printf '%s' "$1" > "$state_dir/container-request"
}

# Exercise one-use shutdown requests, lock ownership, and open requests through the shop command.
run_shop_request_tests() {
    local now timestamp progress_file before before_stop after_stop before_shutdown after_shutdown start_line cancel_line case_name request backup_job

    make_case shop-tasks-launcher
    if ! WINDOWS_MODE=1 run_shop shop-tasks; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$event_file" 'SHOP_TASKS'
    assert_not_contains "$event_file" '--remove'
    : > "$event_file"
    if ! WINDOWS_MODE=1 run_shop shop-tasks --remove; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$event_file" 'SHOP_TASKS'
    assert_contains "$event_file" '--remove'
    : > "$event_file"
    if WINDOWS_MODE=1 run_shop shop-tasks --yes; then
        printf 'shop-tasks accepted an argument other than --remove.\n' >&2
        exit 1
    fi
    assert_not_contains "$event_file" 'SHOP_TASKS'
    if run_shop shop-tasks; then
        printf 'shop-tasks accepted a Linux call.\n' >&2
        exit 1
    fi
    assert_not_contains "$event_file" 'SHOP_TASKS'

    make_case shop-request-valid
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir"
    now=$(date +%s)
    write_shop_request $'shutdown '"$now"$'\n'
    if ! WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" CONTAINER_NOW="$now" run_shop run-request; then cat "$output_file" >&2; exit 1; fi
    progress_file="$progress_dir/shop-progress.json"
    assert_contains "$event_file" 'progress_on_stop={"state":"closing"'
    assert_contains "$event_file" 'SHUTDOWN -s -t 60 lock=held command=run-request progress={"state":"closing"'
    assert_contains "$event_file" ' pending='
    assert_contains "$progress_file" '{"state":"closed","time":'
    assert_contains "$event_file" 'SHUTDOWN -s -t 60 lock=held command=run-request'
    [[ $(wc -l < "$data_dir/shop-shutdown-pending") == 1 ]] \
        && [[ $(<"$data_dir/shop-shutdown-pending") =~ ^[0-9]{1,12}$ ]] \
        || { printf 'run-request did not save one Unix timestamp before shutdown.\n' >&2; exit 1; }
    [[ ! -d $data_dir/.shop-command.lock ]] || { printf 'run-request left the shop lock held after shutdown was ordered.\n' >&2; exit 1; }
    [[ ! -e $state_dir/container-request && -z $(compgen -G "$state_dir/container-request.claimed.*") ]] \
        || { printf 'A valid request was not consumed exactly once.\n' >&2; exit 1; }
    [[ $(grep -Fc 'SHUTDOWN -s -t 60' "$event_file") == 1 ]] \
        || { printf 'A valid request did not call shutdown.exe exactly once.\n' >&2; cat "$event_file" >&2; exit 1; }
    before_stop=$(grep -c 'COMPOSE_STOP' "$event_file")
    before_shutdown=$(grep -c '^SHUTDOWN -s -t 60' "$event_file")
    before=$(<"$progress_file")
    if WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" CONTAINER_NOW="$now" run_shop run-request; then
        printf 'A second run-request succeeded without a request file.\n' >&2
        exit 1
    fi
    after_stop=$(grep -c 'COMPOSE_STOP' "$event_file")
    after_shutdown=$(grep -c '^SHUTDOWN -s -t 60' "$event_file")
    [[ $before_stop == "$after_stop" && $before_shutdown == "$after_shutdown" && $(<"$progress_file") == "$before" ]] \
        || { printf 'A second run-request changed progress or repeated close/shutdown.\n' >&2; exit 1; }

    make_case shop-request-age-120
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir"
    now=$(date +%s)
    timestamp=$((now - 120))
    write_shop_request $'shutdown '"$timestamp"$'\n'
    if ! WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" CONTAINER_NOW="$now" run_shop run-request; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$progress_dir/shop-progress.json" '{"state":"closed","time":'

    make_case shop-request-invalid
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir"
    now=$(date +%s)
    for case_name in age-121 age-negative wrong-target shell-text empty two-lines; do
        case $case_name in
            age-121) timestamp=$((now - 121)); request="shutdown $timestamp" ;;
            age-negative) timestamp=$((now + 5)); request="shutdown $timestamp" ;;
            wrong-target) request="update $now" ;;
            shell-text) request='shutdown 1; rm -rf x' ;;
            empty) request='' ;;
            two-lines) request=$'shutdown '"$now"$'\nsecond line' ;;
        esac
        rm -f -- "$progress_dir/shop-progress.json"
        : > "$event_file"
        : > "$docker_log"
        write_shop_request "$request"
        if WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" CONTAINER_NOW="$now" run_shop run-request; then
            printf 'run-request accepted invalid case %s.\n' "$case_name" >&2
            exit 1
        fi
        assert_contains "$progress_dir/shop-progress.json" '{"state":"refused","time":'
        assert_no_close_stop
        assert_not_contains "$event_file" 'SHUTDOWN'
        [[ ! -e $state_dir/container-request ]] || { printf 'Invalid request %s was not consumed.\n' "$case_name" >&2; exit 1; }
    done

    make_case shop-request-none
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir"
    now=$(date +%s)
    printf '{"state":"open","time":%s}\n' "$now" > "$progress_dir/shop-progress.json"
    before=$(<"$progress_dir/shop-progress.json")
    if WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" CONTAINER_NOW="$now" run_shop run-request; then
        printf 'run-request succeeded without a request file.\n' >&2
        exit 1
    fi
    [[ $(<"$progress_dir/shop-progress.json") == "$before" ]] || { printf 'No request changed progress.\n' >&2; exit 1; }
    assert_no_close_stop
    assert_not_contains "$event_file" 'SHUTDOWN'

    make_case shop-request-no-running-app
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir"
    now=$(date +%s)
    write_shop_request "shutdown $now"
    if WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" CONTAINER_NOW="$now" NO_OSPOS_CONTAINER=1 run_shop run-request; then
        printf 'run-request accepted a request without one running app container.\n' >&2
        exit 1
    fi
    [[ -f $state_dir/container-request ]] || { printf 'run-request consumed a request without a running app container.\n' >&2; exit 1; }
    assert_no_close_stop
    assert_not_contains "$event_file" 'SHUTDOWN'

    make_case shop-request-linux-refuses
    now=$(date +%s)
    write_shop_request "shutdown $now"
    mkdir -p -- "$case_root/progress"
    printf '{"state":"open","time":%s}\n' "$now" > "$case_root/progress/shop-progress.json"
    before=$(<"$case_root/progress/shop-progress.json")
    if OSPOS_PROGRESS_DIR="$case_root/progress" run_shop run-request; then
        printf 'run-request accepted a request on Linux.\n' >&2
        exit 1
    fi
    [[ -f $state_dir/container-request && $(<"$case_root/progress/shop-progress.json") == "$before" ]] \
        || { printf 'The Linux run-request refusal changed the request or progress.\n' >&2; exit 1; }
    assert_not_contains "$docker_log" 'exec '
    assert_not_contains "$event_file" 'SHUTDOWN'

    make_case shop-request-close-failed
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir"
    now=$(date +%s)
    write_shop_request "shutdown $now"
    if WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" CONTAINER_NOW="$now" MYSQL_EXIT_CODE=137 run_shop run-request; then
        printf 'run-request accepted a close whose database exited with 137.\n' >&2
        exit 1
    fi
    assert_contains "$progress_dir/shop-progress.json" '{"state":"failed","time":'
    assert_not_contains "$event_file" 'SHUTDOWN'

    make_case shop-request-update-lock
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir" "$data_dir/.shop-command.lock"
    printf 'update\n' > "$data_dir/.shop-command.lock/command"
    now=$(date +%s)
    write_shop_request "shutdown $now"
    if WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" CONTAINER_NOW="$now" run_shop run-request; then
        printf 'run-request accepted a close while update held the shop lock.\n' >&2
        exit 1
    fi
    assert_contains "$progress_dir/shop-progress.json" '{"state":"refused","time":'
    assert_contains "$data_dir/shop-task.log" 'command: update'
    assert_no_close_stop
    assert_not_contains "$event_file" 'SHUTDOWN'

    make_case shop-request-shutdown-failed
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir"
    now=$(date +%s)
    write_shop_request "shutdown $now"
    if WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" CONTAINER_NOW="$now" SHUTDOWN_EXIT_CODE=1 run_shop run-request; then
        printf 'run-request accepted a failed shutdown command.\n' >&2
        exit 1
    fi
    assert_contains "$progress_dir/shop-progress.json" '{"state":"failed","time":'
    [[ $(grep -Fc 'SHUTDOWN -s -t 60' "$event_file") == 1 ]] || { printf 'shutdown failure was not attempted exactly once.\n' >&2; exit 1; }
    [[ ! -e $data_dir/shop-shutdown-pending ]] || { printf 'A failed shutdown left its pending marker.\n' >&2; exit 1; }

    make_case shop-request-open-during-close
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir"
    now=$(date +%s)
    write_shop_request "shutdown $now"
    if ! WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" CONTAINER_NOW="$now" OPEN_DURING_CLOSE=1 run_shop run-request; then
        cat "$output_file" >&2
        exit 1
    fi
    assert_contains "$event_file" 'OPEN_DURING_CLOSE exit=1'
    assert_contains "$progress_dir/shop-progress.json" '{"state":"closed","time":'
    assert_not_contains "$event_file" 'SHUTDOWN -a'
    assert_not_contains "$event_file" 'COMPOSE_UP'
    [[ ! -d $data_dir/.shop-command.lock ]] || { printf 'run-request kept its lock after a close-time open attempt.\n' >&2; exit 1; }

    make_case shop-request-open-at-shutdown
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir"
    now=$(date +%s)
    write_shop_request "shutdown $now"
    if ! WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" CONTAINER_NOW="$now" OPEN_DURING_SHUTDOWN=1 run_shop run-request; then
        cat "$output_file" >&2
        exit 1
    fi
    assert_contains "$event_file" 'SHUTDOWN -s -t 60 lock=held command=run-request'
    assert_contains "$event_file" 'OPEN_DURING_SHUTDOWN exit=1'
    assert_contains "$progress_dir/shop-progress.json" '{"state":"closed","time":'
    assert_not_contains "$event_file" 'SHUTDOWN -a'
    assert_not_contains "$event_file" 'COMPOSE_UP'
    [[ ! -d $data_dir/.shop-command.lock ]] || { printf 'run-request kept its lock after the shutdown command.\n' >&2; exit 1; }

    make_case shop-request-backup-waits
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir" "$data_dir/.shop-command.lock"
    printf 'backup\n' > "$data_dir/.shop-command.lock/command"
    now=$(date +%s)
    write_shop_request "shutdown $now"
    (
        sleep 0.2
        rm -f -- "$data_dir/.shop-command.lock/command"
        rmdir -- "$data_dir/.shop-command.lock"
    ) &
    backup_job=$!
    if ! WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" CONTAINER_NOW="$now" OSPOS_CLOSE_WAIT_SECONDS=2 OSPOS_CLOSE_POLL_SECONDS=1 run_shop run-request; then
        wait "$backup_job" || true
        cat "$output_file" >&2
        cat "$data_dir/shop-task.log" >&2
        exit 1
    fi
    wait "$backup_job"
    assert_contains "$data_dir/shop-task.log" 'Waiting for the running backup to finish.'
    assert_contains "$progress_dir/shop-progress.json" '{"state":"closed","time":'
    [[ ! -d $data_dir/.shop-command.lock ]] || { printf 'run-request left its lock after waiting for backup.\n' >&2; exit 1; }

    make_case shop-request-backup-times-out
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir" "$data_dir/.shop-command.lock"
    printf 'backup\n' > "$data_dir/.shop-command.lock/command"
    now=$(date +%s)
    write_shop_request "shutdown $now"
    if WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" CONTAINER_NOW="$now" OSPOS_CLOSE_WAIT_SECONDS=1 OSPOS_CLOSE_POLL_SECONDS=1 run_shop run-request; then
        printf 'run-request did not refuse a backup lock that reached the wait limit.\n' >&2
        exit 1
    fi
    assert_contains "$progress_dir/shop-progress.json" '{"state":"refused","time":'
    assert_contains "$data_dir/shop-task.log" 'The backup is still running after 1 seconds'
    assert_no_close_stop
    assert_not_contains "$event_file" 'SHUTDOWN'

    for status in 0 92; do
        make_case "shop-open-cancel-$status"
        prepare_windows_client
        data_dir=$windows_client_dir
        progress_dir="$case_root/progress"
        mkdir -p -- "$progress_dir"
        now=$(date +%s)
        printf '%s\n' "$now" > "$data_dir/shop-shutdown-pending"
        if ! WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" SHUTDOWN_EXIT_CODE="$status" run_shop open-request; then
            cat "$output_file" >&2
            exit 1
        fi
        assert_contains "$event_file" 'SHUTDOWN -a'
        assert_contains "$event_file" 'COMPOSE_UP'
        assert_contains "$progress_dir/shop-progress.json" '{"state":"open","time":'
        [[ ! -e $data_dir/shop-shutdown-pending ]] || { printf 'open-request left the pending shutdown marker.\n' >&2; exit 1; }
        cancel_line=$(grep -n '^SHUTDOWN -a' "$event_file" | cut -d: -f1)
        start_line=$(grep -n '^COMPOSE_UP' "$event_file" | cut -d: -f1)
        [[ $cancel_line -lt $start_line ]] || { printf 'open-request started before cancelling shutdown.\n' >&2; exit 1; }
    done

    for status in 91 5; do
        make_case "shop-open-cancel-fails-$status"
        prepare_windows_client
        data_dir=$windows_client_dir
        progress_dir="$case_root/progress"
        mkdir -p -- "$progress_dir"
        now=$(date +%s)
        printf '%s\n' "$now" > "$data_dir/shop-shutdown-pending"
        if WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" SHUTDOWN_EXIT_CODE="$status" run_shop open-request; then
            printf 'open-request accepted shutdown cancellation exit code %s.\n' "$status" >&2
            exit 1
        fi
        assert_contains "$progress_dir/shop-progress.json" '{"state":"failed","time":'
        assert_contains "$event_file" 'SHUTDOWN -a'
        assert_not_contains "$event_file" 'COMPOSE_UP'
        [[ -f $data_dir/shop-shutdown-pending ]] || { printf 'Failed cancellation removed the pending shutdown marker.\n' >&2; exit 1; }
    done

    make_case shop-start-recently-closed
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir"
    now=$(date +%s)
    timestamp=$((now - 10))
    printf '%s\n' "$timestamp" > "$data_dir/shop-shutdown-pending"
    if ! WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" run_shop start; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$event_file" 'SHUTDOWN -a'
    assert_contains "$event_file" 'COMPOSE_UP'
    [[ ! -e $data_dir/shop-shutdown-pending ]] || { printf 'Manual start left a cancelled shutdown marker.\n' >&2; exit 1; }

    make_case shop-start-closed-121-seconds
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir"
    now=$(date +%s)
    timestamp=$((now - 121))
    printf '%s\n' "$timestamp" > "$data_dir/shop-shutdown-pending"
    if ! WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" run_shop start; then cat "$output_file" >&2; exit 1; fi
    assert_not_contains "$event_file" 'SHUTDOWN -a'
    assert_contains "$event_file" 'COMPOSE_UP'
    [[ ! -e $data_dir/shop-shutdown-pending ]] || { printf 'Old pending shutdown was not discarded.\n' >&2; exit 1; }

    make_case shop-start-invalid-pending
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir"
    printf 'not a Unix timestamp\n' > "$data_dir/shop-shutdown-pending"
    if ! WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" run_shop start; then cat "$output_file" >&2; exit 1; fi
    assert_not_contains "$event_file" 'SHUTDOWN -a'
    assert_contains "$event_file" 'COMPOSE_UP'
    [[ ! -e $data_dir/shop-shutdown-pending ]] || { printf 'Invalid pending content was not discarded.\n' >&2; exit 1; }

    make_case shop-start-progress-open
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir"
    now=$(date +%s)
    printf '{"state":"open","time":%s}\n' "$now" > "$progress_dir/shop-progress.json"
    before=$(<"$progress_dir/shop-progress.json")
    if ! WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" run_shop start; then cat "$output_file" >&2; exit 1; fi
    assert_not_contains "$event_file" 'SHUTDOWN -a'
    assert_contains "$event_file" 'COMPOSE_UP'
    [[ $(<"$progress_dir/shop-progress.json") == "$before" ]] || { printf 'Open progress was changed by manual start.\n' >&2; exit 1; }

    make_case shop-start-recent-cancel-fails
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir"
    now=$(date +%s)
    timestamp=$((now - 30))
    printf '%s\n' "$timestamp" > "$data_dir/shop-shutdown-pending"
    if WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" SHUTDOWN_EXIT_CODE=91 run_shop start; then
        printf 'Manual start continued after shutdown cancellation failed.\n' >&2
        exit 1
    fi
    assert_contains "$output_file" 'could not be cancelled'
    assert_not_contains "$event_file" 'COMPOSE_UP'
    [[ -f $data_dir/shop-shutdown-pending ]] || { printf 'Failed manual start removed the pending shutdown marker.\n' >&2; exit 1; }

    make_case shop-open-start-failed
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir"
    now=$(date +%s)
    printf '%s\n' "$now" > "$data_dir/shop-shutdown-pending"
    if WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" APP_UP_FAIL=1 run_shop open-request; then
        printf 'open-request accepted a failed shop start.\n' >&2
        exit 1
    fi
    assert_contains "$progress_dir/shop-progress.json" '{"state":"failed","time":'

    for cancel_status in 0 91; do
        make_case "shop-restore-pending-$cancel_status"
        prepare_windows_client
        data_dir=$windows_client_dir
        progress_dir="$case_root/progress"
        mkdir -p -- "$progress_dir"
        create_backup_archive "$data_dir/backups/ospos-backup-20260924-010001.tar.gz" "$data_dir/db-state.txt"
        now=$(date +%s)
        timestamp=$((now - 10))
        printf '%s\n' "$timestamp" > "$data_dir/shop-shutdown-pending"
        if (( cancel_status == 0 )); then
            if ! WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" run_shop restore ARCHIVE=ospos-backup-20260924-010001.tar.gz --yes; then
                cat "$output_file" >&2
                exit 1
            fi
            cancel_line=$(grep -n '^SHUTDOWN -a' "$event_file" | cut -d: -f1)
            start_line=$(grep -n '^COMPOSE_STOP' "$event_file" | cut -d: -f1)
            [[ -n $cancel_line && -n $start_line && $cancel_line -lt $start_line ]] \
                || { printf 'restore did work before cancelling its pending shutdown.\n' >&2; cat "$event_file" >&2; exit 1; }
            [[ ! -e $data_dir/shop-shutdown-pending ]] || { printf 'restore left a cancelled shutdown marker.\n' >&2; exit 1; }
        else
            if WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" SHUTDOWN_EXIT_CODE=91 run_shop restore ARCHIVE=ospos-backup-20260924-010001.tar.gz --yes; then
                printf 'restore continued when shutdown cancellation failed.\n' >&2
                exit 1
            fi
            assert_contains "$event_file" 'SHUTDOWN -a'
            assert_not_contains "$event_file" 'COMPOSE_STOP'
            assert_not_contains "$event_file" 'COMPOSE_UP'
            assert_not_contains "$event_file" 'RESTORE'
            assert_not_contains "$docker_log" 'up -d --pull never mysql'
            [[ -f $data_dir/shop-shutdown-pending ]] || { printf 'Failed restore cancellation removed the pending marker.\n' >&2; exit 1; }
        fi
    done

    make_case shop-request-progress-unwritable
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir"
    chmod 500 "$progress_dir"
    now=$(date +%s)
    write_shop_request "shutdown $now"
    if ! WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" CONTAINER_NOW="$now" run_shop run-request; then cat "$output_file" >&2; exit 1; fi
    assert_contains "$output_file" 'Warning: could not write the shop progress file.'
    assert_contains "$event_file" 'SHUTDOWN -s -t 60'
    [[ -f $data_dir/shop-shutdown-pending ]] || { printf 'A progress write failure prevented the shutdown marker.\n' >&2; exit 1; }
    timestamp=$(($(<"$data_dir/shop-shutdown-pending") - 10))
    printf '%s\n' "$timestamp" > "$data_dir/shop-shutdown-pending"
    if ! WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" run_shop start; then cat "$output_file" >&2; exit 1; fi
    cancel_line=$(grep -n '^SHUTDOWN -a' "$event_file" | cut -d: -f1)
    start_line=$(grep -n '^COMPOSE_UP' "$event_file" | cut -d: -f1)
    [[ -n $cancel_line && -n $start_line && $cancel_line -lt $start_line ]] \
        || { printf 'Manual start did not cancel shutdown before Compose up after a progress write failure.\n' >&2; cat "$event_file" >&2; exit 1; }
    [[ ! -e $data_dir/shop-shutdown-pending ]] || { printf 'Manual start left the cancelled pending marker.\n' >&2; exit 1; }
    chmod 700 "$progress_dir"

    make_case shop-request-pending-unwritable
    prepare_windows_client
    data_dir=$windows_client_dir
    progress_dir="$case_root/progress"
    mkdir -p -- "$progress_dir" "$data_dir/shop-shutdown-pending"
    now=$(date +%s)
    write_shop_request "shutdown $now"
    if WINDOWS_MODE=1 OSPOS_PROGRESS_DIR="$progress_dir" CONTAINER_NOW="$now" run_shop run-request; then
        printf 'run-request ordered shutdown without writing its pending marker.\n' >&2
        exit 1
    fi
    assert_contains "$progress_dir/shop-progress.json" '{"state":"failed","time":'
    assert_not_contains "$event_file" 'SHUTDOWN -s -t 60'
    printf 'shop shutdown request tests passed\n'
}

run_all_tests() {
    run_close_tests
    run_shop_request_tests
    test_default_branch_remains_develop
    test_mislmani_ordinary_update
    test_develop_to_mislmani_from_develop_checkout
    test_develop_to_mislmani_from_target_checkout
    test_mislmani_to_develop_after_merge_keeps_shop_data
    test_mislmani_to_develop_refuses_before_merge
    test_branch_switch_refuses_stale_image
    test_unsafe_branch_names_are_refused_without_changes
    test_unpublished_branch_image_is_refused
    test_first_install_with_branch_setting
    test_hand_edited_branch_setting_is_refused
    test_branch_typo_does_not_block_recovery_or_backup_commands
    test_legacy_rollback_record_defaults_to_develop
    test_changed_branch_setting_during_pending_update_is_refused
    test_mislmani_failed_updates_rollback_and_retry
    test_failed_rollback_advises_mislmani_branch
    test_failed_switch_rollback_resets_develop_record
    test_mislmani_pull_failure_retries_on_mislmani
    test_mislmani_rollback_without_container_uses_its_image
    test_update_refuses_detached_checkout
    test_setting_edited_during_update_keeps_target
    test_backup_ignores_damaged_rollback_record
    test_rollback_after_finished_switch_returns_to_source_branch
    test_first_switch_rolls_back_to_old_shop_script
    test_workflow_tags_follow_the_pushed_branch
    test_rollback_restores_before_checkout
    test_rollback_retry_keeps_recorded_source_values
    test_rollback_retries_after_checkout_failure
    test_rollback_recovers_from_pre_fix_saved_code
    test_status_advises_switch_from_detached_saved_commit
    test_rollback_recovers_update_pending
    test_update_after_rollback_saves_fresh_point
    test_update_backup_follows_image_pull
    test_pull_failure_blocks_start_and_retries
    test_backup_failure_blocks_start_and_retries
    test_interruption_after_pull_blocks_start_and_retries
    test_code_pull_failure_blocks_start_and_retries
    test_second_rollback_is_refused
    test_damaged_rollback_archive_is_checked_first
    test_restore_validates_archive_before_stopping
    test_restore_refuses_archive_for_another_database
    test_restore_does_not_clear_unfinished_rollback
    test_rollback_rejects_archive_without_backup_entries
    test_legacy_rollback_rejects_bad_manifest_checksum
    test_rollback_rejects_non_directory_uploads_entry
    test_rollback_rejects_dangling_upload_hardlink
    test_legacy_rollback_record_gets_checksum
    test_legacy_checksum_waits_for_rollback_validation
    test_rollback_rejects_empty_checksum_field
    test_archive_tools_are_checked_before_update_and_rollback
    test_update_and_rollback_refuse_untracked_files
    test_update_allows_ignored_untracked_files
    test_rollback_records_source_version
    test_update_blocks_rolled_back_image_digest
    test_update_retry_clears_marker_after_broken_image_guard
    test_missing_update_source_image_requires_manual_recovery_and_rollback
    test_update_with_missing_rollback_digest_uses_image_id_guard
    test_update_requires_typed_unknown_image_confirmation
    test_restore_failure_hints_match_restore_phase
    test_restore_advice_during_active_rollback
    test_restore_marker_blocks_start_and_update_until_success
    test_interrupted_restore_leaves_marker
    test_restore_launcher_preserves_database_phase_status
    test_direct_restore_lock_marker_and_default_directory
    test_direct_restore_refuses_update_and_rollback_recovery
    test_backup_refuses_partial_database_state
    test_container_restore_reports_both_failure_phases
    test_windows_client_path_ignores_environment
    test_windows_archive_validation_uses_local_tar_paths
    test_shared_lock_blocks_parallel_commands
    test_scheduled_backup_launcher_skips
    test_recovery_advice_commands_are_allowed
    test_concurrent_first_installs_share_the_lock
    test_locked_first_install_setup_accepts_lock_folder
    test_windows_secrets_folder_check
    test_windows_install_protects_existing_client
    test_backup_copy_folder_check
    test_windows_backup_copy_folder_check
    test_backup_copy_reporting
    test_windows_backup_copy_warning
    test_restart_policy_and_docker_autostart_check
    test_status_backup_task
    test_backups_lists_retention_reasons
    test_status_last_backup_and_last_run
    test_status_and_check_warn_stale_backup
    test_linux_status_has_no_backup_task_row
    test_restore_counts_and_elapsed_time
    test_network_default_and_switch
    test_invalid_network_settings_do_not_block_recovery
    test_network_certificate_required_for_start
    test_network_update_and_rollback_old_compose
    test_network_rollback_keeps_https
    test_certificate_generator_with_host_openssl
    test_certificate_old_name_is_renewed
    test_handover_reset_refusals_before_backup
    test_handover_reset_backup_failure_and_wrong_phrase
    test_handover_reset_success_order
    test_handover_reset_failure_and_late_cart
    test_windows_handover_reset
    test_correct_delivery_vat_show_and_apply_order
    test_correct_delivery_vat_refusals_and_old_image
    test_correct_delivery_vat_backup_failure
    test_windows_correct_delivery_vat
    printf 'shop command tests passed\n'
}

case ${SHOP_COMMAND_TEST_FILTER:-} in
    close) run_close_tests ;;
    shop-request) run_shop_request_tests ;;
    '') run_all_tests ;;
    *) printf 'Unknown SHOP_COMMAND_TEST_FILTER: %s\n' "$SHOP_COMMAND_TEST_FILTER" >&2; exit 2 ;;
esac
