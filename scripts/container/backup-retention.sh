#!/usr/bin/env bash

# Convert a Gregorian date to days since 1970-01-01 without using date or tzdata.
backup_retention_days_from_civil() {
    local year=$1 month=$2 day=$3 era year_of_era day_of_year day_of_era
    if (( month <= 2 )); then year=$((year - 1)); fi
    if (( year >= 0 )); then era=$((year / 400)); else era=$(((year - 399) / 400)); fi
    year_of_era=$((year - era * 400))
    if (( month > 2 )); then month=$((month - 3)); else month=$((month + 9)); fi
    day_of_year=$(((153 * month + 2) / 5 + day - 1))
    day_of_era=$((year_of_era * 365 + year_of_era / 4 - year_of_era / 100 + day_of_year))
    br_days=$((era * 146097 + day_of_era - 719468))
}

# Convert days since 1970-01-01 to a Gregorian date.
backup_retention_civil_from_days() {
    local days=$(( $1 + 719468 )) era day_of_era year_of_era day_of_year month_part
    if (( days >= 0 )); then era=$((days / 146097)); else era=$(((days - 146096) / 146097)); fi
    day_of_era=$((days - era * 146097))
    year_of_era=$(((day_of_era - day_of_era / 1460 + day_of_era / 36524 - day_of_era / 146096) / 365))
    br_year=$((year_of_era + era * 400))
    day_of_year=$((day_of_era - (365 * year_of_era + year_of_era / 4 - year_of_era / 100)))
    month_part=$(((5 * day_of_year + 2) / 153))
    br_day=$((day_of_year - (153 * month_part + 2) / 5 + 1))
    if (( month_part < 10 )); then br_month=$((month_part + 3)); else br_month=$((month_part - 9)); fi
    if (( br_month <= 2 )); then br_year=$((br_year + 1)); fi
}

# Return Beirut's fixed-rule UTC offset for one UTC epoch.
backup_retention_offset() {
    local epoch=$1 year utc_days last_day weekday start_day end_day
    utc_days=$((epoch / 86400))
    backup_retention_civil_from_days "$utc_days"
    year=$br_year
    backup_retention_days_from_civil "$year" 4 1
    last_day=$((br_days - 1))
    weekday=$(((last_day + 4) % 7))
    start_day=$((last_day - weekday))
    backup_retention_days_from_civil "$year" 11 1
    last_day=$((br_days - 1))
    weekday=$(((last_day + 4) % 7))
    end_day=$((last_day - weekday))
    # Spring starts at midnight local standard time; autumn ends at midnight local daylight time.
    if (( epoch >= start_day * 86400 - 7200 && epoch < end_day * 86400 - 10800 )); then br_offset=10800
    else br_offset=7200
    fi
}

# Set Beirut date, hour, and minute fields for a UTC epoch.
backup_retention_local_parts() {
    local epoch=$1 local_epoch local_days seconds weekday
    backup_retention_offset "$epoch"
    local_epoch=$((epoch + br_offset))
    local_days=$((local_epoch / 86400))
    seconds=$((local_epoch % 86400))
    backup_retention_civil_from_days "$local_days"
    br_hour=$((seconds / 3600))
    br_minute=$(((seconds % 3600) / 60))
    printf -v br_local_date '%04d-%02d-%02d' "$br_year" "$br_month" "$br_day"
    printf -v br_local_day_key '%04d%02d%02d' "$br_year" "$br_month" "$br_day"
    printf -v br_local_month_key '%04d%02d' "$br_year" "$br_month"
    weekday=$(((local_days + 4) % 7))
    backup_retention_civil_from_days "$((local_days - weekday))"
    printf -v br_local_week_key '%04d%02d%02d' "$br_year" "$br_month" "$br_day"
}

# Check whether an hour is inside the configured inclusive opening window.
backup_retention_hour_is_open() {
    local hour=$1 first=$2 last=$3
    if (( first <= last )); then (( hour >= first && hour <= last ))
    else (( hour >= first || hour <= last ))
    fi
}

# Find the next UTC hour boundary that falls inside the Beirut opening window.
backup_retention_next_hour() {
    local candidate=$((($1 / 3600 + 1) * 3600)) attempt
    for ((attempt = 0; attempt < 48; attempt++)); do
        backup_retention_local_parts "$candidate"
        if backup_retention_hour_is_open "$br_hour" "$2" "$3"; then
            br_next_epoch=$candidate
            printf -v br_next_hour_label '%s %02d:00' "$br_local_date" "$br_hour"
            return 0
        fi
        candidate=$((candidate + 3600))
    done
    return 1
}

# Set br_warn_after_epoch: 30 minutes after the second opening hour that follows a saved backup,
# so a warning means two scheduled hourly runs in a row saved nothing. Closed hours never count.
backup_retention_warn_after() {
    br_warn_after_epoch=0
    backup_retention_next_hour "$1" "$2" "$3" || return 1
    backup_retention_next_hour "$br_next_epoch" "$2" "$3" || return 1
    br_warn_after_epoch=$((br_next_epoch + 1800))
}

# Parse a backup name into its UTC epoch and reject impossible calendar dates.
backup_retention_archive_epoch() {
    local name=$1 year month day hour minute second next_month next_year month_days first_day
    br_archive_valid=0
    br_archive_epoch=0
    [[ $name =~ ^ospos-backup-[0-9]{8}-[0-9]{6}\.tar\.gz$ ]] || return 0
    year=$((10#${name:13:4}))
    month=$((10#${name:17:2}))
    day=$((10#${name:19:2}))
    hour=$((10#${name:22:2}))
    minute=$((10#${name:24:2}))
    second=$((10#${name:26:2}))
    (( year >= 1 && month >= 1 && month <= 12 && hour <= 23 && minute <= 59 && second <= 59 )) || return 0
    if (( month == 12 )); then next_year=$((year + 1)); next_month=1
    else next_year=$year; next_month=$((month + 1))
    fi
    backup_retention_days_from_civil "$year" "$month" 1
    first_day=$br_days
    backup_retention_days_from_civil "$next_year" "$next_month" 1
    month_days=$((br_days - first_day))
    (( day >= 1 && day <= month_days )) || return 0
    br_archive_epoch=$(((first_day + day - 1) * 86400 + hour * 3600 + minute * 60 + second))
    br_archive_valid=1
}

# Keep the newest count of lexically ordered date keys using only shell arrays.
backup_retention_newest_keys() {
    local count=$1 key position
    shift
    local -a newest=()
    (( count > 0 )) || return 0
    for key in "$@"; do
        position=0
        while (( position < ${#newest[@]} )) && [[ ${newest[position]} > $key ]]; do position=$((position + 1)); done
        if (( position < count )); then
            newest=("${newest[@]:0:position}" "$key" "${newest[@]:position}")
            if (( ${#newest[@]} > count )); then newest=("${newest[@]:0:count}"); fi
        fi
    done
    printf '%s\n' "${newest[@]}"
}

# Check whether a date key is in the selected newest-key list.
backup_retention_has_key() {
    local list=$1 key=$2 found
    while IFS= read -r found; do [[ $found == "$key" ]] && return 0; done <<< "$list"
    return 1
}

# Return retention reasons for name=kind archive entries; an empty reason means delete.
backup_retention_evaluate() {
    local now=$1 keep_hourly=$2 keep_daily=$3 keep_weekly=$4 keep_monthly=$5
    local manual_days=$6 legacy_keep=$7 rollback_name=$8 current_name=$9
    shift 9
    local spec name kind index day_key month_key week_key hour_key existing
    local cutoff expires_epoch expires_date reason protect_all=0 digits day_count group_type
    local -a names=() kinds=() epochs=() valids=() day_keys=() month_keys=() week_keys=() hour_keys=() reasons=()
    local -A indexes=() hourly_best=() daily_best=() weekly_best=() monthly_best=()
    local -A selected_hourly=() selected_daily=() selected_weekly=() selected_monthly=()

    for spec in "$@"; do
        if [[ $spec == *=* ]]; then name=${spec%%=*}; kind=${spec#*=}; else name=$spec; kind=scheduled; fi
        [[ -n $name ]] || continue
        case $kind in scheduled|manual|update|handover) ;; *) kind=manual ;; esac
        backup_retention_archive_epoch "$name"
        if (( br_archive_valid == 1 )); then
            backup_retention_local_parts "$br_archive_epoch"
            day_key=$br_local_day_key
            month_key=$br_local_month_key
            week_key=$br_local_week_key
            hour_key=${name:13:11}
        else
            day_key=invalid month_key=invalid week_key=invalid hour_key=invalid
            kind=manual
        fi
        index=${#names[@]}
        names+=("$name")
        kinds+=("$kind")
        epochs+=("$br_archive_epoch")
        valids+=("$br_archive_valid")
        day_keys+=("$day_key")
        month_keys+=("$month_key")
        week_keys+=("$week_key")
        hour_keys+=("$hour_key")
        reasons+=("")
        indexes[$name]=$index
        if [[ $kind == scheduled && $day_key != invalid ]]; then
            existing=${hourly_best[$hour_key]-}
            [[ -n $existing && $existing > $name ]] || hourly_best[$hour_key]=$name
            existing=${daily_best[$day_key]-}
            [[ -n $existing && $existing > $name ]] || daily_best[$day_key]=$name
        fi
    done

    # Weekly and monthly representatives are daily representatives, selected by their first local day.
    for day_key in "${!daily_best[@]}"; do
        name=${daily_best[$day_key]}
        index=${indexes[$name]}
        week_key=${week_keys[index]}
        month_key=${month_keys[index]}
        existing=${weekly_best[$week_key]-}
        if [[ -z $existing || $day_key < ${day_keys[${indexes[$existing]}]} ]]; then weekly_best[$week_key]=$name; fi
        existing=${monthly_best[$month_key]-}
        if [[ -z $existing || $day_key < ${day_keys[${indexes[$existing]}]} ]]; then monthly_best[$month_key]=$name; fi
    done

    local count_hourly count_daily count_weekly count_monthly
    for digits in "$keep_hourly" "$keep_daily" "$keep_weekly" "$keep_monthly"; do [[ $digits =~ ^[0-9]+$ ]] || return 2; done
    count_hourly=$keep_hourly; count_daily=$keep_daily; count_weekly=$keep_weekly; count_monthly=$keep_monthly
    for group_type in hourly daily weekly monthly; do
        case $group_type in
            hourly) digits=$count_hourly; day_count=${#hourly_best[@]} ;;
            daily) digits=$count_daily; day_count=${#daily_best[@]} ;;
            weekly) digits=$count_weekly; day_count=${#weekly_best[@]} ;;
            monthly) digits=$count_monthly; day_count=${#monthly_best[@]} ;;
        esac
        while [[ ${#digits} -gt 1 && ${digits:0:1} == 0 ]]; do digits=${digits:1}; done
        if (( ${#digits} > 9 )); then digits=$day_count; else digits=$((10#$digits)); fi
        case $group_type in
            hourly) count_hourly=$digits ;;
            daily) count_daily=$digits ;;
            weekly) count_weekly=$digits ;;
            monthly) count_monthly=$digits ;;
        esac
    done
    [[ $manual_days =~ ^[0-9]+$ ]] || return 2
    while [[ ${#manual_days} -gt 1 && ${manual_days:0:1} == 0 ]]; do manual_days=${manual_days:1}; done
    if (( ${#manual_days} > 9 )); then manual_days=999999999; else manual_days=$((10#$manual_days)); fi
    [[ $legacy_keep =~ ^[0-9]+$ ]] || return 2
    while [[ ${#legacy_keep} -gt 1 && ${legacy_keep:0:1} == 0 ]]; do legacy_keep=${legacy_keep:1}; done
    [[ $legacy_keep != 0 ]] || protect_all=1

    local selected
    selected=$(backup_retention_newest_keys "$count_hourly" "${!hourly_best[@]}")
    for hour_key in "${!hourly_best[@]}"; do
        if backup_retention_has_key "$selected" "$hour_key"; then selected_hourly["${hourly_best[$hour_key]}"]=1; fi
    done
    selected=$(backup_retention_newest_keys "$count_daily" "${!daily_best[@]}")
    for day_key in "${!daily_best[@]}"; do
        if backup_retention_has_key "$selected" "$day_key"; then selected_daily["${daily_best[$day_key]}"]=1; fi
    done
    selected=$(backup_retention_newest_keys "$count_weekly" "${!weekly_best[@]}")
    for week_key in "${!weekly_best[@]}"; do
        if backup_retention_has_key "$selected" "$week_key"; then selected_weekly["${weekly_best[$week_key]}"]=1; fi
    done
    selected=$(backup_retention_newest_keys "$count_monthly" "${!monthly_best[@]}")
    for month_key in "${!monthly_best[@]}"; do
        if backup_retention_has_key "$selected" "$month_key"; then selected_monthly["${monthly_best[$month_key]}"]=1; fi
    done

    for ((index = 0; index < ${#names[@]}; index++)); do
        name=${names[index]}
        kind=${kinds[index]}
        reason=''
        if [[ $kind == scheduled ]]; then
            [[ ${selected_hourly[$name]-} != 1 ]] || reason=hourly
            if [[ ${selected_daily[$name]-} == 1 ]]; then reason="${reason:+$reason, }daily"; fi
            if [[ ${selected_weekly[$name]-} == 1 ]]; then reason="${reason:+$reason, }weekly"; fi
            if [[ ${selected_monthly[$name]-} == 1 ]]; then reason="${reason:+$reason, }monthly"; fi
        elif [[ $kind == handover ]]; then reason=handover
        elif (( valids[index] == 0 )); then reason='manual until unknown'
        elif (( manual_days > 0 )); then
            cutoff=$((now - manual_days * 86400))
            if (( epochs[index] > cutoff )); then
                expires_epoch=$((epochs[index] + manual_days * 86400))
                backup_retention_local_parts "$expires_epoch"
                expires_date=$br_local_date
                reason="$kind until $expires_date"
            fi
        fi
        if [[ -n $rollback_name && $name == "$rollback_name" ]]; then reason="${reason:+$reason, }rollback"; fi
        if [[ -n $current_name && $name == "$current_name" ]]; then reason="${reason:+$reason, }current"; fi
        if (( protect_all == 1 )); then reason="${reason:+$reason, }retention disabled"; fi
        reasons[index]=$reason
        printf '%s|%s\n' "$name" "$reason"
    done
}
