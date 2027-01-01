#!/usr/bin/env bash
# shellcheck disable=SC2016,SC2031,SC2034
set -euo pipefail

root=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
source "$root/tools/ospos-test.sh"
worktree=$root
project=ospos495
state="$tmp/state"
cache="$tmp/cache"
current_log="$tmp/log"
mkdir -p "$state/logs" "$cache" "$current_log"
requested_files=()
known_list="$root/tests/known-failures.tsv"
filter=''
passed=0
behavior=normal

# Supplies labelled Docker responses and records cleanup requests for lifecycle tests.
docker_cmd() {
    case "${1:-}" in
        rm) printf '%s\n' "${*: -1}" >> "$tmp/removed"; return 0 ;;
        container)
            case "${2:-}" in
                ls)
                    # The cleanup check asks by role: something is left only when removal is stuck.
                    if [[ " $* " == *"test-role=run"* ]]; then [[ $behavior == stuck ]] && printf 'left495\n'; return 0; fi
                    printf '%s\n' "${*: -1}" >> "$tmp/filters"; [[ ${*: -1} == *osposleb.test-project=ospos495 && ! -f $tmp/down-removed ]] && printf 'container495\n'; return 0 ;;
                inspect)
                    if [[ $behavior == foreign ]]; then printf 'osposother|%s\n' "$tmp/foreign"
                    elif [[ ${*: -1} == container495 ]]; then
                        case "${*: -2:1}" in *Name*) printf '/ospos495_test_clean_1\n' ;; *) printf '%s\n' "$tmp/original" ;; esac
                    else return 1; fi ;;
                rm) printf '%s\n' "${*: -1}" >> "$tmp/removed"; [[ ${*: -1} == container495 ]] && touch "$tmp/down-removed" ;;
            esac ;;
        network|volume)
            # Like Podman, only the container listing knows -a.
            if [[ ${2:-} == ls ]]; then
                [[ " $* " != *" -a"* ]] || return 125
                [[ ! -f $tmp/removed-$1 ]] && printf '%s495\n' "$1"
                return 0
            fi
            if [[ ${2:-} == rm ]]; then : > "$tmp/removed-$1"; return 0; fi ;;
    esac
}

# Replaces external build and database setup while retaining the command orchestration.
prepare_caches() { :; }
check_names() { :; }
real_make_copy=$(declare -f make_copy)
make_copy() { :; }
start_test_db() { [[ $behavior != setup ]] || return 1; printf 'created\n' >> "$tmp/db-starts"; }

# Exercises the real copy function against tiny folders without changing the suite's stub.
test_real_make_copy() {
    local base="$tmp/real-copy" destination_inode output status
    state="$base/state"; cache="$base/cache"; source_copy="$base/source"; asset_hash=fixture
    mkdir -p "$source_copy/app/Views/partial" "$source_copy/public/images" "$source_copy/public/resources" "$source_copy/writable" "$cache/assets-fixture/menubar" "$cache/assets-fixture/resources" "$state/copies/shop/app/Views/partial" "$state/copies/shop/public/resources"
    printf 'href="resources/old.css"\n' > "$state/copies/shop/app/Views/partial/header_assets.php"
    cp "$state/copies/shop/app/Views/partial/header_assets.php" "$source_copy/app/Views/partial/header_assets.php"
    printf old > "$state/copies/shop/public/resources/old.css"
    printf keep > "$state/copies/shop/.env"
    printf 'href="resources/new.css"\n' > "$cache/assets-fixture/header_assets.php"
    printf new > "$cache/assets-fixture/resources/new.css"
    printf icon > "$cache/assets-fixture/menubar/icon.svg"
    touch -r "$cache/assets-fixture/header_assets.php" "$source_copy/app/Views/partial/header_assets.php" "$state/copies/shop/app/Views/partial/header_assets.php"
    destination_inode=$(stat -c %i "$state/copies/shop")
    eval "$real_make_copy"
    if output=$(make_copy shop 2>&1); then status=0; else status=$?; fi
    assert '[[ $status == 0 && -f $state/copies/shop/public/resources/new.css && ! -e $state/copies/shop/public/resources/old.css ]]' "real shop copy refreshes a same-size same-time header ($output)"
    assert '[[ $(stat -c %i "$state/copies/shop") == "$destination_inode" && $(cat "$state/copies/shop/.env") == keep ]]' 'real shop copy keeps its folder and .env'

    printf 'src="resources/missing.js"\n' > "$cache/assets-fixture/header_assets.php"
    if output=$(make_copy shop 2>&1); then status=0; else status=$?; fi
    assert '[[ $status == 1 && "$output" == *missing.js* ]]' 'missing resource fails with its name'
    assert '[[ -f $state/copies/shop/public/resources/new.css ]] && grep -q new.css "$state/copies/shop/app/Views/partial/header_assets.php"' 'a wrong build leaves the running shop as it was'
    printf '<link href="https://example.test/resources/remote.css">\n' > "$cache/assets-fixture/header_assets.php"
    if output=$(make_copy shop 2>&1); then status=0; else status=$?; fi
    assert '[[ $status == 1 && "$output" == *"No resource links found"* ]]' 'header without resource links fails'
    make_copy() { :; }
}

# Simulates a PHPUnit mode, checking slot lifetime and optionally overlapping peers.
run_mode() {
    local mode=$1 active
    [[ $behavior != lost ]] || return 0
    if [[ $behavior == malformed ]]; then printf '%s|PASS\n' "$mode" > "$current_log/$mode.result"; return 0; fi
    if [[ $filter == no-match ]]; then printf '%s|INCOMPLETE|0|0|0|0|1|zero-tests\n' "$mode" > "$current_log/$mode.result"; return 0; fi
    if [[ $behavior == overlap ]]; then
        exec {count_fd}>"$tmp/count.lock"
        flock -x "$count_fd"
        active=$(cat "$tmp/active" 2>/dev/null || echo 0)
        active=$((active + 1)); printf '%s\n' "$active" > "$tmp/active"
        (( active > 1 )) && printf yes > "$tmp/overlap"
        flock -u "$count_fd"; exec {count_fd}>&-
    fi
    if ! flock -n "$cache/phpunit-$local_slot.lock" true; then printf yes > "$tmp/slot-held"; fi
    sleep 0.15
    if [[ $behavior == overlap ]]; then
        exec {count_fd}>"$tmp/count.lock"; flock -x "$count_fd"
        active=$(cat "$tmp/active"); printf '%s\n' "$((active - 1))" > "$tmp/active"
        flock -u "$count_fd"; exec {count_fd}>&-
    fi
    if [[ $behavior == crash ]]; then printf '%s|PASS|1|0|0|0|1|done\n' "$mode" > "$current_log/$mode.result"; return 9; fi
    if [[ $behavior == failure ]]; then printf '%s|FAIL|1|0|0|1|1|done\n' "$mode" > "$current_log/$mode.result"; printf '%s\tTests\\NewTest::testNew\tNew problem\n' "$mode" >> "$current_log/new.tsv"
    else printf '%s|PASS|1|0|0|0|1|done\n' "$mode" > "$current_log/$mode.result"; fi
}

# Checks a condition and stops with a named failure.
assert() { eval "$1" || { printf 'FAIL %s\n' "$2" >&2; exit 1; }; passed=$((passed + 1)); }

test_real_make_copy

# Runs event classification and returns its per-mode result line.
classify() {
    local mode=$1 events_file=$2 rc=$3
    awk -f "$root/tools/ospos-test/classify.awk" "$events_file" > "$tmp/summary"
    current_log="$tmp/class-$mode"; mkdir -p "$current_log"; : > "$current_log/new.tsv"; : > "$current_log/known.tsv"
    classify_result "$mode" "$tmp/summary" "$rc" 1 "$events_file"
    cat "$current_log/$mode.result"
}

# Validates real event fragments, classification conditions, and known-failure matching.
pass_result=$(classify clean "$root/tests/fixtures/ospos-test-pass.events" 0)
assert '[[ "$pass_result" == "clean|PASS|2|0|0|0|1|done" ]]' 'clean pass fixture'
none_result=$(classify none "$root/tests/fixtures/ospos-test-none.events" 2)
assert '[[ "$none_result" == "none|PASS|1|0|2|0|1|done" ]]' 'none error and risky known separately'
seeded_result=$(classify seeded "$root/tests/fixtures/ospos-test-seeded.events" 2)
assert '[[ "$seeded_result" == "seeded|PASS|2|0|2|0|1|done" ]]' 'seeded known failures'
cat > "$tmp/warning.events" <<'EVENTS'
Test Runner Execution Started (1 test)
Test Preparation Started (Tests\ExampleTest::testWarning)
Test Triggered PHP Warning (Tests\ExampleTest::testWarning) in /app/tests/ExampleTest.php:10
sample warning text
Test Passed (Tests\ExampleTest::testWarning)
Test Finished (Tests\ExampleTest::testWarning)
Test Runner Execution Finished
PHPUnit Finished (Shell Exit Code: 1)
EVENTS
warning_summary=$(awk -f "$root/tools/ospos-test/classify.awk" "$tmp/warning.events")
IFS=$'\t' read -r summary_tag summary_announced summary_finished summary_skipped summary_reasons summary_ended summary_exit <<< "$(tail -n 1 <<< "$warning_summary")"
assert '[[ "$summary_announced" == 1 && "$summary_finished" == 1 && "$summary_reasons" == 1 && "$summary_ended" == 1 && "$summary_exit" == 1 ]]' 'warning is retained alongside a passing outcome'

cat > "$tmp/changed-message.events" <<'EVENTS'
Test Runner Execution Started (1 test)
Test Preparation Started (Tests\PrintSlipsTest::testPeriodFiguresAndSlipUseTheSameReportData)
Test Errored (Tests\PrintSlipsTest::testPeriodFiguresAndSlipUseTheSameReportData)
Other error instead
Test Runner Execution Finished
PHPUnit Finished (Shell Exit Code: 2)
EVENTS
changed=$(classify none "$tmp/changed-message.events" 2)
assert '[[ "$changed" == *"|FAIL|"* ]]' 'same test with another message is new'

cat > "$tmp/other-test.events" <<'EVENTS'
Test Runner Execution Started (1 test)
Test Preparation Started (Tests\PrintSlipsTest::testOther)
Test Errored (Tests\PrintSlipsTest::testOther)
Unable to connect to the database.
Test Runner Execution Finished
PHPUnit Finished (Shell Exit Code: 2)
EVENTS
other=$(classify none "$tmp/other-test.events" 2)
assert '[[ "$other" == *"|FAIL|"* ]]' 'another test in same file is new'

cat > "$tmp/masked.events" <<'EVENTS'
Test Runner Execution Started (1 test)
Test Preparation Started (Tests\PrintSlipsTest::testPeriodFiguresAndSlipUseTheSameReportData)
Test Errored (Tests\PrintSlipsTest::testPeriodFiguresAndSlipUseTheSameReportData)
A completely new error
Test Considered Risky (Tests\PrintSlipsTest::testPeriodFiguresAndSlipUseTheSameReportData)
Test code or tested code did not close its own output buffers
Test Runner Execution Finished
PHPUnit Finished (Shell Exit Code: 2)
EVENTS
masked=$(classify none "$tmp/masked.events" 2)
assert '[[ "$masked" == *"|FAIL|1|0|1|1|"* ]]' 'known risky message does not hide a new error of the same test'

cat > "$tmp/class-error.events" <<'EVENTS'
Test Runner Execution Started (2 tests)
Test Errored (Tests\PrintSlipsTest::testPeriodFiguresAndSlipUseTheSameReportData)
Unable to connect to the database.
Test Passed (Tests\ExampleTest::testOne)
Test Triggered PHP Warning (Tests\ExampleTest::testOne) in /app/app/Example.php:12
Undefined variable $x
After Last Test Method Errored (Tests\ExampleTest::tearDownAfterClass)
Could not clean up
Test Runner Execution Finished
PHPUnit Finished (Shell Exit Code: 2)
EVENTS
class_error=$(classify none "$tmp/class-error.events" 2)
assert '[[ "$class_error" == *"|FAIL|2|0|1|2|"* ]]' 'class errors and PHP warnings are new beside a known failure'
assert 'awk -f "$root/tools/ospos-test/classify.awk" "$tmp/class-error.events" | grep -Fq $'"'"'warning\tTests\\ExampleTest::testOne\tUndefined variable $x'"'"'' 'warning keeps the plain test id'

cat > "$tmp/skips.events" <<'EVENTS'
Test Runner Execution Started (1 test)
Test Preparation Started (Tests\ExampleTest::testSkip)
Test Skipped (Tests\ExampleTest::testSkip)
The test database is unavailable: connection refused
Test Runner Execution Finished
PHPUnit Finished (Shell Exit Code: 0)
EVENTS
skip_none=$(classify none "$tmp/skips.events" 0)
assert '[[ "$skip_none" == *"|PASS|"* ]]' 'database skip is normal in none mode'
skip_clean=$(classify clean "$tmp/skips.events" 0)
assert '[[ "$skip_clean" == *"|FAIL|"* ]]' 'skip in clean mode is a failure'

cat > "$tmp/cut.events" <<'EVENTS'
Test Runner Execution Started (2 tests)
Test Preparation Started (Tests\ExampleTest::testOne)
Test Passed (Tests\ExampleTest::testOne)
EVENTS
cut_summary=$(awk -f "$root/tools/ospos-test/classify.awk" "$tmp/cut.events")
assert '[[ "$cut_summary" == *missing ]]' 'cut off log'
cut_result=$(classify clean "$tmp/cut.events" 0)
assert '[[ "$cut_result" == *"|INCOMPLETE|"* ]]' 'cut off log exits incomplete'

cat > "$tmp/twice.events" <<'EVENTS'
Test Runner Execution Started (2 tests)
Test Failed (Tests\ExampleTest::testOne)
Wrong value
Test Failed (Tests\ExampleTest::testOne)
Wrong value in tearDown
Test Runner Execution Finished
PHPUnit Finished (Shell Exit Code: 1)
EVENTS
twice=$(classify clean "$tmp/twice.events" 1)
assert '[[ "$twice" == *"|INCOMPLETE|"* ]]' 'two outcomes of one test do not cover a missing test'

cat > "$tmp/price.events" <<'EVENTS'
Test Runner Execution Started (1 test)
Test Preparation Started (Tests\ShopMergeLineDatabaseTest::testScanAfterPriceEditStartsNewLine)
Test Failed (Tests\ShopMergeLineDatabaseTest::testScanAfterPriceEditStartsNewLine)
Failed asserting that 131.08 is identical to 28.0.
Test Runner Execution Finished
PHPUnit Finished (Shell Exit Code: 1)
EVENTS
price=$(classify seeded "$tmp/price.events" 1)
assert '[[ "$price" == *"|FAIL|"* ]]' 'another wrong price is not the known one'

cat > "$tmp/other-id.events" <<'EVENTS'
Test Runner Execution Started (1 test)
Test Preparation Started (Tests\ExampleTest::testTwo)
Test Passed (Tests\ExampleTest::testThree)
Test Runner Execution Finished
PHPUnit Finished (Shell Exit Code: 0)
EVENTS
other_id=$(classify clean "$tmp/other-id.events" 0)
assert '[[ "$other_id" == *"|INCOMPLETE|"* ]]' 'started test without a result is missing'

cat > "$tmp/mismatch.events" <<'EVENTS'
Test Runner Execution Started (1 test)
Test Preparation Started (Tests\ExampleTest::testOne)
Test Passed (Tests\ExampleTest::testOne)
Test Runner Execution Finished
PHPUnit Finished (Shell Exit Code: 0)
EVENTS
mismatch=$(classify clean "$tmp/mismatch.events" 1)
assert '[[ "$mismatch" == *"|INCOMPLETE|"* ]]' 'container and PHPUnit exit mismatch'

cat > "$tmp/zero.events" <<'EVENTS'
Test Suite Loaded (0 tests)
Test Runner Execution Started (0 tests)
Test Runner Execution Finished
PHPUnit Finished (Shell Exit Code: 0)
EVENTS
zero=$(classify clean "$tmp/zero.events" 0)
assert '[[ "$zero" == *"|INCOMPLETE|"* ]]' 'zero tests are incomplete'

cat > "$tmp/unexplained.events" <<'EVENTS'
Test Runner Execution Started (1 test)
Test Preparation Started (Tests\ExampleTest::testOne)
Test Passed (Tests\ExampleTest::testOne)
Test Runner Execution Finished
PHPUnit Finished (Shell Exit Code: 1)
EVENTS
unexplained=$(classify clean "$tmp/unexplained.events" 1)
assert '[[ "$unexplained" == *"|FAIL|"* ]]' 'unexplained nonzero exit'

# Tests script-level results, setup errors, overlap, and held slot descriptors with stubbed Docker.
behavior=lost
if output=$(test_command --mode none); then status=0; else status=$?; fi
assert '[[ $status == 2 && "$output" == *INCOMPLETE* ]]' 'lost mode result is incomplete'
behavior=malformed
if output=$(test_command --mode none); then status=0; else status=$?; fi
assert '[[ $status == 2 && "$output" == *INCOMPLETE* ]]' 'malformed mode result is incomplete'
behavior=crash
if output=$(test_command --mode none 2>&1); then status=0; else status=$?; fi
assert '[[ $status == 2 && "$output" == *INCOMPLETE* && "$output" != *PASS* ]]' 'worker that dies after writing PASS is incomplete'
behavior=stuck
if output=$(sleep() { :; }; test_command --mode none 2>&1); then status=0; else status=$?; fi
assert '[[ $status == 3 && "$output" != *PASS* ]]' 'failed cleanup is not a pass'
behavior=setup
if test_command --mode clean >/dev/null 2>&1; then status=0; else status=$?; fi
assert "[[ $status == 3 ]]" 'setup failure exits 3'
behavior=failure
if test_command --mode none >/dev/null; then status=0; else status=$?; fi
assert "[[ $status == 1 ]]" 'new failure exits 1'
behavior=overlap
: > "$tmp/db-starts"; : > "$tmp/slot-held"; : > "$tmp/overlap"
if output=$(test_command --mode all tests/fixtures/ospos-test-pass.events); then status=0; else status=$?; fi
assert '[[ $status == 0 && "$output" == *none* && "$output" == *clean* && "$output" == *seeded* ]]' 'explicit all with files runs all modes'
assert "[[ -s $tmp/overlap ]]" 'modes overlap in parallel'
assert "[[ -s $tmp/slot-held ]]" 'slot is held for the entire PHPUnit run'
assert "[[ $(wc -l < "$tmp/db-starts") -eq 1 ]]" 'shared test database starts once'
behavior=normal
if output=$(test_command --filter no-match); then status=0; else status=$?; fi
assert '[[ $status == 2 && "$output" == *INCOMPLETE* && "$output" == *clean* && "$output" != *seeded* ]]' 'filter matching nothing is incomplete and defaults to clean'

# Exercises portable cache hashes for content, paths, and generated menubar output.
mkdir -p "$tmp/work-a/public/css" "$tmp/work-a/public/images/menubar" "$tmp/work-b/public/css" "$tmp/work-b/public/images/menubar"
printf 'body{}\n' > "$tmp/work-a/public/css/main.css"; cp "$tmp/work-a/public/css/main.css" "$tmp/work-b/public/css/main.css"
hash_a=$(hash_inputs "$tmp/work-a/public/css"); hash_b=$(hash_inputs "$tmp/work-b/public/css")
assert '[[ "$hash_a" == "$hash_b" ]]' 'same source hash across worktree paths'
printf 'body{color:red}\n' > "$tmp/work-b/public/css/main.css"
hash_changed=$(hash_inputs "$tmp/work-b/public/css")
assert '[[ "$hash_changed" != "$hash_a" ]]' 'changed CSS changes hash'
printf 'icon' > "$tmp/work-a/public/images/menubar/new.svg"
hash_menubar=$(hash_inputs "$tmp/work-a/public/images/menubar")
hash_menubar_other=$(hash_inputs "$tmp/work-b/public/images/menubar")
assert '[[ "$hash_menubar" == "$hash_menubar_other" ]]' 'generated menubar does not change hash'

# Confirms down uses the exact project label and the worktree recorded on its resources.
original="$tmp/original/build/ospos-test/ospos495"
mkdir -p "$original/copies"; touch "$original/copies/source.php" "$original/encryption.key" "$original/port"
worktree="$tmp/other-worktree"; record="$tmp/record"; printf '%s\n' "$tmp/original" > "$record"
down_output=$(down_command)
assert '[[ "$down_output" == *"Removed container ospos495_test_clean_1"* ]]' 'down removes exact project label'
assert '[[ -f $tmp/removed-network && -f $tmp/removed-volume ]]' 'down removes networks and volumes'
assert 'grep -Fq "label=osposleb.test-project=ospos495" "$tmp/filters"' 'down filters the exact project label'
assert "[[ ! -e $original/copies && ! -e $original/encryption.key && ! -e $original/port ]]" 'down cleans state from another worktree'
assert '[[ ! -e $record ]]' 'down frees the project name'
printf '%s\n' "$tmp" > "$record"
if (claim_project >/dev/null 2>&1); then status=0; else status=$?; fi
assert "[[ $status == 3 ]]" 'project of another worktree is refused'

# Checks malformed known records and path validation.
if bash "$root/tools/ospos-test.sh" invalid test >/dev/null 2>&1; then status=0; else status=$?; fi
assert "[[ $status == 64 ]]" 'invalid project is rejected'
if (source "$root/tools/ospos-test.sh"; worktree="$root"; test_command --mode clean ../outside.php >/dev/null 2>&1); then status=0; else status=$?; fi
assert "[[ $status == 64 ]]" 'paths outside tests are rejected'
if (source "$root/tools/ospos-test.sh"; worktree="$root"; test_command --mode clean tests/../tools/ospos-test.sh >/dev/null 2>&1); then status=0; else status=$?; fi
assert "[[ $status == 64 ]]" 'test path traversal outside tests is rejected'
mkdir -p "$tmp/bad/tests"; printf 'clean\tbad\n' > "$tmp/bad/tests/known-failures.tsv"
if (known_list="$tmp/bad/tests/known-failures.tsv"; load_known >/dev/null 2>&1); then status=0; else status=$?; fi
assert "[[ $status == 64 ]]" 'malformed known failure list is rejected'
behavior=foreign
if (check_named_object container ospos495_ospos_1 >/dev/null 2>&1); then status=0; else status=$?; fi
assert "[[ $status == 3 ]]" 'foreign container with project name is refused'
known_valid=$(awk -F '\t' '$0 !~ /^#/ && NF != 5 { bad=1 } END { print bad ? "no" : "yes" }' "$root/tests/known-failures.tsv")
assert '[[ "$known_valid" == yes ]]' 'known failure list has five columns'

printf 'Passed %s ospos-test script checks.\n' "$passed"
