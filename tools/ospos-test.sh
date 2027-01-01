#!/usr/bin/env bash
set -euo pipefail

script_dir=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
worktree=$(CDPATH='' cd -- "$script_dir/.." && pwd -P)
project=''
state=''
cache=''
run_id=''
source_copy=''
record=''
known_list=''
declare -a mode_results=() mode_pids=() mode_names=()

# Prints the supported commands and exits successfully.
help() {
    cat <<'HELP'
Usage: bash tools/ospos-test.sh <issue>[-suffix] <command> [options]
test [--mode none|clean|seeded|all] [--filter text] [test files...] runs PHPUnit; all is three parallel modes.
up [--restaurant] [--empty] starts or refreshes the local shop; down removes this project's labelled resources.
style [--base ref] runs PHP syntax and formatting checks against the merge base.
Options: --help shows this help; test files must be under tests/; --filter selects PHPUnit tests.
Exit codes: 0 pass, 1 new failures, 2 incomplete, 3 setup failure, 64 invalid use, 130 interrupted.
Example: bash tools/ospos-test.sh 495 test --mode all
HELP
}

# Stops with usage status for invalid arguments.
usage_error() { printf 'Error: %s\n' "$*" >&2; help >&2; exit 64; }

# Checks the project name and derives paths shared by every command.
init_project() {
    local name=$1 common
    [[ $name =~ ^[0-9]+(-[a-z0-9]+)*$ ]] || usage_error "invalid issue project '$name'"
    project="ospos$name"
    common=$(git -C "$worktree" rev-parse --git-common-dir) || { printf 'Not in a Git worktree.\n' >&2; exit 64; }
    [[ $common = /* ]] || common="$worktree/$common"
    common=$(CDPATH='' cd -- "$common" && pwd -P)
    state="$worktree/build/ospos-test/$project"
    cache="$common/ospos-test-cache"
    source_copy="$state/copies/source"
    record="$cache/projects/$project"
    run_id="$(date -u +%Y%m%dT%H%M%SZ)-$$"
    mkdir -p -- "$cache/projects" || exit 3
}

# Takes the project for this command and records its worktree. Both live in the shared Git folder, so all worktrees see them.
claim_project() {
    local owner
    exec 9>"$record.lock" || exit 3
    if ! flock -n 9; then
        printf 'Another command of %s is running; waiting for it.\n' "$project" >&2
        flock -x 9 || exit 3
    fi
    owner=$(cat "$record" 2>/dev/null || true)
    if [[ -n $owner && $owner != "$worktree" && -d $owner ]]; then
        printf 'Project %s belongs to the worktree %s. Use another suffix, or run "down" first.\n' "$project" "$owner" >&2
        exit 3
    fi
    mkdir -p -- "$state/logs" && printf '%s\n' "$worktree" > "$record" || exit 3
}

# Runs Docker quietly so Podman's compatibility notice cannot enter parsed output.
docker_cmd() { command docker "$@" 9>&- 10>&- 11>&- 12>&- 13>&- 14>&- 15>&- 16>&- 17>&- 18>&- 19>&- 20>&- 2> >(sed '/Emulate Docker CLI using podman/d' >&2); }

# Rejects a named Docker object owned by a different project or worktree.
check_named_object() {
    local kind=$1 name=$2 found labels template
    if ! found=$(docker_cmd "$kind" inspect "$name" 2>&1); then
        [[ $found == *'No such '* || $found == *'no such '* || $found == *'not found'* ]] && return 0
        printf 'Could not inspect %s %s: %s\n' "$kind" "$name" "$found" >&2
        exit 3
    fi
    if [[ $kind == container ]]; then template='{{ index .Config.Labels "osposleb.test-project" }}|{{ index .Config.Labels "osposleb.test-worktree" }}'; else template='{{ index .Labels "osposleb.test-project" }}|{{ index .Labels "osposleb.test-worktree" }}'; fi
    labels=$(docker_cmd "$kind" inspect --format "$template" "$name" 2>/dev/null || true)
    if [[ $labels != "$project|$worktree" ]]; then
        printf 'Refusing to touch %s %s: project labels are %s, expected %s|%s.\n' "$kind" "$name" "${labels:-missing}" "$project" "$worktree" >&2
        exit 3
    fi
    : "$found"
}

# Verifies all compose-style names before a command creates or changes objects.
check_names() {
    local name
    for name in "${project}_mysql_1" "${project}_ospos_1" "${project}_testdb_1" "${project}_test_none_1" "${project}_test_clean_1" "${project}_test_seeded_1" "${project}_default" "${project}_mysql" "${project}_writable" "${project}_uploads"; do
        case $name in *_1) check_named_object container "$name" ;; *_default) check_named_object network "$name" ;; *) check_named_object volume "$name" ;; esac
    done
}

# Hashes names and contents relative to each input root, independent of worktree path.
hash_inputs() {
    local file relative root
    for file in "$@"; do
        if [[ -d $file ]]; then
            root=$file
            while IFS= read -r -d '' relative; do
                printf '%s ' "${relative#"$root"/}"
                sha256sum < "$relative" | cut -d ' ' -f1
            done < <(find "$root" -type f ! -path '*/public/images/menubar/*' -print0 | sort -z)
        elif [[ -f $file ]]; then
            printf 'file:%s ' "${file##*/}"
            sha256sum < "$file" | cut -d ' ' -f1
        else
            [[ $file != /* ]] || { printf 'Missing input %s\n' "$file" >&2; return 1; }
            printf 'value:%s\n' "$file"
        fi
    done | sha256sum | cut -c1-16
}

# Creates the small PHP runtime image used by the shop, the tests and the style checks.
build_runtime() {
    local php_base composer_base
    php_base=$(sed -n 's/^FROM \(php:[^ ]*\) AS ospos$/\1/p' "$source_copy/Dockerfile")
    composer_base=$(sed -n 's/^FROM \(composer:[^ ]*\) AS php-dependencies$/\1/p' "$source_copy/Dockerfile")
    [[ -n $php_base && -n $composer_base ]] || { printf 'Could not read pinned PHP and Composer images.\n' >&2; return 1; }
    docker_cmd build -t "localhost/ospos-testkit:$runtime_hash" --build-arg "PHP_BASE=$php_base" --build-arg "COMPOSER_BASE=$composer_base" -f "$source_copy/tools/ospos-test/Dockerfile" "$source_copy"
}

# Copies the files Git knows or would add into one folder. Hashes, builds and tests all read this copy,
# so an edit during the run cannot mix two versions.
copy_source() {
    local list="$state/source-files" file
    rm -rf -- "${source_copy:?}" && mkdir -p -- "$source_copy" || return 1
    { git -C "$worktree" ls-files -z && git -C "$worktree" ls-files -o --exclude-standard -z -- . ':(exclude)writable' ':(exclude)public/uploads'; } > "$list.all" || return 1
    while IFS= read -r -d '' file; do
        if [[ $file != build/* && $file != .env && ( -e $worktree/$file || -L $worktree/$file ) ]]; then printf '%s\0' "$file"; fi
    done < "$list.all" > "$list" || return 1
    rsync -a --from0 --files-from="$list" "$worktree/" "$source_copy/" || return 1
    rm -f -- "$list" "$list.all"
}

# Runs one build step in a labelled container and shows the end of its log when it fails.
build_step() {
    local kind=$1 log=$2; shift 2
    docker_cmd run --rm --label "osposleb.test-build=$kind" --label "osposleb.test-project=$project" --label "osposleb.test-worktree=$worktree" --label "com.docker.compose.project=$project" "$@" > "$log" 2>&1 || { tail -n 30 "$log" >&2; return 1; }
}

# Makes one shared cache folder with the given build function, unless it is there. Only one worker builds a kind at a time.
cache_folder() {
    local kind=$1 target="$cache/$1-$2" builder=$3 temp lock running rc=0
    if [[ -d $target ]]; then printf '%s reused ' "$kind"; return 0; fi
    exec {lock}>"$cache/.$kind.lock" || return 1
    flock -x "$lock" || return 1
    if [[ -d $target ]]; then printf '%s reused ' "$kind"; exec {lock}>&-; return 0; fi
    # Old half-built folders go only when no build container, which can outlive a killed script, still writes to one.
    running=$(docker_cmd container ls -aq --filter "label=osposleb.test-build=$kind") || rc=1
    [[ -n $running || $rc != 0 ]] || rm -rf -- "${cache:?}/${kind:?}-"*.tmp.*
    temp="$target.tmp.$$.$RANDOM"
    if [[ $rc == 0 ]] && mkdir -p -- "$temp/work" && "$builder" "$temp/work" "$target.build.log" && mv -- "$temp/work" "$target"; then printf '%s built ' "$kind"; else rc=1; fi
    rm -rf -- "${temp:?}"
    exec {lock}>&-
    return "$rc"
}

# Installs the PHP packages, test tools included, into the given folder.
build_vendor() {
    cp -- "$source_copy/composer.json" "$source_copy/composer.lock" "$1/" || return 1
    build_step vendor "$2" -v "$1:/cache" "localhost/ospos-testkit:$runtime_hash" composer install --working-dir=/cache --no-interaction --no-progress
}

# Installs the Node packages into the given folder.
build_node_modules() {
    cp -- "$source_copy/package.json" "$source_copy/package-lock.json" "$1/" || return 1
    build_step node_modules "$2" -v "$1:/cache" -w /cache "$node_image" npm ci
}

# Builds the runtime image, PHP packages, Node packages and assets, or reuses them while their inputs are the same.
prepare_caches() {
    local base_lines runtime_lock
    copy_source || { printf 'Could not copy the worktree files.\n' >&2; return 1; }
    base_lines=$(sed -n '/^FROM .* AS php-dependencies$/p;/^FROM .* AS ospos$/p' "$source_copy/Dockerfile")
    node_image=$(sed -n 's/^FROM \(node:[^ ]*\) AS frontend-build$/\1/p' "$source_copy/Dockerfile")
    [[ -n $node_image && -n $base_lines ]] || { printf 'Could not read the pinned images.\n' >&2; return 1; }
    runtime_hash=$(hash_inputs "$source_copy/tools/ospos-test/Dockerfile" "$source_copy/docker/asset-cache.conf" "$source_copy/docker/entrypoint.sh" "$base_lines") || return 1
    vendor_hash=$(hash_inputs "$source_copy/composer.json" "$source_copy/composer.lock" "$runtime_hash") || return 1
    node_hash=$(hash_inputs "$source_copy/package.json" "$source_copy/package-lock.json" "$node_image") || return 1
    asset_hash=$(hash_inputs "$node_hash" "$source_copy/gulpfile.js" "$source_copy/public/css" "$source_copy/public/js" "$source_copy/app/Views/partial/header_assets.template.php") || return 1
    exec {runtime_lock}>"$cache/.runtime.lock" && flock -x "$runtime_lock" || return 1
    if docker_cmd image inspect "localhost/ospos-testkit:$runtime_hash" >/dev/null 2>&1; then printf 'runtime reused '; else
        build_runtime > "$cache/runtime-$runtime_hash.build.log" 2>&1 || { tail -n 30 "$cache/runtime-$runtime_hash.build.log" >&2; exec {runtime_lock}>&-; return 1; }
        printf 'runtime built '
    fi
    exec {runtime_lock}>&-
    cache_folder vendor "$vendor_hash" build_vendor && cache_folder node_modules "$node_hash" build_node_modules && cache_folder assets "$asset_hash" build_assets || return 1
    printf '\n'
}

# Builds the assets from the source copy and leaves the built files in the given folder.
build_assets() {
    local target=$1 log=$2 src="${1%/work}/src" icon icons
    cp -a --reflink=auto -- "$source_copy" "$src" || return 1
    build_step assets "$log" -v "$src:/app" -v "$cache/node_modules-$node_hash/node_modules:/app/node_modules:ro" -w /app "$node_image" npm run build || return 1
    [[ -d $src/public/resources && -s $src/app/Views/partial/header_assets.php ]] || { printf 'Asset build did not produce required outputs.\n' >&2; return 1; }
    icons=$(sed -n '/copy-menubar/,/^});/s/.*rename("\([^"]*\.svg\)").*/\1/p' "$source_copy/gulpfile.js")
    [[ -n $icons ]] || { printf 'Could not read the menu icon names from gulpfile.js.\n' >&2; return 1; }
    while IFS= read -r icon; do
        [[ -s $src/public/images/menubar/$icon ]] || { printf 'Missing built menu icon: %s\n' "$icon" >&2; return 1; }
    done <<< "$icons"
    cp -a "$src/public/resources" "$src/public/images/menubar" "$src/app/Views/partial/header_assets.php" "$target/"
}

# Checks that every generated resource link in the copied header points to a file in public/.
check_resource_links() {
    local copy=$1 link name found=0
    while IFS= read -r link; do
        name=${link#*=\"resources/}
        name=${name%\"*}
        found=1
        if [[ ! -f $copy/public/resources/$name ]]; then
            printf 'Missing resource file: %s in %s. Run the command again; if it stays missing, delete %s so that it is built again.\n' "$name" "$copy" "$cache/assets-$asset_hash" >&2
            return 1
        fi
    done < <(grep -oE '(href|src)="resources/[^"[:space:]]+"' "$copy/app/Views/partial/header_assets.php" || true)
    if (( found == 0 )); then
        printf 'No resource links found in %s/app/Views/partial/header_assets.php. Delete %s so that it is built again.\n' "$copy" "$cache/assets-$asset_hash" >&2
        return 1
    fi
}

# Makes one code copy and reports success only when all linked resource files exist.
make_copy() {
    local mode=$1
    local destination="${state:?}/copies/$mode" stage="${state:?}/copies/$mode.stage" assets="$cache/assets-$asset_hash"
    rm -rf -- "${stage:?}" && cp -a --reflink=auto -- "$source_copy" "$stage" || return 1
    rm -rf -- "${stage:?}/public/resources" "${stage:?}/public/images/menubar" "${stage:?}/app/Views/partial/header_assets.php" || return 1
    cp -a -- "$assets/resources" "$stage/public/" && cp -a -- "$assets/menubar" "$stage/public/images/" && cp -a -- "$assets/header_assets.php" "$stage/app/Views/partial/" || return 1
    mkdir -p -- "$stage/vendor" || return 1
    check_resource_links "$stage" || return 1
    if [[ $mode == shop && -d $destination ]]; then
        # The running shop has this folder mounted, so change its content and keep the folder itself.
        rsync -a --checksum --delete --exclude=/.env "$stage/" "$destination/" && rm -rf -- "${stage:?}" || return 1
    else
        rm -rf -- "${destination:?}" && mv -- "$stage" "$destination" || return 1
    fi
    check_resource_links "$destination"
}

# Removes this project's PHPUnit, migration and test database containers, and fails if one is still there.
remove_test_containers() {
    local left item attempt
    for ((attempt = 0; attempt < 6; attempt++)); do
        left=$(docker_cmd container ls -aq --filter "label=osposleb.test-role=run" --filter "label=osposleb.test-project=$project") || return 1
        [[ -n $left ]] || return 0
        (( attempt < 2 )) || sleep 1
        # The database goes only after the containers that use its network, so a second pass can be needed.
        while IFS= read -r item; do docker_cmd container rm -f "$item" >/dev/null 2>&1 || true; done <<< "$left"
    done
    printf 'Test containers of %s could not be removed; run "down".\n' "$project" >&2
    return 1
}

# Stops the workers, removes this run's containers and reports that the run is not a pass.
stop_run() {
    local pid
    trap '' INT TERM
    trap - EXIT
    # Ask Bash for its jobs: a worker started a moment ago can be missing from mode_pids.
    for pid in $(jobs -p); do kill -TERM "$pid" 2>/dev/null || true; done
    wait 2>/dev/null || true
    remove_test_containers || true
    # A Docker client of a stopped worker can still have been creating its container.
    sleep 1
    remove_test_containers || true
    printf 'Run stopped; this is not a pass.\n' >&2
    exit 130
}

# Creates a fresh database container with schema, migrations, and optional seed.
start_test_db() {
    local copy=$1 db_log=$2 name="${project}_testdb_1" attempt
    docker_cmd run -d --name "$name" --label "osposleb.test-role=run" --label "osposleb.test-project=$project" --label "osposleb.test-worktree=$worktree" --label "com.docker.compose.project=$project" --cpus 2 --memory 2g --tmpfs /var/lib/mysql --env MYSQL_ROOT_PASSWORD=pointofsale --env MYSQL_DATABASE=clean --env MYSQL_USER=admin --env MYSQL_PASSWORD=pointofsale docker.io/library/mariadb:10.5 > "$db_log" 2>&1 || database_failure "$name" "$db_log" 'database container failed to start'
    for ((attempt=0; attempt<90; attempt++)); do docker_cmd exec "$name" mariadb-admin ping --silent --host=127.0.0.1 --user=root --password=pointofsale >/dev/null 2>&1 && break; [[ $(docker_cmd container inspect --format "{{.State.Running}}" "$name" 2>/dev/null) == true ]] || database_failure "$name" "$db_log" 'database stopped while starting'; sleep 1; done
    (( attempt < 90 )) || database_failure "$name" "$db_log" 'database did not become ready'
    cat "$copy/app/Database/tables.sql" "$copy/app/Database/constraints.sql" | docker_cmd exec -i "$name" mariadb -uadmin -ppointofsale clean || database_failure "$name" "$db_log" 'schema load failed'
    docker_cmd run --rm --label "osposleb.test-role=run" --label "osposleb.test-project=$project" --label "osposleb.test-worktree=$worktree" --label "com.docker.compose.project=$project" --network "container:$name" -v "$copy:/app" -v "$cache/vendor-$vendor_hash/vendor:/app/vendor:ro" -w /app --env CI_ENVIRONMENT=production --env MYSQL_HOST_NAME=127.0.0.1 --env MYSQL_DB_NAME=clean --env MYSQL_USERNAME=admin --env MYSQL_PASSWORD=pointofsale --env PHP_TIMEZONE=UTC "localhost/ospos-testkit:$runtime_hash" php docker/migrations.php migrate >"$db_log" 2>&1 || database_failure "$name" "$db_log" 'migration failed'
    docker_cmd exec "$name" mariadb -uroot -ppointofsale clean -Nse 'SELECT COUNT(*) FROM ospos_migrations' | awk '$1 > 0 { ok=1 } END { exit !ok }' || database_failure "$name" "$db_log" 'migrations table has no rows'
    docker_cmd exec "$name" sh -c 'mysqldump -uroot -ppointofsale --routines --triggers clean > /tmp/clean.sql && mysql -uroot -ppointofsale -e "CREATE DATABASE seeded; GRANT ALL ON seeded.* TO admin@\"%\"" && mysql -uroot -ppointofsale seeded < /tmp/clean.sql' || database_failure "$name" "$db_log" 'database clone failed'
    docker_cmd exec -i "$name" mariadb -uroot -ppointofsale --default-character-set=utf8mb4 seeded < "$copy/tests/_support/used-shop.sql" || database_failure "$name" "$db_log" 'seed load failed'
}

# Prints database diagnostics and exits with setup failure.
database_failure() {
    local name=$1 log_path=$2 reason=$3
    docker_cmd logs --tail 40 "$name" >> "$log_path" 2>&1 || true
    printf 'Database setup failed: %s. Last log lines (all in %s):\n' "$reason" "$log_path" >&2
    tail -n 10 "$log_path" >&2
    exit 3
}

# Loads and validates the known-failure records.
load_known() {
    local path=$known_list line number=0
    [[ -f $path ]] || { printf 'Missing %s\n' "$path" >&2; exit 3; }
    while IFS= read -r line || [[ -n $line ]]; do
        number=$((number + 1)); [[ -z $line || $line == \#* ]] && continue
        awk -F '\t' 'NF != 5 || $1 !~ /^(none|clean|seeded|files)$/ || $2 !~ /^(errored|failed|risky|warning|skipped|incomplete)$/ || $3 == "" || $4 == "" || $5 == "" { exit 1 }' <<< "$line" || usage_error "malformed known-failures.tsv line $number"
    done < "$path"
}

# Executes one PHPUnit mode, classifies event logs, and reports failure details.
run_mode() {
    local mode=$1 filter=$2; shift 2
    local copy="$state/copies/$mode" events="$current_log/$mode.events.log" summary="$current_log/$mode.summary.tsv" rc=0 seconds=${OSPOS_TEST_TIMEOUT:-900} started ended
    local -a args=(--configuration /app/phpunit.xml.dist --no-coverage --colors=never --log-events-text "/app/logs/$mode.events.log")
    [[ $mode == none ]] || args+=(--fail-on-skipped)
    if [[ -n $filter ]]; then args+=(--filter "$filter"); fi
    if (($#)); then args+=("$@"); fi
    started=$(date +%s)
    local -a run=(docker run --name "${project}_test_${mode}_1" --stop-signal KILL --label "osposleb.test-role=run" --label "osposleb.test-project=$project" --label "osposleb.test-worktree=$worktree" --label "com.docker.compose.project=$project" --cpus 2 --memory 3g -v "$copy:/app" -v "$cache/vendor-$vendor_hash/vendor:/app/vendor:ro" -v "$current_log:/app/logs" -w /app --env CI_ENVIRONMENT=testing --env MYSQL_DB_NAME="$mode" --env MYSQL_USERNAME=admin --env MYSQL_PASSWORD=pointofsale --env PHP_TIMEZONE=UTC)
    if [[ $mode == none ]]; then
        # Refusing localhost gives the no-database suite an immediate connection failure instead of a slow DNS timeout.
        run+=(--network none --env MYSQL_HOST_NAME=127.0.0.1)
    else
        run+=(--network "container:${project}_testdb_1" --env MYSQL_HOST_NAME=127.0.0.1)
    fi
    run+=("localhost/ospos-testkit:$runtime_hash" vendor/bin/phpunit "${args[@]}")
    timeout --signal=TERM --kill-after=5 "$seconds" "${run[@]}" 9>&- 10>&- 11>&- 12>&- 13>&- 14>&- 15>&- 16>&- 17>&- 18>&- 19>&- 20>&- > "$current_log/$mode.screen.log" 2> >(sed '/Emulate Docker CLI using podman/d' >&2) || rc=$?
    ended=$(date +%s); local duration=$((ended - started))
    if (( rc == 124 || rc == 137 )); then printf '%s|INCOMPLETE|0|0|0|0|%s|timeout\n' "$mode" "$duration" > "$current_log/$mode.result"; return; fi
    if [[ ! -s $events ]]; then printf '%s|SETUP|0|0|0|0|%s|no-event-log\n' "$mode" "$duration" > "$current_log/$mode.result"; return; fi
    awk -f "$script_dir/ospos-test/classify.awk" "$events" > "$summary" || printf 'Could not read the %s event log.\n' "$mode" >&2
    classify_result "$mode" "$summary" "$rc" "$duration" "$events"
}

# Applies expected-count, warning, skip and exact-known-failure checks to one event log.
classify_result() {
    local mode=$1 summary=$2 rc=$3 duration=$4 events=$5 announced finished skipped reasons ended reported known=0 fresh=0 test_id message outcome first known_mode known_kind known_test known_message known_cause status=PASS expected_mode effective_reasons
    expected_mode=$mode
    IFS=$'\t' read -r _ announced finished skipped reasons ended reported < <([[ -s $summary ]] && tail -n 1 "$summary" || printf '@summary\t0\t0\t0\t0\t0\tmissing\n')
    [[ -n $filter || ${#requested_files[@]} -gt 0 ]] && expected_mode=files
    while IFS=$'\t' read -r outcome test_id first message; do
        [[ $outcome == @summary || -z $test_id ]] && continue
        [[ $mode == none && $outcome == skipped && $first == 'The test database is unavailable'* ]] && continue
        local matched=no
        while IFS=$'\t' read -r known_mode known_kind known_test known_message known_cause; do
            [[ $known_mode == "$mode" || $known_mode == files && $expected_mode == files ]] || continue
            if [[ $outcome == "$known_kind" && $test_id == "$known_test" && $message == *"$known_message"* ]]; then matched=yes; break; fi
        done < "$known_list"
        if [[ $matched == yes ]]; then known=$((known + 1)); printf '%s\t%s\t%s\t%s\n' "$mode" "$test_id" "$outcome" "$message" >> "$current_log/known.tsv"; else fresh=$((fresh + 1)); printf '%s\t%s\t%s\n' "$mode" "$test_id" "$first" >> "$current_log/new.tsv"; fi
    done < "$summary"
    if [[ $reported == missing || $ended != 1 || $reported != "$rc" || $finished != "$announced" || $announced -eq 0 ]]; then status=INCOMPLETE; fi
    effective_reasons=$reasons; [[ $mode == none ]] || effective_reasons=$((effective_reasons + skipped))
    if [[ $reported == "$rc" ]] && (( rc != 0 && effective_reasons == 0 )); then fresh=$((fresh + 1)); printf '%s\t<runner>\tunexplained exit %s\n' "$mode" "$rc" >> "$current_log/new.tsv"; fi
    if (( fresh > 0 )) && [[ $status != INCOMPLETE ]]; then status=FAIL; fi
    printf '%s|%s|%s|%s|%s|%s|%s|done\n' "$mode" "$status" "$announced" "$skipped" "$known" "$fresh" "$duration" > "$current_log/$mode.result"
    : "$events"
}

# Prints mode summaries, individual new failures, known counts, and stale known entries.
print_test_summary() {
    local row mode status tests skipped known fresh duration reason name known_mode known_kind known_test known_message known_cause present kind full_message
    for row in "${mode_results[@]}"; do IFS='|' read -r mode status tests skipped known fresh duration reason <<< "$row"; printf '%-7s %s tests=%s skipped=%s known=%s new=%s time=%ss\n' "$mode" "$status" "$tests" "$skipped" "$known" "$fresh" "$duration"; done
    if [[ -s $current_log/new.tsv ]]; then while IFS=$'\t' read -r mode name reason; do printf 'NEW %s %s: %s\n' "$mode" "$name" "$reason"; done < "$current_log/new.tsv"; fi
    if [[ -s $current_log/known.tsv ]]; then printf 'Known failures: %s\n' "$(wc -l < "$current_log/known.tsv" | tr -d ' ')"; awk -F '\t' '{print "  " $1 " " $2}' "$current_log/known.tsv"; fi
    if [[ -z $filter && ${#requested_files[@]} -eq 0 && " ${modes[*]} " == ' none clean seeded ' ]]; then
        while IFS=$'\t' read -r known_mode known_kind known_test known_message known_cause; do
            [[ -z $known_mode || $known_mode == \#* || $known_mode == files ]] && continue
            [[ " ${mode_results[*]}" == *" $known_mode|INCOMPLETE|"* || " ${mode_results[*]}" == *" $known_mode|SETUP|"* ]] && continue
            present=no
            while IFS=$'\t' read -r mode name kind full_message; do
                [[ $mode == "$known_mode" && $kind == "$known_kind" && $name == "$known_test" && $full_message == *"$known_message"* ]] && present=yes
            done < "$current_log/known.tsv"
            [[ $present == yes ]] || printf 'No longer failing: %s %s (%s)\n' "$known_mode" "$known_test" "$known_cause"
        done < "$known_list"
    fi
    printf 'Logs: %s\n' "$current_log"
}

# Runs selected test modes with a global three-process limit.
test_command() {
    local mode=all filter='' arg mode_explicit=no pid result_file lock_fd result_mode result_status result_tests result_skipped result_known result_new result_seconds result_reason result_extra result_shape
    local -a requested_files=() modes=()
    mode_pids=(); mode_names=(); mode_results=()
    while (($#)); do
        case $1 in --mode) (($# >= 2)) || usage_error '--mode needs a value'; mode=$2; mode_explicit=yes; shift 2 ;; --filter) (($# >= 2)) || usage_error '--filter needs a value'; filter=$2; shift 2 ;; --help) help; exit 0 ;; -*) usage_error "unknown test option $1" ;; *) requested_files+=("$1"); shift ;; esac
    done
    [[ $mode =~ ^(none|clean|seeded|all)$ ]] || usage_error "invalid mode '$mode'"
    local tests_root resolved_file
    tests_root=$(CDPATH='' cd -- "$worktree/tests" && pwd -P) || usage_error 'tests directory is missing'
    for arg in "${requested_files[@]}"; do
        [[ $arg == tests/* && -f $worktree/$arg ]] || usage_error "test file must exist under tests/: $arg"
        resolved_file=$(realpath -e -- "$worktree/$arg") || usage_error "test file cannot be resolved: $arg"
        [[ $resolved_file == "$tests_root/"* ]] || usage_error "test file must be under tests/: $arg"
    done
    if [[ $mode == all && $mode_explicit == no && ( -n $filter || ${#requested_files[@]} -gt 0 ) ]]; then mode=clean; fi
    if ((${#requested_files[@]})); then mapfile -t requested_files < <(printf '%s\n' "${requested_files[@]}" | LC_ALL=C sort -u); fi
    if [[ $mode == all ]]; then modes=(none clean seeded); else modes=("$mode"); fi
    check_names || { printf 'Project name conflicts with an unowned resource.\n' >&2; return 3; }
    trap stop_run INT TERM
    prepare_caches || { printf 'Test setup failed while preparing caches.\n' >&2; return 3; }
    current_log="$state/logs/$run_id"
    trap 'remove_test_containers || true' EXIT
    if ! mkdir -p -- "$current_log" || ! : > "$current_log/new.tsv" || ! : > "$current_log/known.tsv"; then printf 'Could not create the test log folder.\n' >&2; return 3; fi
    # The run judges against this checked copy, so an edit of the list cannot change the verdict half way.
    known_list="$current_log/known-failures.tsv"
    cp -- "$worktree/tests/known-failures.tsv" "$known_list" || return 3
    load_known
    remove_test_containers || return 3
    local needs_db=no
    if [[ " ${modes[*]} " == *' clean '* || " ${modes[*]} " == *' seeded '* ]]; then
        needs_db=yes
        make_copy clean || { printf 'Test setup failed while copying clean sources.\n' >&2; return 3; }
    fi
    for mode in "${modes[@]}"; do
        [[ $mode == clean && $needs_db == yes ]] && continue
        make_copy "$mode" || { printf 'Test setup failed while copying %s sources.\n' "$mode" >&2; return 3; }
    done
    if [[ $needs_db == yes ]]; then
        start_test_db "$state/copies/clean" "$current_log/database.log" || { printf 'Test setup failed while creating databases.\n' >&2; return 3; }
    fi
    for mode in "${modes[@]}"; do
        result_file="$current_log/$mode.result"
        (
            local_slot=''
            while [[ -z $local_slot ]]; do
                for slot in 1 2 3; do
                    exec {slot_fd}>"$cache/phpunit-$slot.lock"
                    if flock -n "$slot_fd"; then local_slot=$slot; lock_fd=$slot_fd; break; fi
                    exec {slot_fd}>&-
                done
                [[ -n $local_slot ]] || { printf 'Waiting for a PHPUnit slot.\n' >&2; sleep 2; }
            done
            if ((${#requested_files[@]})); then run_mode "$mode" "$filter" "${requested_files[@]}"; else run_mode "$mode" "$filter"; fi
            worker_status=$?
            exec {lock_fd}>&-
            exit "$worker_status"
        ) &
        pid=$!; mode_pids+=("$pid"); mode_names+=("$mode")
    done
    # A worker that ends with an error has no valid result, even if it wrote one before.
    for slot in "${!mode_pids[@]}"; do wait "${mode_pids[slot]}" || rm -f -- "${current_log:?}/${mode_names[slot]}.result"; done
    mode_results=()
    for mode in "${modes[@]}"; do
        result_file="$current_log/$mode.result"
        if [[ -s $result_file ]]; then
            IFS='|' read -r result_mode result_status result_tests result_skipped result_known result_new result_seconds result_reason result_extra < "$result_file"
            result_shape=$(awk -F '|' 'NR == 1 && NF == 8 { ok=1 } END { if (NR == 1 && ok) print "valid" }' "$result_file")
        else result_mode=''; result_shape=''; fi
        if [[ $result_shape == valid && $result_mode == "$mode" && $result_status =~ ^(PASS|FAIL|INCOMPLETE|SETUP)$ && $result_tests =~ ^[0-9]+$ && $result_skipped =~ ^[0-9]+$ && $result_known =~ ^[0-9]+$ && $result_new =~ ^[0-9]+$ && $result_seconds =~ ^[0-9]+$ && -n $result_reason && -z ${result_extra:-} ]]; then
            mode_results+=("$(<"$result_file")")
        else
            mode_results+=("$mode|INCOMPLETE|0|0|0|0|0|missing-result")
        fi
    done
    if ! remove_test_containers; then
        printf 'Cleanup failed, so this run is not a pass. Logs: %s\n' "$current_log" >&2
        return 3
    fi
    trap - INT TERM EXIT
    print_test_summary
    for row in "${mode_results[@]}"; do [[ $row == *'|SETUP|'* ]] && return 3; done
    for row in "${mode_results[@]}"; do [[ $row == *'|INCOMPLETE|'* ]] && return 2; done
    for row in "${mode_results[@]}"; do [[ $row == *'|FAIL|'* ]] && return 1; done
    return 0
}

# Runs the CI style gate against changed PHP files in a pinned runtime image.
style_command() {
    local base='' file changed=0; local -a files=()
    while (($#)); do case $1 in --base) (($# >= 2)) || usage_error '--base needs a ref'; base=$2; shift 2 ;; --help) help; exit 0 ;; *) usage_error "unknown style option $1" ;; esac; done
    if [[ -z $base ]]; then
        local origin_mislmani=origin/mislmani origin_develop=origin/develop
        for ref in "$origin_mislmani" "$origin_develop"; do git -C "$worktree" rev-parse --verify "$ref" >/dev/null 2>&1 || usage_error "missing base ref $ref"; done
        if (( $(git -C "$worktree" rev-list --count "$origin_mislmani..HEAD") < $(git -C "$worktree" rev-list --count "$origin_develop..HEAD") )); then base=$origin_mislmani; else base=$origin_develop; fi
    fi
    local merge_base
    merge_base=$(git -C "$worktree" merge-base "$base" HEAD 2>/dev/null) || usage_error "cannot find merge base for $base and HEAD"
    printf 'Style base: %s\n' "$base"
    local list="$state/style-files"
    { git -C "$worktree" diff --name-only -z --diff-filter=ACMRT "$merge_base" && git -C "$worktree" ls-files --others --exclude-standard -z; } > "$list" || { printf 'Could not list the changed files.\n' >&2; return 3; }
    while IFS= read -r -d '' file; do if [[ -f $worktree/$file ]]; then files+=("$file"); fi; done < "$list"
    for file in "${files[@]}"; do [[ $file == *.php ]] || continue; changed=$((changed + 1)); done
    (( changed > 0 )) || { printf 'No changed PHP files.\n'; return 0; }
    prepare_caches || { printf 'Style setup failed while preparing caches.\n' >&2; return 3; }
    local copy="$state/copies/style"; make_copy style || { printf 'Style setup failed while copying sources.\n' >&2; return 3; }
    local result=0; local -a php_files=()
    for file in "${files[@]}"; do [[ $file == *.php ]] && php_files+=("$file"); done
    if ! docker_cmd run --rm 9>&- --label "osposleb.test-project=$project" --label "osposleb.test-worktree=$worktree" --label "com.docker.compose.project=$project" -v "$copy:/app" -v "$cache/vendor-$vendor_hash/vendor:/app/vendor:ro" -w /app "localhost/ospos-testkit:$runtime_hash" sh -c 'result=0; for f do php -l "/app/$f" || result=1; done; exit "$result"' sh "${php_files[@]}"; then result=1; fi
    if ! docker_cmd run --rm 9>&- --label "osposleb.test-project=$project" --label "osposleb.test-worktree=$worktree" --label "com.docker.compose.project=$project" -e PHP_CS_FIXER_IGNORE_ENV=1 -v "$copy:/app" -v "$cache/vendor-$vendor_hash/vendor:/app/vendor:ro" -w /app "localhost/ospos-testkit:$runtime_hash" vendor/bin/php-cs-fixer fix "${php_files[@]}" --dry-run --config=.php-cs-fixer.no-header.php --using-cache=no --diff; then result=1; fi
    if (( result == 0 )); then printf 'Style checks passed.\n'; else printf 'Style checks failed.\n'; fi
    return "$result"
}

# Starts or refreshes the persistent shop database and application containers.
up_command() {
    local layout=shop empty=no port='' key_file="$state/encryption.key" env_file="$state/app.env" copy="$state/copies/shop" db="${project}_mysql_1" app="${project}_ospos_1" attempt volume_seed response actual migrated
    while (($#)); do case $1 in --restaurant) layout=restaurant; shift ;; --empty) empty=yes; shift ;; --help) help; return 0 ;; *) usage_error "unknown up option $1" ;; esac; done
    check_names
    volume_seed=$(docker_cmd volume inspect --format '{{ index .Labels "osposleb.test-seed" }}' "${project}_mysql" 2>/dev/null || true)
    if [[ -n $volume_seed && $volume_seed != "$([[ $empty == yes ]] && echo empty || echo seeded)" ]]; then printf 'Database seed state differs; run down first.\n' >&2; return 64; fi
    prepare_caches || { printf 'Shop setup failed while preparing caches.\n' >&2; return 3; }
    if [[ ! $(cat "$key_file" 2>/dev/null) =~ ^[0-9a-f]{64}$ ]]; then
        if ! (umask 077; od -An -N32 -tx1 /dev/urandom | tr -d ' \n' > "$key_file.new") || ! mv -f -- "$key_file.new" "$key_file"; then printf 'Could not create the encryption key.\n' >&2; return 3; fi
    fi
    if ! (umask 077; printf "CI_ENVIRONMENT = production\nFORCE_HTTPS = false\nencryption.key = '%s'\n" "$(<"$key_file")" > "$env_file.new") || ! mv -f -- "$env_file.new" "$env_file"; then printf 'Could not write the app environment file.\n' >&2; return 3; fi
    make_copy shop || { printf 'Could not create the shop code copy.\n' >&2; return 3; }
    if ! docker_cmd container inspect "$db" >/dev/null 2>&1; then
        docker_cmd network create --label "osposleb.test-project=$project" --label "osposleb.test-worktree=$worktree" "${project}_default" >/dev/null 2>&1 || docker_cmd network inspect "${project}_default" >/dev/null 2>&1 || { printf 'Could not create the shop network.\n' >&2; return 3; }
        volume_seed=seeded; [[ $empty == yes ]] && volume_seed=empty
        docker_cmd volume create --label "osposleb.test-project=$project" --label "osposleb.test-worktree=$worktree" --label "osposleb.test-seed=$volume_seed" "${project}_mysql" >/dev/null || docker_cmd volume inspect "${project}_mysql" >/dev/null 2>&1 || { printf 'Could not create the shop database volume.\n' >&2; return 3; }
        docker_cmd volume create --label "osposleb.test-project=$project" --label "osposleb.test-worktree=$worktree" "${project}_writable" >/dev/null || docker_cmd volume inspect "${project}_writable" >/dev/null 2>&1 || { printf 'Could not create the writable volume.\n' >&2; return 3; }
        docker_cmd volume create --label "osposleb.test-project=$project" --label "osposleb.test-worktree=$worktree" "${project}_uploads" >/dev/null || docker_cmd volume inspect "${project}_uploads" >/dev/null 2>&1 || { printf 'Could not create the uploads volume.\n' >&2; return 3; }
        volume_seed=$(docker_cmd volume inspect --format '{{ index .Labels "osposleb.test-seed" }}' "${project}_mysql")
        [[ $volume_seed == "$([[ $empty == yes ]] && echo empty || echo seeded)" ]] || { printf 'Database seed state differs; run down first.\n' >&2; return 64; }
        docker_cmd run -d --name "$db" --label "osposleb.test-project=$project" --label "osposleb.test-worktree=$worktree" --label "com.docker.compose.project=$project" --network "${project}_default" --network-alias mysql --restart unless-stopped --cpus 2 --memory 2g -v "${project}_mysql:/var/lib/mysql" -e MYSQL_ROOT_PASSWORD=pointofsale -e MYSQL_DATABASE=ospos -e MYSQL_USER=admin -e MYSQL_PASSWORD=pointofsale docker.io/library/mariadb:10.5 >/dev/null || { printf 'Could not start the shop database.\n' >&2; return 3; }
    else
        volume_seed=$(docker_cmd volume inspect --format '{{ index .Labels "osposleb.test-seed" }}' "${project}_mysql")
        if [[ $empty == yes && $volume_seed == seeded || $empty == no && $volume_seed == empty ]]; then printf 'Database seed state differs; run down first.\n' >&2; return 64; fi
    fi
    local db_log="$state/logs/$run_id.up-db.log"
    docker_cmd start "$db" >/dev/null || { printf 'Could not start the shop database.\n' >&2; return 3; }
    for ((attempt=0; attempt<90; attempt++)); do docker_cmd exec "$db" mariadb-admin ping --silent -h127.0.0.1 -uroot -ppointofsale >/dev/null 2>&1 && break; sleep 1; done
    (( attempt < 90 )) || database_failure "$db" "$db_log" 'database did not become ready'
    migrated=$(docker_cmd exec "$db" mariadb -uroot -ppointofsale ospos -Nse 'SELECT COUNT(*) FROM ospos_migrations' 2>/dev/null || true)
    volume_seed=$(docker_cmd volume inspect --format '{{ index .Labels "osposleb.test-seed" }}' "${project}_mysql" 2>/dev/null || true)
    if [[ $migrated =~ ^[1-9][0-9]*$ ]]; then
        [[ $volume_seed == "$([[ $empty == yes ]] && echo empty || echo seeded)" ]] || { printf 'Database seed state differs; run down first.\n' >&2; return 64; }
        if [[ $volume_seed == seeded && $(docker_cmd exec "$db" mariadb -uroot -ppointofsale ospos -Nse "SELECT COUNT(*) FROM ospos_employees WHERE username='manager1'") != 1 ]]; then printf 'An earlier start stopped before the shop data was loaded; run down first.\n' >&2; return 3; fi
    else
        cat "$copy/app/Database/tables.sql" "$copy/app/Database/constraints.sql" | docker_cmd exec -i "$db" mariadb -uadmin -ppointofsale ospos || database_failure "$db" "$db_log" 'schema load failed'
        docker_cmd run --rm 9>&- --label "osposleb.test-project=$project" --label "osposleb.test-worktree=$worktree" --label "com.docker.compose.project=$project" --network "${project}_default" -v "$copy:/app" -v "$cache/vendor-$vendor_hash/vendor:/app/vendor:ro" -w /app -e CI_ENVIRONMENT=production -e MYSQL_HOST_NAME=mysql -e MYSQL_DB_NAME=ospos -e MYSQL_USERNAME=admin -e MYSQL_PASSWORD=pointofsale -e PHP_TIMEZONE=UTC "localhost/ospos-testkit:$runtime_hash" php docker/migrations.php migrate >"$db_log" 2>&1 || database_failure "$db" "$db_log" 'migration failed'
        if [[ $empty == no ]]; then docker_cmd exec -i "$db" mariadb -uroot -ppointofsale --default-character-set=utf8mb4 ospos < "$copy/tests/_support/used-shop.sql" || database_failure "$db" "$db_log" 'seed load failed'; fi
    fi
    docker_cmd exec "$db" mariadb -uroot -ppointofsale ospos -e "INSERT INTO ospos_app_config (\`key\`, value) VALUES ('till_layout', '$layout') ON DUPLICATE KEY UPDATE value=VALUES(value)" || { printf 'Could not set till layout.\n' >&2; return 3; }
    actual=$(docker_cmd exec "$db" mariadb -uroot -ppointofsale ospos -Nse "SELECT value FROM ospos_app_config WHERE \`key\`='till_layout'") || return 3
    [[ $actual == "$layout" ]] || { printf 'Till layout read back as %s; expected %s.\n' "$actual" "$layout" >&2; return 3; }
    docker_cmd run --rm 9>&- --label "osposleb.test-project=$project" --label "osposleb.test-worktree=$worktree" --label "com.docker.compose.project=$project" -v "$copy:/source:ro" -v "${project}_writable:/app/writable" -v "${project}_uploads:/app/public/uploads" "localhost/ospos-testkit:$runtime_hash" sh -ec 'mkdir -p /app/writable; cp -an /source/writable/. /app/writable/; mkdir -p /app/writable/cache /app/public/uploads; find /app/writable/cache -mindepth 1 -delete; chown -R www-data:www-data /app/writable /app/public/uploads' || { printf 'Could not initialize writable volumes.\n' >&2; return 3; }
    port=$(docker_cmd container inspect --format '{{ index .Config.Labels "osposleb.test-port" }}' "$app" 2>/dev/null || true)
    [[ $port =~ ^18[3][3-9][0-9]$ ]] || port=$(cat "$state/port" 2>/dev/null || true)
    [[ $port =~ ^18[3][3-9][0-9]$ ]] || port=''
    if docker_cmd container inspect "$app" >/dev/null 2>&1 && ! docker_cmd rm -f "$app" >/dev/null; then printf 'Could not restart the shop container.\n' >&2; return 3; fi
    local moved=no
    if [[ -n $port ]] && (echo >"/dev/tcp/127.0.0.1/$port") >/dev/null 2>&1; then port=''; moved=yes; fi
    local tried="$state/ports.$run_id"; : > "$tried"
    while :; do
        if [[ -z $port ]]; then
            for ((attempt=18330; attempt<=18399; attempt++)); do
                grep -qx "$attempt" "$tried" && continue
                if (echo >"/dev/tcp/127.0.0.1/$attempt") >/dev/null 2>&1; then printf '%s\n' "$attempt" >> "$tried"; continue; fi
                port=$attempt; break
            done
            [[ -n $port ]] || { printf 'No free shop port from 18330 to 18399.\n' >&2; rm -f "$tried"; return 3; }
        fi
        if docker_cmd run -d --name "$app" --label "osposleb.test-project=$project" --label "osposleb.test-worktree=$worktree" --label "osposleb.test-port=$port" --label "com.docker.compose.project=$project" --network "${project}_default" --network-alias ospos --restart unless-stopped --cpus 2 --memory 2g -p "127.0.0.1:$port:80" -v "$copy:/app" -v "${project}_writable:/app/writable" -v "${project}_uploads:/app/public/uploads" -v "$cache/vendor-$vendor_hash/vendor:/app/vendor:ro" -v "$env_file:/run/ospos/app.env:ro" -e CI_ENVIRONMENT=production -e FORCE_HTTPS=false -e MYSQL_HOST_NAME=mysql -e MYSQL_DB_NAME=ospos -e MYSQL_USERNAME=admin -e MYSQL_PASSWORD=pointofsale -e PHP_TIMEZONE=UTC --entrypoint /usr/local/bin/ospos-entrypoint "localhost/ospos-testkit:$runtime_hash" >/dev/null 2>"$state/up-run.log"; then break; fi
        if grep -Eqi 'address already in use|port is already allocated' "$state/up-run.log"; then docker_cmd rm -f "$app" >/dev/null 2>&1 || true; moved=yes; printf '%s\n' "$port" >> "$tried"; port=''; continue; fi
        cat "$state/up-run.log" >&2; rm -f "$tried"; printf 'Application container failed to start.\n' >&2; return 3
    done
    [[ $moved == yes ]] && printf 'Saved port was taken; moved the shop to port %s.\n' "$port"
    rm -f "$tried"; printf '%s\n' "$port" > "$state/port"
    local deadline=$((SECONDS + 120))
    while :; do
        response=$(curl -sf --max-time 5 -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port/login" 2>/dev/null) || response=''
        if [[ $response == 200 ]] || (( SECONDS >= deadline )); then break; fi
        sleep 1
    done
    if [[ $response != 200 ]]; then docker_cmd logs --tail 40 "$app" > "$state/logs/$run_id.up-app.log" 2>&1 || true; printf 'Shop did not become ready; app logs: %s\n' "$state/logs/$run_id.up-app.log" >&2; tail -40 "$state/logs/$run_id.up-app.log" >&2; return 3; fi
    [[ $empty == yes ]] && printf 'http://127.0.0.1:%s/login\nLayout: %s\nAccounts: admin (password pointofsale)\nDatabase: %s\nEach account can be signed in from one browser only; use a different account per browser.\n' "$port" "$actual" "$db" || printf 'http://127.0.0.1:%s/login\nLayout: %s\nAccounts: admin, manager1, cashier1, cashier2, stock1 (password pointofsale)\nDatabase: %s\nEach account can be signed in from one browser only; use a different account per browser.\n' "$port" "$actual" "$db"
}

# Prints the ids of this project's containers, networks or volumes, stopped containers included.
# PHPUnit containers come first: they use the network of the test database, so it cannot be removed before them.
list_owned() {
    local -a flags=(-q)
    local tests='' all
    if [[ $1 == container ]]; then
        flags=(-aq)
        tests=$(docker_cmd container ls -aq --filter "name=${project}_test_" --filter "label=osposleb.test-project=$project") || return 1
    fi
    all=$(docker_cmd "$1" ls "${flags[@]}" --filter "label=osposleb.test-project=$project") || return 1
    printf '%s\n%s\n' "$tests" "$all" | awk 'NF && !seen[$0]++'
}

# Removes every container, network and volume with this exact project label, and fails if one cannot be removed.
remove_owned() {
    local type item name listed
    for type in container network volume; do
        listed=$(list_owned "$type") || { printf 'Could not list %s objects.\n' "$type" >&2; return 1; }
        while IFS= read -r item; do
            [[ -n $item ]] || continue
            name=$(docker_cmd "$type" inspect --format '{{.Name}}' "$item" 2>/dev/null) || continue
            if [[ $type == container ]]; then docker_cmd container rm -f "$item" >/dev/null || return 1
            else docker_cmd "$type" rm "$item" >/dev/null || return 1; fi
            printf 'Removed %s %s\n' "$type" "${name#/}"; removed=1
        done <<< "$listed"
    done
}

# Removes only what carries this exact project label, then the code copies and local state of its worktree. Logs stay.
down_command() {
    local type listed owner down_state removed=0
    exec 9>"$record.lock" || return 3
    if ! flock -n 9; then
        printf 'A command of %s is still running; removing its containers stops it.\n' "$project" >&2
        remove_owned || return 3
        flock -w 60 9 || { printf 'A command of %s is still running. Stop it and run "down" again.\n' "$project" >&2; return 3; }
    fi
    # Without a record, the labels still name the worktree that holds the code copies and the key.
    owner=$(cat "$record" 2>/dev/null || true)
    for type in container network volume; do
        [[ -z $owner ]] || break
        listed=$(list_owned "$type") || return 3
        [[ -n $listed ]] || continue
        if [[ $type == container ]]; then owner=$(docker_cmd container inspect --format '{{ index .Config.Labels "osposleb.test-worktree" }}' "${listed%%$'\n'*}") || return 3
        else owner=$(docker_cmd "$type" inspect --format '{{ index .Labels "osposleb.test-worktree" }}' "${listed%%$'\n'*}") || return 3; fi
    done
    remove_owned || return 3
    for type in container network volume; do
        listed=$(list_owned "$type") || { printf 'Could not list %s objects; cleanup is not proven.\n' "$type" >&2; return 3; }
        [[ -z $listed ]] || { printf 'Objects of %s remain; cleanup failed.\n' "$project" >&2; return 3; }
    done
    down_state="${owner:-$worktree}/build/ospos-test/${project:?}"
    if [[ -d $down_state/copies ]]; then
        rm -rf -- "${down_state:?}/copies" || return 3
        printf 'Removed code copies from %s\n' "$down_state/copies"; removed=1
    fi
    rm -f -- "$down_state/encryption.key" "$down_state/app.env" "$down_state/app.env.new" "$down_state/encryption.key.new" "$down_state/port" "$down_state/up-run.log" "$record" || return 3
    if (( removed == 0 )); then printf 'Nothing to remove for %s.\n' "$project"; fi
}

if [[ ${BASH_SOURCE[0]} == "$0" ]]; then
    if (($# == 0)) || [[ ${1:-} == --help || ${1:-} == -h ]]; then help; exit 0; fi
    (($# >= 2)) || usage_error 'issue and command are required'
    command_name=$2
    init_project "$1"; shift 2
    case $command_name in test|style|up) claim_project ;; esac
    case $command_name in test) test_command "$@" ;; style) style_command "$@" ;; up) up_command "$@" ;; down) (($# == 0)) || usage_error 'down takes no options'; down_command ;; --help|-h) help ;; *) usage_error "unknown command '$command_name'" ;; esac
fi
