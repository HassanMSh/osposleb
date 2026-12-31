# Reads a PHPUnit 11.5 --log-events-text file. Prints one tab separated row per problem or skip
# (kind, test id, first message line, whole message), then one @summary row with the counts.
BEGIN { announced=0; finished=0; skipped=0; reasons=0; ended=0; reported="missing"; kind="" }
# Prints the open record. Every event keeps its own message, so a known one never covers another one.
function flush_record() {
    if (kind != "") print kind "\t" id "\t" first "\t" message
    kind=""; id=""; first=""; message=""
}
# Opens a record for the event on this line; its message is on the lines up to the next event.
function open_record(new_kind) {
    kind=new_kind
    id=$0; sub(/^[^(]*\(/, "", id); sub(/\) in [^ ]+:[0-9]+$/, "", id); sub(/\)[[:space:]]*$/, "", id)
    sub(/, (issue triggered by|suppressed using operator|ignored by).*$/, "", id)
    if (new_kind == "skipped") skipped++; else reasons++
}
# Counts a test once, by its id, however many outcomes PHPUnit reports for it.
function count_outcome(    test) {
    test=$0; sub(/^[^(]*\(/, "", test); sub(/\)[[:space:]]*$/, "", test)
    if (!(test in counted)) { counted[test]=1; finished++ }
}
# Tells whether the line starts a new event and is not part of a message.
function is_event(line) {
    return line ~ /^((Before First Test|Before Test|After Test|After Last Test|Pre Condition|Post Condition|Data Provider) Method (Called|Errored|Finished)|Test (Considered Risky|Errored|Failed|Finished|Marked Incomplete|Passed|Prepared|Skipped|Proxy Created|Stub Created) ?\(|Test Preparation (Started|Failed) \(|Test Printed Unexpected Output|Test Runner |Test Suite |Test Triggered |(Partial )?Mock Object Created|PHPUnit (Finished|Started) \(|Comparator Registered|Bootstrap Finished|Child Process (Started|Finished)|Extension (Loaded|Bootstrapped)|Event Facade Sealed)/
}
is_event($0) {
    flush_record()
    if ($0 ~ /^Test (Suite Loaded|Runner Execution Started) \([0-9]+ tests?\)/) { announced=$0; sub(/^[^(]*\(/, "", announced); announced+=0 }
    else if ($0 ~ /^Test Preparation Started \(/) { test=$0; sub(/^[^(]*\(/, "", test); sub(/\)[[:space:]]*$/, "", test); prepared[test]=1 }
    else if ($0 ~ /^Test Passed \(/) count_outcome()
    else if ($0 ~ /^Test Failed \(/) { count_outcome(); open_record("failed") }
    else if ($0 ~ /^Test Errored \(/) { count_outcome(); open_record("errored") }
    else if ($0 ~ /^Test Marked Incomplete \(/) { count_outcome(); open_record("incomplete") }
    else if ($0 ~ /^Test Skipped \(/) { count_outcome(); open_record("skipped") }
    else if ($0 ~ /^Test Considered Risky \(/) open_record("risky")
    else if ($0 ~ /^Test Triggered .*(Warning|Error) \(/ && $0 !~ /suppressed using operator|ignored by (baseline|test)/) open_record("warning")
    else if ($0 ~ /^(Before First|After Last) Test Method Errored/) open_record("errored")
    else if ($0 ~ /^Test (Preparation Failed|Suite Skipped|Runner Triggered Warning|Runner Execution Aborted)/) { open_record("runner"); first=$0; message=$0 }
    else if ($0 ~ /^Test Runner Execution Finished/) ended=1
    else if (ended && $0 ~ /^PHPUnit Finished \(Shell Exit Code: [0-9]+\)/) { reported=$0; sub(/^.*Code: /, "", reported); sub(/\).*$/, "", reported) }
    next
}
kind != "" {
    gsub(/\t/, " "); gsub(/\r/, "")
    if (first == "") first=$0
    message=(message == "") ? $0 : message "\\n" $0
}
# A test that was started and has no result counts as missing, whatever the other tests reported.
END { flush_record(); for (test in prepared) if (!(test in counted)) finished--; printf "@summary\t%d\t%d\t%d\t%d\t%d\t%s\n", announced, finished, skipped, reasons, ended, reported }
