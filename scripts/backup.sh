#!/usr/bin/env bash
set -euo pipefail

umask 077

script_dir=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
repo_root=$(dirname -- "$script_dir")
source "$repo_root/scripts/container/backup-retention.sh"
project_name=${COMPOSE_PROJECT_NAME:-$(basename -- "$repo_root")}
network=${OSPOS_DOCKER_NETWORK:-${project_name}_app_net}
db_host=${OSPOS_DB_HOST:-mysql}
data_dir=${OSPOS_DATA_DIR:-}
destination_arg=''
uploads_arg=''
env_arg=''
config_arg=''
config_value=''
config_destination=''
config_destination_name=''
config_matches=0
configured_legacy_keep=1
configured_keep_hourly=24
configured_keep_daily=7
configured_keep_weekly=4
configured_keep_monthly=6
configured_manual_days=30
configured_first_hour=8
configured_last_hour=23
configured_copy_to=''
copy_directory=''
destination=''
log_file=''
launcher_failure_logged=0
destination_option_set=0
uploads_option_set=0
env_option_set=0
backup_lock_dir=''
backup_lock_acquired=0
scheduled=0
kind_arg=''
wait_for_docker=0
rollback_protect=''

# Stop with a readable launcher error.
fail() {
    if [[ -n $log_file ]] && (( launcher_failure_logged == 0 )); then
        append_failure_log "$1"
    fi
    printf 'Error: %s\n' "$1" >&2
    exit 1
}

# Lock a client backup against shop commands and log any held-lock failure.
acquire_backup_lock() {
    [[ -z $data_dir || ${OSPOS_SHOP_LOCK_HELD:-0} == 1 ]] && return 0
    backup_lock_dir="$data_dir/.shop-command.lock"
    if ! mkdir -- "$backup_lock_dir" 2>/dev/null; then
        if (( scheduled == 1 )); then append_skipped_log shop_lock_held; exit 0; fi
        local owner_pid=unknown owner_host=unknown owner_command=unknown started_epoch='' age=unknown now_epoch
        [[ ! -r $backup_lock_dir/pid ]] || owner_pid=$(<"$backup_lock_dir/pid")
        [[ ! -r $backup_lock_dir/host ]] || owner_host=$(<"$backup_lock_dir/host")
        [[ ! -r $backup_lock_dir/command ]] || owner_command=$(<"$backup_lock_dir/command")
        if [[ -r $backup_lock_dir/started_epoch ]]; then
            started_epoch=$(<"$backup_lock_dir/started_epoch")
            if [[ $started_epoch =~ ^[0-9]+$ ]]; then
                now_epoch=$(date +%s)
                age=$((now_epoch - started_epoch))
                (( age >= 0 )) || age=0
                age="${age}s"
            fi
        fi
        append_failure_log "Shop_lock_held_age_${age}_pid_${owner_pid}_host_${owner_host}_command_${owner_command}_clear_stale_lock_with_shop_unlock"
        printf 'Error: Another shop command or backup is running (age: %s, pid: %s, host: %s, command: %s). Check ./shop status, then run ./shop unlock only if the owner process is gone.\n' \
            "$age" "$owner_pid" "$owner_host" "$owner_command" >&2
        exit 1
    fi
    backup_lock_acquired=1
    trap release_backup_lock EXIT
    printf '%s\n' "$$" > "$backup_lock_dir/pid" || fail 'Could not write the shop lock file.'
    printf '%s\n' "$(hostname 2>/dev/null || uname -n)" > "$backup_lock_dir/host" || fail 'Could not write the shop lock owner.'
    printf '%s\n' backup > "$backup_lock_dir/command" || fail 'Could not write the shop lock command.'
    printf '%s\n' "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" > "$backup_lock_dir/started" || fail 'Could not write the shop lock start time.'
    printf '%s\n' "$(date +%s)" > "$backup_lock_dir/started_epoch" || fail 'Could not write the shop lock age.'
}

# Remove a standalone backup's client-data lock when the process exits.
release_backup_lock() {
    (( backup_lock_acquired == 1 )) || return 0
    rm -f -- "$backup_lock_dir/pid" "$backup_lock_dir/host" "$backup_lock_dir/command" \
        "$backup_lock_dir/started" "$backup_lock_dir/started_epoch"
    rmdir -- "$backup_lock_dir" 2>/dev/null || true
    backup_lock_acquired=0
}

# Refuse backups while a restore or rollback may have left the database partial.
refuse_partial_database_backup() {
    [[ -z $data_dir || ! -e $data_dir/restore.unfinished ]] \
        || fail 'A restore is unfinished; backup and retention were not run because the database may be partial.'
    [[ -z $data_dir || ! -e $data_dir/rollback.unfinished ]] \
        || fail 'A rollback is unfinished; backup and retention were not run because the database may be partial.'
}

# Read one client setting without executing the config file.
read_config_value() {
    local key=$1 required=$2
    local line raw pattern

    config_value=''
    config_matches=0
    pattern="^[[:space:]]*${key//./\\.}[[:space:]]*=[[:space:]]*(.*)$"
    while IFS= read -r line || [[ -n "$line" ]]; do
        if [[ $line =~ $pattern ]]; then
            config_matches=$((config_matches + 1))
            raw=${BASH_REMATCH[1]}
            raw="${raw#"${raw%%[![:space:]]*}"}"
            raw="${raw%"${raw##*[![:space:]]}"}"

            if [[ ${raw:0:1} == "'" ]]; then
                [[ ${#raw} -ge 2 && ${raw: -1} == "'" ]] || fail "Invalid $key in $config_arg."
                config_value=${raw:1:${#raw}-2}
            elif [[ ${raw:0:1} == '"' ]]; then
                [[ ${#raw} -ge 2 && ${raw: -1} == '"' ]] || fail "Invalid $key in $config_arg."
                config_value=${raw:1:${#raw}-2}
            else
                raw=${raw%%#*}
                raw="${raw#"${raw%%[![:space:]]*}"}"
                raw="${raw%"${raw##*[![:space:]]}"}"
                config_value=$raw
            fi
        fi
    done < "$config_arg"

    (( config_matches <= 1 )) || fail "The config file contains more than one value for $key."
    if [[ $required == required && $config_matches != 1 ]]; then
        fail "The config file must contain one value for $key."
    fi
}

# Read and validate the client backup destination.
read_client_backup_destination() {
    read_config_value OSPOS_BACKUP_DESTINATION required
    [[ -n $config_value ]] || fail 'OSPOS_BACKUP_DESTINATION must not be empty.'
    [[ $config_value != /* ]] || fail 'OSPOS_BACKUP_DESTINATION must be relative to the client directory.'
    case $config_value in
        .|..|*../*|*/..|*'/..'*)
            fail 'OSPOS_BACKUP_DESTINATION contains an unsafe path.'
            ;;
    esac
    config_destination_name=$config_value
    config_destination="$data_dir/$config_value"
}

# Read and validate client retention and copy settings after choosing the log path.
read_client_backup_options() {
    read_config_value OSPOS_BACKUP_KEEP optional
    if (( config_matches == 1 )); then
        [[ $config_value =~ ^[0-9]+$ ]] || fail 'OSPOS_BACKUP_KEEP must be a non-negative integer.'
        configured_legacy_keep=$config_value
    fi

    read_config_value OSPOS_BACKUP_KEEP_HOURLY optional
    if (( config_matches == 1 )); then [[ $config_value =~ ^[0-9]+$ ]] || fail 'OSPOS_BACKUP_KEEP_HOURLY must be a non-negative integer.'; configured_keep_hourly=$config_value; fi
    read_config_value OSPOS_BACKUP_KEEP_DAILY optional
    if (( config_matches == 1 )); then [[ $config_value =~ ^[0-9]+$ ]] || fail 'OSPOS_BACKUP_KEEP_DAILY must be a non-negative integer.'; configured_keep_daily=$config_value; fi
    read_config_value OSPOS_BACKUP_KEEP_WEEKLY optional
    if (( config_matches == 1 )); then [[ $config_value =~ ^[0-9]+$ ]] || fail 'OSPOS_BACKUP_KEEP_WEEKLY must be a non-negative integer.'; configured_keep_weekly=$config_value; fi
    read_config_value OSPOS_BACKUP_KEEP_MONTHLY optional
    if (( config_matches == 1 )); then [[ $config_value =~ ^[0-9]+$ ]] || fail 'OSPOS_BACKUP_KEEP_MONTHLY must be a non-negative integer.'; configured_keep_monthly=$config_value; fi
    read_config_value OSPOS_BACKUP_KEEP_MANUAL_DAYS optional
    if (( config_matches == 1 )); then [[ $config_value =~ ^[0-9]+$ ]] || fail 'OSPOS_BACKUP_KEEP_MANUAL_DAYS must be a non-negative integer.'; configured_manual_days=$config_value; fi
    read_config_value OSPOS_BACKUP_FIRST_HOUR optional
    if (( config_matches == 1 )); then [[ $config_value =~ ^([0-9]|1[0-9]|2[0-3])$ ]] || fail 'OSPOS_BACKUP_FIRST_HOUR must be a number from 0 to 23.'; configured_first_hour=$((10#$config_value)); fi
    read_config_value OSPOS_BACKUP_LAST_HOUR optional
    if (( config_matches == 1 )); then [[ $config_value =~ ^([0-9]|1[0-9]|2[0-3])$ ]] || fail 'OSPOS_BACKUP_LAST_HOUR must be a number from 0 to 23.'; configured_last_hour=$((10#$config_value)); fi

    read_config_value OSPOS_BACKUP_COPY_TO optional
    if (( config_matches == 1 )); then
        configured_copy_to=$config_value
        if [[ -n $configured_copy_to && $configured_copy_to != /* ]]; then
            fail 'OSPOS_BACKUP_COPY_TO must be an absolute Linux path.'
        fi
    fi
}

# Append a skipped scheduled run without checking Docker or taking the shop lock.
append_skipped_log() {
    local reason=$1 timestamp
    timestamp=$(date -u '+%Y-%m-%dT%H:%M:%SZ')
    printf '%s result=skipped archive=- size=- deleted=0 copy=- copy_deleted=0 message=%s\n' \
        "$timestamp" "$reason" >> "$log_file" 2>/dev/null || true
}

# Read the rollback archive name that retention must protect; a damaged record pauses all deletion instead of failing the backup.
read_rollback_protection() {
    local rollback_file="$data_dir/rollback.conf" previous_config=$config_arg
    [[ -e $rollback_file ]] || return 0
    config_arg=$rollback_file
    if [[ -f $rollback_file && -r $rollback_file ]] && (log_file=''; read_config_value ROLLBACK_ARCHIVE required) >/dev/null 2>&1; then
        read_config_value ROLLBACK_ARCHIVE required
        rollback_protect=$config_value
    fi
    config_arg=$previous_config
    if [[ ! $rollback_protect =~ ^ospos-backup-[0-9]{8}-[0-9]{6}\.tar\.gz$ ]]; then
        rollback_protect=''
        configured_legacy_keep=0
        printf 'Warning: the rollback record could not be read, so no old backup is deleted this time.\n' >&2
    fi
}

# Wait for Docker only after scheduled runs pass their opening-hours and lock checks.
wait_for_docker() {
    local elapsed=0 pause_seconds
    while true; do
        if docker info >/dev/null 2>&1; then return 0; fi
        (( elapsed >= wait_for_docker )) && return 1
        pause_seconds=10
        (( wait_for_docker - elapsed < pause_seconds )) && pause_seconds=$((wait_for_docker - elapsed))
        sleep "$pause_seconds"
        elapsed=$((elapsed + pause_seconds))
    done
}

# Append one host-side launcher failure line to the selected backup log.
append_failure_log() {
    local reason=$1 timestamp
    (( launcher_failure_logged == 0 )) || return 0
    launcher_failure_logged=1
    reason=$(printf '%s' "$reason" | tr -cs '[:alnum:]_.:-' '_')
    timestamp=$(date -u '+%Y-%m-%dT%H:%M:%SZ')
    printf '%s result=failed archive=- size=- deleted=0 copy=- copy_deleted=0 message=%s\n' \
        "$timestamp" "$reason" >> "$log_file" 2>/dev/null || true
}

while (( $# > 0 )); do
    case $1 in
        --help|-h)
            exec docker run --rm \
                --user "$(id -u):$(id -g)" \
                --network "$network" \
                --mount "type=bind,source=$repo_root,target=/work,readonly" \
                --entrypoint bash mariadb:10.5 \
                /work/scripts/container/backup.sh --help --db-host "$db_host"
            ;;
        --destination)
            (( $# >= 2 )) || fail '--destination needs a directory.'
            (( destination_option_set == 0 )) || fail '--destination was given more than once.'
            destination_arg=$2
            destination_option_set=1
            shift 2
            ;;
        --uploads)
            (( $# >= 2 )) || fail '--uploads needs a directory.'
            (( uploads_option_set == 0 )) || fail '--uploads was given more than once.'
            uploads_arg=$2
            uploads_option_set=1
            shift 2
            ;;
        --env)
            (( $# >= 2 )) || fail '--env needs a file path.'
            (( env_option_set == 0 )) || fail '--env was given more than once.'
            env_arg=$2
            env_option_set=1
            shift 2
            ;;
        --kind)
            (( $# >= 2 )) || fail '--kind needs manual, update, or handover.'
            [[ -z $kind_arg ]] || fail '--kind was given more than once.'
            [[ $2 == manual || $2 == update || $2 == handover ]] || fail '--kind needs manual, update, or handover.'
            kind_arg=$2
            shift 2
            ;;
        --scheduled)
            (( scheduled == 0 )) || fail '--scheduled was given more than once.'
            scheduled=1
            shift
            ;;
        --wait-for-docker)
            (( $# >= 2 )) || fail '--wait-for-docker needs a non-negative number of seconds.'
            [[ $2 =~ ^[0-9]+$ ]] || fail '--wait-for-docker needs a non-negative number of seconds.'
            wait_for_docker=$2
            shift 2
            ;;
        *)
            fail "Unknown option: $1"
            ;;
    esac
done

if [[ -n $data_dir ]]; then
    [[ -d $data_dir ]] || fail "Client data directory does not exist: $data_dir"
    data_dir=$(CDPATH='' cd -- "$data_dir" && pwd -P) || fail "Cannot use client data directory: $data_dir"
    [[ -n $uploads_arg ]] || uploads_arg="$data_dir/uploads"
    [[ -n $env_arg ]] || env_arg="$data_dir/secrets/app.env"
    config_arg="$data_dir/ospos.conf"
else
    [[ -n $destination_arg ]] || fail '--destination is required unless OSPOS_DATA_DIR is set.'
    [[ -n $uploads_arg ]] || uploads_arg="$repo_root/public/uploads"
    [[ -n $env_arg ]] || env_arg="$repo_root/.env"
fi
if [[ -z $destination_arg && -z $data_dir ]]; then
    fail '--destination is required unless OSPOS_DATA_DIR is set.'
fi
if [[ -n $data_dir ]]; then
    # Until ospos.conf is read, log config errors to the default client backups folder when it exists.
    [[ -d $data_dir/backups ]] && log_file="$data_dir/backups/backup.log"
    [[ -f $config_arg ]] || fail "Config file does not exist: $config_arg"
    [[ -r $config_arg ]] || fail "Config file is not readable: $config_arg"
    read_client_backup_destination
    [[ -d $config_destination ]] || fail "Configured backup destination does not exist: $config_destination"
    config_destination=$(CDPATH='' cd -- "$config_destination" && pwd -P) \
        || fail "Cannot use configured backup destination: $config_destination"
    destination=$config_destination
else
    [[ -d $destination_arg ]] || fail "Destination directory does not exist: $destination_arg"
    destination=$(CDPATH='' cd -- "$destination_arg" && pwd -P) \
        || fail "Cannot use destination directory: $destination_arg"
fi
if [[ -n $data_dir ]]; then
    log_file="$config_destination/backup.log"
else
    log_file="$destination/backup.log"
fi
if [[ -n $data_dir ]]; then
    read_client_backup_options
    read_rollback_protection
fi

if (( scheduled == 1 )); then
    now_epoch=${OSPOS_BACKUP_NOW_EPOCH:-$(date +%s)}
    [[ $now_epoch =~ ^[0-9]+$ ]] || fail 'OSPOS_BACKUP_NOW_EPOCH must be a non-negative epoch value.'
    backup_retention_local_parts "$now_epoch"
    if ! backup_retention_hour_is_open "$br_hour" "$configured_first_hour" "$configured_last_hour"; then
        append_skipped_log outside_opening_hours
        exit 0
    fi
    if [[ ${OSPOS_SHOP_LOCK_HELD:-0} == 1 || ( -n $data_dir && -d $data_dir/.shop-command.lock ) ]]; then
        append_skipped_log shop_lock_held
        exit 0
    fi
fi
if [[ $uploads_arg != /* ]]; then
    uploads_arg="$repo_root/$uploads_arg"
fi
[[ -d $uploads_arg ]] || fail "Uploads directory does not exist: $uploads_arg"
[[ -f $env_arg ]] || fail "Environment file does not exist: $env_arg"
[[ -r $env_arg ]] || fail "Environment file is not readable: $env_arg"
if [[ -n $destination_arg ]]; then
    [[ -d $destination_arg ]] || fail "Destination directory does not exist: $destination_arg"
    destination=$(CDPATH='' cd -- "$destination_arg" && pwd -P) \
        || fail "Cannot use destination directory: $destination_arg"
fi
uploads_parent=$(CDPATH='' cd -- "$(dirname -- "$uploads_arg")" && pwd -P) \
    || fail "Cannot use uploads directory: $uploads_arg"
uploads_name=$(basename -- "$uploads_arg")
docker_args=(
    run --rm
    --user "$(id -u):$(id -g)"
    --network "$network"
    --mount "type=bind,source=$repo_root,target=/work,readonly"
    --mount "type=bind,source=$uploads_parent,target=/uploads-parent,readonly"
    --mount "type=bind,source=$env_arg,target=/client.env,readonly"
)
if (( scheduled == 1 )); then docker_args+=(--cpu-shares 256); fi

if [[ -n $destination_arg ]]; then
    docker_args+=(--mount "type=bind,source=$destination,target=/destination")
    if [[ -n $data_dir ]]; then
        docker_args+=(--mount "type=bind,source=$config_destination,target=/log-destination")
    fi
fi
if [[ -n $data_dir && -z $destination_arg ]]; then
    docker_args+=(
        --mount "type=bind,source=$config_arg,target=/client/ospos.conf,readonly"
        --mount "type=bind,source=$config_destination,target=/client/$config_destination_name"
    )
fi
if [[ -n $data_dir && -n $configured_copy_to && -d $configured_copy_to ]]; then
    copy_directory=$(CDPATH='' cd -- "$configured_copy_to" && pwd -P) \
        || fail "Cannot use copy directory: $configured_copy_to"
    docker_args+=(--mount "type=bind,source=$copy_directory,target=/copy")
fi

docker_args+=(
    --entrypoint bash
    mariadb:10.5
    /work/scripts/container/backup.sh
)
if [[ -n $destination_arg ]]; then
    docker_args+=(--destination /destination)
    if [[ -n $data_dir ]]; then
        docker_args+=(--log /log-destination/backup.log)
    fi
else
    docker_args+=(--config /client/ospos.conf)
fi
docker_args+=(
    --uploads "/uploads-parent/$uploads_name"
    --env /client.env
    --db-host "$db_host"
)
if [[ -n $data_dir ]]; then
    docker_args+=(--keep-hourly "$configured_keep_hourly" --keep-daily "$configured_keep_daily"
        --keep-weekly "$configured_keep_weekly" --keep-monthly "$configured_keep_monthly"
        --manual-days "$configured_manual_days" --legacy-keep "$configured_legacy_keep"
        --first-hour "$configured_first_hour" --last-hour "$configured_last_hour")
fi
if [[ -n $kind_arg ]]; then docker_args+=(--kind "$kind_arg"); fi
if [[ -n $rollback_protect ]]; then docker_args+=(--protect "$rollback_protect"); fi
if [[ -n $data_dir ]]; then
    if [[ -n $configured_copy_to ]]; then
        if [[ -n $copy_directory ]]; then
            docker_args+=(--copy-to /copy)
        else
            docker_args+=(--copy-missing "$configured_copy_to")
        fi
    fi
fi

acquire_backup_lock
refuse_partial_database_backup

if ! wait_for_docker; then
    append_failure_log Docker_is_not_running
    fail 'Docker is not running or cannot be reached.'
fi

# Rewrite the container mount path in streamed success output while preserving the Docker status.
if docker "${docker_args[@]}" | while IFS= read -r line || [[ -n $line ]]; do
    case $line in
        /destination/*)
            printf '%s/%s\n' "${destination%/}" "${line#/destination/}"
            ;;
        /copy/*)
            printf '%s/%s\n' "${copy_directory%/}" "${line#/copy/}"
            ;;
        /client/*)
            printf '%s/%s\n' "${data_dir%/}" "${line#/client/}"
            ;;
        *)
            printf '%s\n' "$line"
            ;;
    esac
done; then
    docker_status=${PIPESTATUS[0]}
else
    docker_status=${PIPESTATUS[0]}
fi
if (( docker_status != 0 )); then
    if (( docker_status != 1 )); then
        append_failure_log "Backup_container_failed_exit_$docker_status"
    fi
fi
exit "$docker_status"
