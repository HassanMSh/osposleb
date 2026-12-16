#!/usr/bin/env bash
set -euo pipefail

test_root=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)
source "$test_root/scripts/container/backup-retention.sh"
assertions=0

# Stop on the first failed retention assertion.
fail() {
    printf 'FAIL: %s\n' "$1" >&2
    exit 1
}

# Compare two strings and count the assertion.
assert_equal() {
    local expected=$1 actual=$2 message=$3
    assertions=$((assertions + 1))
    [[ $actual == "$expected" ]] || fail "$message (expected '$expected', got '$actual')"
}

# Assert an inclusive normal or overnight opening-hours window.
assert_open_hour() {
    local expected=$1 hour=$2 first=$3 last=$4 actual=closed
    if backup_retention_hour_is_open "$hour" "$first" "$last"; then actual=open; fi
    assert_equal "$expected" "$actual" "opening-hours window $first-$last at $hour"
}

# Find the reason returned for one archive name.
reason_for() {
    local wanted=$1 name reason
    while IFS='|' read -r name reason; do
        [[ $name == "$wanted" ]] && { printf '%s' "$reason"; return 0; }
    done <<< "$result"
    return 1
}

# Assert one archive's exact reason, including an empty deletion reason.
assert_reason() {
    local name=$1 expected=$2 actual
    actual=$(reason_for "$name") || fail "missing retention result for $name"
    assert_equal "$expected" "$actual" "$name retention reason"
}

# Create a UTC epoch from a backup name.
epoch_for() {
    backup_retention_archive_epoch "$1"
    (( br_archive_valid == 1 )) || fail "invalid test archive name: $1"
    printf '%s' "$br_archive_epoch"
}

# Create a UTC backup name for a Beirut local date and hour using the 2026 rules.
archive_for_local() {
    local date=$1 hour=$2 year month day local_epoch offset utc_epoch utc_days seconds
    local utc_hour utc_minute utc_second
    year=$((10#${date:0:4}))
    month=$((10#${date:5:2}))
    day=$((10#${date:8:2}))
    backup_retention_days_from_civil "$year" "$month" "$day"
    local_epoch=$((br_days * 86400 + hour * 3600))
    offset=2
    if [[ $date > 2026-03-28 && $date < 2026-10-25 ]]; then offset=3; fi
    utc_epoch=$((local_epoch - offset * 3600))
    utc_days=$((utc_epoch / 86400))
    seconds=$((utc_epoch % 86400))
    backup_retention_civil_from_days "$utc_days"
    utc_hour=$((seconds / 3600))
    utc_minute=$(((seconds % 3600) / 60))
    utc_second=$((seconds % 60))
    printf -v date '%04d%02d%02d-%02d%02d%02d' "$br_year" "$br_month" "$br_day" "$utc_hour" "$utc_minute" "$utc_second"
    printf 'ospos-backup-%s.tar.gz' "$date"
}

now=$(epoch_for ospos-backup-20261215-210500.tar.gz)
assert_open_hour open 8 8 23
assert_open_hour open 23 8 23
assert_open_hour closed 7 8 23
assert_open_hour open 23 22 6
assert_open_hour open 6 22 6
assert_open_hour closed 7 22 6
monthly_archives=(
    ospos-backup-20260531-210000.tar.gz=scheduled
    ospos-backup-20260602-210000.tar.gz=scheduled
    ospos-backup-20260603-210000.tar.gz=scheduled
    ospos-backup-20260701-200000.tar.gz=scheduled
    ospos-backup-20260803-200000.tar.gz=scheduled
    ospos-backup-20260901-200000.tar.gz=scheduled
    ospos-backup-20261002-200000.tar.gz=scheduled
    ospos-backup-20261101-210000.tar.gz=scheduled
    ospos-backup-20261202-210000.tar.gz=scheduled
)
result=$(backup_retention_evaluate "$now" 0 0 0 6 30 1 '' '' "${monthly_archives[@]}")
assert_reason ospos-backup-20260602-210000.tar.gz ''
assert_reason ospos-backup-20260701-200000.tar.gz monthly
assert_reason ospos-backup-20260803-200000.tar.gz monthly
assert_reason ospos-backup-20260901-200000.tar.gz monthly
assert_reason ospos-backup-20261002-200000.tar.gz monthly
assert_reason ospos-backup-20261101-210000.tar.gz monthly
assert_reason ospos-backup-20261202-210000.tar.gz monthly

weekly_archives=(
    ospos-backup-20260708-200000.tar.gz=scheduled
    ospos-backup-20260803-200000.tar.gz=scheduled
    ospos-backup-20260907-200000.tar.gz=scheduled
    ospos-backup-20261005-200000.tar.gz=scheduled
    ospos-backup-20261102-210000.tar.gz=scheduled
    ospos-backup-20261207-210000.tar.gz=scheduled
)
result=$(backup_retention_evaluate "$now" 0 0 4 0 30 1 '' '' "${weekly_archives[@]}")
assert_reason ospos-backup-20260803-200000.tar.gz ''
assert_reason ospos-backup-20260907-200000.tar.gz weekly
assert_reason ospos-backup-20261005-200000.tar.gz weekly
assert_reason ospos-backup-20261102-210000.tar.gz weekly
assert_reason ospos-backup-20261207-210000.tar.gz weekly

# Daily grouping uses Beirut midnight, including the spring clock jump.
spring_first=ospos-backup-20260328-210000.tar.gz
spring_second=ospos-backup-20260328-220000.tar.gz
result=$(backup_retention_evaluate "$now" 0 2 0 0 30 1 '' '' "$spring_first=scheduled" "$spring_second=scheduled")
assert_reason "$spring_first" daily
assert_reason "$spring_second" daily
backup_retention_local_parts "$(epoch_for "$spring_first")"
assert_equal 2026-03-28 "$br_local_date" 'Beirut date before spring transition'
backup_retention_local_parts "$(epoch_for "$spring_second")"
assert_equal 2026-03-29 "$br_local_date" 'Beirut date after spring transition'

# The autumn repeated local hour has two separate UTC-hour groups.
fall_first=ospos-backup-20261024-200000.tar.gz
fall_second=ospos-backup-20261024-210000.tar.gz
result=$(backup_retention_evaluate "$now" 2 0 0 0 30 1 '' '' "$fall_first=scheduled" "$fall_second=scheduled")
assert_reason "$fall_first" hourly
assert_reason "$fall_second" hourly
backup_retention_local_parts "$(epoch_for "$fall_first")"
assert_equal '2026-10-24 23' "$br_local_date $br_hour" 'Beirut repeated hour before clock change'
backup_retention_local_parts "$(epoch_for "$fall_second")"
assert_equal '2026-10-24 23' "$br_local_date $br_hour" 'Beirut repeated hour after clock change'

# A week with no Sunday backup keeps the first daily archive later in that week.
result=$(backup_retention_evaluate "$now" 0 0 1 0 30 1 '' '' \
    ospos-backup-20260803-200000.tar.gz=scheduled ospos-backup-20260804-200000.tar.gz=scheduled)
assert_reason ospos-backup-20260803-200000.tar.gz weekly
assert_reason ospos-backup-20260804-200000.tar.gz ''

# Manual and update archives age independently from scheduled retention.
manual_29=ospos-backup-20261116-120000.tar.gz
update_29=ospos-backup-20261116-120001.tar.gz
manual_31=ospos-backup-20261114-120000.tar.gz
update_31=ospos-backup-20261114-120001.tar.gz
scheduled_31=ospos-backup-20261114-120002.tar.gz
result=$(backup_retention_evaluate "$now" 0 0 0 0 30 1 '' '' \
    "$manual_29=manual" "$update_29=update" "$manual_31=manual" "$update_31=update" "$scheduled_31=scheduled")
assert_reason "$manual_29" 'manual until 2026-12-16'
assert_reason "$update_29" 'update until 2026-12-16'
assert_reason "$manual_31" ''
assert_reason "$update_31" ''
assert_reason "$scheduled_31" ''

# Handover and rollback archives stay protected even when no count rule keeps them.
handover=ospos-backup-20260529-120000.tar.gz
rollback=ospos-backup-20260529-120001.tar.gz
result=$(backup_retention_evaluate "$now" 0 0 0 0 30 1 "$rollback" '' "$handover=handover" "$rollback=scheduled")
assert_reason "$handover" handover
assert_reason "$rollback" rollback

# Unknown marker values use the safe manual rule; legacy KEEP=0 disables deletion.
unknown=ospos-backup-20261214-120000.tar.gz
old=ospos-backup-20260529-120000.tar.gz
result=$(backup_retention_evaluate "$now" 0 0 0 0 30 1 '' '' "$unknown=not-a-kind" "$old=scheduled")
assert_reason "$unknown" 'manual until 2027-01-13'
assert_reason "$old" ''
result=$(backup_retention_evaluate "$now" 0 0 0 0 0 0 '' '' "$unknown=manual" "$old=scheduled")
assert_reason "$unknown" 'retention disabled'
assert_reason "$old" 'retention disabled'

# Simulate six months of hourly archives from July through December, 08:00-23:00 Beirut.
hourly_archives=()
first_day=$(epoch_for ospos-backup-20260701-000000.tar.gz)
last_day=$(epoch_for ospos-backup-20261215-000000.tar.gz)
first_day=$((first_day / 86400))
last_day=$((last_day / 86400))
for ((utc_day = first_day; utc_day <= last_day; utc_day++)); do
    backup_retention_civil_from_days "$utc_day"
    local_date=$(printf '%04d-%02d-%02d' "$br_year" "$br_month" "$br_day")
    for ((local_hour = 8; local_hour <= 23; local_hour++)); do
        archive=$(archive_for_local "$local_date" "$local_hour")
        archive_epoch=$(epoch_for "$archive")
        if (( archive_epoch <= now )); then hourly_archives+=("$archive=scheduled"); fi
    done
done
result=$(backup_retention_evaluate "$now" 24 7 4 6 30 1 '' '' "${hourly_archives[@]}")
declare -A expected=() actual=()
for ((local_hour = 8; local_hour <= 23; local_hour++)); do
    expected["$(archive_for_local 2026-12-15 "$local_hour")"]=1
done
for ((local_hour = 16; local_hour <= 23; local_hour++)); do
    expected["$(archive_for_local 2026-12-14 "$local_hour")"]=1
done
for local_date in 2026-12-09 2026-12-10 2026-12-11 2026-12-12 2026-12-13 2026-12-14 2026-12-15; do
    archive=$(archive_for_local "$local_date" 23)
    archive_epoch=$(epoch_for "$archive")
    (( archive_epoch <= now )) && expected["$archive"]=1
done
for local_date in 2026-11-22 2026-11-29 2026-12-06 2026-12-13; do
    expected["$(archive_for_local "$local_date" 23)"]=1
done
for local_date in 2026-07-01 2026-08-01 2026-09-01 2026-10-01 2026-11-01 2026-12-01; do
    expected["$(archive_for_local "$local_date" 23)"]=1
done
while IFS='|' read -r name reason; do
    [[ -n $reason ]] && actual["$name"]=1
done <<< "$result"
assert_equal 38 "${#expected[@]}" 'six-month expected retained archive count'
assert_equal "${#expected[@]}" "${#actual[@]}" 'six-month retained archive count'
for name in "${!expected[@]}"; do
    assertions=$((assertions + 1))
    [[ ${actual[$name]-} == 1 ]] || fail "expected retained archive $name"
done
for name in "${!actual[@]}"; do
    assertions=$((assertions + 1))
    [[ ${expected[$name]-} == 1 ]] || fail "unexpected retained archive $name"
done

# A stale-backup warning starts 30 minutes after the second opening hour that follows the saved archive.
assert_warn_after() {
    local saved_date=$1 saved_hour=$2 first=$3 last=$4 due_date=$5 due_hour=$6 saved expected
    saved=$(( $(epoch_for "$(archive_for_local "$saved_date" "$saved_hour")") + 30 ))
    expected=$(( $(epoch_for "$(archive_for_local "$due_date" "$due_hour")") + 1800 ))
    backup_retention_warn_after "$saved" "$first" "$last" || fail "no warning time for $saved_date $saved_hour"
    assert_equal "$expected" "$br_warn_after_epoch" "warning time after $saved_date $saved_hour:00 with hours $first-$last"
}
assert_warn_after 2026-12-15 15 8 23 2026-12-15 17
assert_warn_after 2026-12-15 22 8 23 2026-12-16 8
assert_warn_after 2026-12-15 23 8 23 2026-12-16 9
assert_warn_after 2026-12-16 3 8 23 2026-12-16 9
assert_warn_after 2026-12-15 1 18 2 2026-12-15 18
assert_warn_after 2026-12-15 2 18 2 2026-12-15 19

printf 'backup retention tests passed (%s assertions)\n' "$assertions"
