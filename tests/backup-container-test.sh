#!/usr/bin/env bash
set -euo pipefail

repo_root=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)
test_root=$(mktemp -d "${TMPDIR:-/tmp}/backup-container-test.XXXXXX")
trap 'rm -rf -- "$test_root"' EXIT

destination="$test_root/backups"
uploads="$test_root/uploads"
env_file="$test_root/app.env"
bin_dir="$test_root/bin"
old_archive="$destination/ospos-backup-20260101-000000.tar.gz"
mkdir -p -- "$destination" "$uploads" "$bin_dir"
printf 'old scheduled archive\n' > "$old_archive"
cat > "$env_file" <<'ENV'
database.default.database=ospos
database.default.username=admin
database.default.password=test-password
database.default.DBPrefix=ospos_
ENV
cat > "$bin_dir/mysqldump" <<'DUMP'
#!/usr/bin/env bash
printf 'CREATE DATABASE ospos;\n'
DUMP
chmod +x "$bin_dir/mysqldump"
cat > "$bin_dir/mysql" <<'MYSQL'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "${MYSQL_LOG:-/dev/null}"
[[ ${MYSQL_FAIL_INSERT:-0} == 1 && $* == *INSERT* ]] && exit 1
[[ $* != *'SELECT MAX(version)'* ]] || printf '20261215100000\n'
exit 0
MYSQL
chmod +x "$bin_dir/mysql"

if ! OSPOS_BACKUP_NOW_EPOCH=1797336900 PATH="$bin_dir:$PATH" \
    bash "$repo_root/scripts/container/backup.sh" \
        --destination "$destination" --uploads "$uploads" --env "$env_file" --db-host mysql \
        --copy-missing /media/usb/backups > "$test_root/output.log" 2>&1; then
    cat "$test_root/output.log" >&2
    exit 1
fi

[[ -f $old_archive ]] || { printf 'A missing USB copy must pause retention in the main folder.\n' >&2; exit 1; }
grep -Fq 'copy=missing' "$destination/backup.log"
grep -Fq 'message=retention_skipped_copy_missing' "$destination/backup.log"
grep -Fq 'result=ok' "$destination/backup.log"
printf 'backup container copy-missing test passed.\n'

# Run the container script once with extra options; the destination and uploads stay the same.
run_container_backup() {
    if ! OSPOS_BACKUP_NOW_EPOCH=1797336900 PATH="$bin_dir:$PATH" \
        bash "$repo_root/scripts/container/backup.sh" \
            --destination "$destination" --uploads "$uploads" --env "$env_file" --db-host mysql \
            "$@" > "$test_root/output.log" 2>&1; then
        cat "$test_root/output.log" >&2
        exit 1
    fi
    sleep 1
}

sleep 1
# Without retention options nothing is deleted, as before this change.
run_container_backup
[[ -f $old_archive ]] || { printf 'A run without retention options must not delete archives.\n' >&2; exit 1; }

# A normal client run with no rollback record deletes the old archive in both places and copies the marker.
copy_dir="$test_root/usb"
mkdir -p -- "$copy_dir"
old_copy="$copy_dir/ospos-backup-20260101-000000.tar.gz"
printf 'old copy\n' > "$old_copy"
printf 'update\n' > "$old_archive.kind"
printf 'manual\n' > "$old_copy.kind"
run_container_backup --keep-hourly 24 --keep-daily 7 --keep-weekly 4 --keep-monthly 6 \
    --manual-days 30 --legacy-keep 1 --kind manual --copy-to "$copy_dir"
tail -n 1 "$destination/backup.log" | grep -Fq 'result=ok' \
    || { tail -n 1 "$destination/backup.log" >&2; printf 'The run without a rollback record failed.\n' >&2; exit 1; }
[[ ! -e $old_archive && ! -e $old_archive.kind ]] || { printf 'The old main-folder archive should be deleted.\n' >&2; exit 1; }
[[ ! -e $old_copy && ! -e $old_copy.kind ]] || { printf 'The old copy and its marker should be deleted.\n' >&2; exit 1; }
newest=$(tail -n 1 "$destination/backup.log" | sed -n 's/.* archive=\([^ ]*\) .*/\1/p')
[[ $(cat "$destination/$newest.kind") == manual && $(cat "$copy_dir/$newest.kind") == manual ]] \
    || { printf 'The manual marker must be written and copied.\n' >&2; exit 1; }

# The protected rollback archive survives even though no rule keeps it.
printf 'rollback\n' > "$destination/ospos-backup-20260102-000000.tar.gz"
run_container_backup --keep-hourly 24 --keep-daily 7 --keep-weekly 4 --keep-monthly 6 \
    --manual-days 30 --legacy-keep 1 --protect ospos-backup-20260102-000000.tar.gz
[[ -f $destination/ospos-backup-20260102-000000.tar.gz ]] || { printf 'The rollback archive must be kept.\n' >&2; exit 1; }
printf 'backup container retention tests passed.\n'

# With the opening hours, the app is told when the backup was saved and when to warn (#381).
mysql_log="$test_root/mysql.log"
: > "$mysql_log"
MYSQL_LOG=$mysql_log run_container_backup --first-hour 8 --last-hour 23
grep -q 'INSERT INTO `ospos_app_config`' "$mysql_log" || { cat "$mysql_log" >&2; printf 'The backup times must be written to app_config.\n' >&2; exit 1; }
newest=$(tail -n 1 "$destination/backup.log" | sed -n 's/.* archive=\([^ ]*\) .*/\1/p')
source "$repo_root/scripts/container/backup-retention.sh"
backup_retention_archive_epoch "$newest"
backup_retention_warn_after "$br_archive_epoch" 8 23
grep -Fq "('backup_last_saved', '$br_archive_epoch'), ('backup_warn_after', '$br_warn_after_epoch')" "$mysql_log" \
    || { cat "$mysql_log" >&2; printf 'The recorded backup times are wrong.\n' >&2; exit 1; }

# Without the hours (a plain manual run) nothing is written.
: > "$mysql_log"
MYSQL_LOG=$mysql_log run_container_backup
! grep -q 'INSERT' "$mysql_log" || { printf 'A run without opening hours must not write app_config.\n' >&2; exit 1; }

# A failed write only warns; the backup still counts as saved.
MYSQL_LOG=$mysql_log MYSQL_FAIL_INSERT=1 run_container_backup --first-hour 8 --last-hour 23
tail -n 1 "$destination/backup.log" | grep -Fq 'result=ok' || { printf 'A failed app_config write must not fail the backup.\n' >&2; exit 1; }
grep -Fq 'the app could not be told' "$test_root/output.log" || { printf 'A failed app_config write must warn.\n' >&2; exit 1; }
printf 'backup container app record tests passed.\n'
