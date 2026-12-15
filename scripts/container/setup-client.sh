#!/usr/bin/env bash
set -euo pipefail

umask 077

platform=''
data_dir=''
host_data_dir=''
prepared_directory=0
locked_directory=0
client_entry=''
client_entries=()

# Print the setup command help.
show_help() {
    cat <<'HELP'
Usage: scripts/container/setup-client.sh --data-directory <path> --host-data-directory <path> --platform <linux|windows> [--prepared-directory] [--locked-directory]

Create one client configuration directory.

The target directory must not already exist in normal mode. Database files are
not created here; the client Compose override keeps them in a Docker named volume.

Windows callers must prepare the target and its secrets directory before using
--prepared-directory, including any host filesystem and ACL protection.

Shop callers may use --locked-directory when the target contains only the active shop command lock.
HELP
}

# Stop with a readable setup error.
fail() {
    printf 'Error: %s\n' "$1" >&2
    exit 1
}

# Generate a hexadecimal secret inside the setup container.
generate_secret() {
    od -An -N32 -tx1 /dev/urandom | tr -d ' \n'
}

# Parse command-line options and reject missing, duplicate, or unknown values.
parse_args() {
    local option
    while (( $# > 0 )); do
        option=$1
        case $option in
            --help|-h)
                show_help
                exit 0
                ;;
            --data-directory)
                (( $# >= 2 )) || fail '--data-directory needs a directory.'
                [[ -z $data_dir ]] || fail '--data-directory was given more than once.'
                data_dir=$2
                shift 2
                ;;
            --host-data-directory)
                (( $# >= 2 )) || fail '--host-data-directory needs a directory.'
                [[ -z $host_data_dir ]] || fail '--host-data-directory was given more than once.'
                host_data_dir=$2
                shift 2
                ;;
            --platform)
                (( $# >= 2 )) || fail '--platform needs linux or windows.'
                [[ -z $platform ]] || fail '--platform was given more than once.'
                platform=$2
                shift 2
                ;;
            --prepared-directory)
                (( prepared_directory == 0 )) || fail '--prepared-directory was given more than once.'
                prepared_directory=1
                shift
                ;;
            --locked-directory)
                (( locked_directory == 0 )) || fail '--locked-directory was given more than once.'
                locked_directory=1
                shift
                ;;
            *)
                fail "Unknown option: $option"
                ;;
        esac
    done

    [[ -n $data_dir ]] || fail '--data-directory is required.'
    [[ -n $host_data_dir ]] || fail '--host-data-directory is required.'
    [[ $platform == linux || $platform == windows ]] || fail '--platform must be linux or windows.'
    if [[ $platform == windows && $prepared_directory -eq 0 ]]; then
        fail '--prepared-directory is required for Windows setup.'
    fi
    if [[ $locked_directory == 1 && $platform == windows && $prepared_directory -eq 0 ]]; then
        fail 'Windows locked-directory setup requires --prepared-directory.'
    fi
}

# Print the generated layout without printing any secret values.
print_layout() {
    printf 'Created client configuration directory: %s\n' "$host_data_dir"
    printf 'Created: %s\n' "$host_data_dir/ospos.conf"
    printf 'Created: %s\n' "$host_data_dir/secrets/app.env"
    printf 'Created: %s\n' "$host_data_dir/secrets/mysql.env"
    printf 'Created: %s\n' "$host_data_dir/secrets/db.env"
    printf 'Created: %s\n' "$host_data_dir/uploads"
    printf 'Created: %s\n' "$host_data_dir/uploads/item_pics"
    printf 'Created: %s\n' "$host_data_dir/backups"
    if [[ $platform == linux ]]; then
        printf 'Protected secrets: secrets directory mode 700 (app.env mode 644, mysql.env mode 600, db.env mode 600)\n'
    else
        printf 'Windows secret protection: the host launcher prepared the secrets directory before writing.\n'
    fi
    printf 'Database storage: Docker named volume only\n'
}

parse_args "$@"

if (( locked_directory == 1 )); then
    [[ -d $data_dir && ! -L $data_dir ]] || fail "Locked client directory is not available: $host_data_dir"
    [[ -d $data_dir/.shop-command.lock && ! -L $data_dir/.shop-command.lock && -f $data_dir/.shop-command.lock/pid ]] \
        || fail 'The shop command lock is missing from the client directory.'
    shopt -s dotglob nullglob
    client_entries=("$data_dir"/*)
    shopt -u dotglob nullglob
    for client_entry in "${client_entries[@]}"; do
        [[ $client_entry == "$data_dir/.shop-command.lock" ]] && continue
        if (( prepared_directory == 1 )) && [[ $client_entry == "$data_dir/secrets" ]]; then continue; fi
        fail "Refusing to set up a client directory with unexpected files: $host_data_dir"
    done
    (( ${#client_entries[@]} == 1 + prepared_directory )) || fail "Refusing to set up a client directory with unexpected files: $host_data_dir"
    if (( prepared_directory == 1 )); then
        [[ -d $data_dir/secrets && ! -L $data_dir/secrets ]] || fail "Prepared secrets directory is not available: $host_data_dir/secrets"
    elif [[ $platform == linux ]]; then
        mkdir -m 700 -- "$data_dir/secrets"
    fi
    [[ ! -e $data_dir/secrets/app.env && ! -L $data_dir/secrets/app.env ]] || fail "Prepared secrets directory already contains app.env: $host_data_dir/secrets"
    [[ ! -e $data_dir/secrets/mysql.env && ! -L $data_dir/secrets/mysql.env ]] || fail "Prepared secrets directory already contains mysql.env: $host_data_dir/secrets"
    [[ ! -e $data_dir/secrets/db.env && ! -L $data_dir/secrets/db.env ]] || fail "Prepared secrets directory already contains db.env: $host_data_dir/secrets"
elif (( prepared_directory == 1 )); then
    [[ -d $data_dir && ! -L $data_dir ]] || fail "Prepared client directory is not available: $host_data_dir"
    [[ -d $data_dir/secrets && ! -L $data_dir/secrets ]] || fail "Prepared secrets directory is not available: $host_data_dir/secrets"
    [[ ! -e $data_dir/secrets/app.env && ! -L $data_dir/secrets/app.env ]] || fail "Prepared secrets directory already contains app.env: $host_data_dir/secrets"
    [[ ! -e $data_dir/secrets/mysql.env && ! -L $data_dir/secrets/mysql.env ]] || fail "Prepared secrets directory already contains mysql.env: $host_data_dir/secrets"
    [[ ! -e $data_dir/secrets/db.env && ! -L $data_dir/secrets/db.env ]] || fail "Prepared secrets directory already contains db.env: $host_data_dir/secrets"
else
    [[ ! -e $data_dir && ! -L $data_dir ]] || fail "Refusing to run against an existing installation: $host_data_dir"
fi

if (( prepared_directory == 1 || locked_directory == 1 )); then
    mkdir -p "$data_dir/uploads" "$data_dir/uploads/item_pics" "$data_dir/backups"
else
    mkdir -p "$data_dir/secrets" "$data_dir/uploads" "$data_dir/uploads/item_pics" "$data_dir/backups"
fi

root_password=$(generate_secret)
app_password=$(generate_secret)
encryption_key=$(generate_secret)
[[ ${#root_password} -eq 64 ]] || fail 'Could not generate a database root password.'
[[ ${#app_password} -eq 64 ]] || fail 'Could not generate an application database password.'
[[ $root_password != "$app_password" ]] || fail 'Could not separate the database root and application passwords.'
[[ ${#encryption_key} -eq 64 ]] || fail 'Could not generate an application encryption key.'

cat > "$data_dir/secrets/db.env" <<EOF
MYSQL_ROOT_PASSWORD=$root_password
EOF

cat > "$data_dir/secrets/mysql.env" <<EOF
MYSQL_DATABASE=ospos
MYSQL_USER=admin
MYSQL_PASSWORD=$app_password
EOF

cat > "$data_dir/secrets/app.env" <<EOF
CI_ENVIRONMENT=production
CI_DEBUG=false
PHP_TIMEZONE=UTC
FORCE_HTTPS=false

database.default.hostname=mysql
database.default.database=ospos
database.default.username=admin
database.default.password=$app_password
database.default.DBDriver=MySQLi
database.default.DBPrefix=ospos_
database.default.port=3306

encryption.key=$encryption_key
EOF

cat > "$data_dir/ospos.conf" <<EOF
OSPOS_DATA_DIR='$host_data_dir'
OSPOS_BACKUP_DESTINATION='backups'
# Scheduled backups keep 24 UTC hours, 7 Beirut days, 4 weeks, and 6 months.
OSPOS_BACKUP_KEEP_HOURLY=24
OSPOS_BACKUP_KEEP_DAILY=7
OSPOS_BACKUP_KEEP_WEEKLY=4
OSPOS_BACKUP_KEEP_MONTHLY=6
# Manual and update backups are kept for 30 days; handover backups are never deleted.
OSPOS_BACKUP_KEEP_MANUAL_DAYS=30
# Scheduled backups run only from 08:00 through 23:00 Beirut time.
OSPOS_BACKUP_FIRST_HOUR=8
OSPOS_BACKUP_LAST_HOUR=23
# Leave empty to skip a USB backup copy.
OSPOS_BACKUP_COPY_TO=''
# Open the till only on this computer using this port.
OSPOS_HTTP_PORT=80
# Leave empty to keep the till on this computer only. Set a private shop LAN IPv4,
# then run ./shop certificate and ./shop start to enable HTTPS for other PCs.
OSPOS_NETWORK_IP=''
# Optional HTTPS port; leave unset to use 443.
# OSPOS_HTTPS_PORT=443
EOF

if [[ $platform == windows ]]; then
    # Docker Desktop shows Windows folders as root-only, so the web server cannot write pictures there.
    cat >> "$data_dir/ospos.conf" <<EOF
# Keep item pictures in the client_uploads Docker volume. They are not in backups yet (see issue #82).
OSPOS_UPLOADS=client_uploads
EOF
fi

if [[ $platform == linux ]]; then
    chmod 700 "$data_dir/secrets"
    chmod 644 "$data_dir/secrets/app.env"
    chmod 600 "$data_dir/secrets/mysql.env"
    chmod 600 "$data_dir/secrets/db.env"
    chmod 777 "$data_dir/uploads" "$data_dir/uploads/item_pics"
fi

print_layout
