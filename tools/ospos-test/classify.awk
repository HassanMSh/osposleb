BEGIN { announced=0; finished=0; skipped=0; reasons=0; ended=0; reported="missing" }
# Emits one test outcome and any separate risky or warning records.
function emit() {
    if (id == "") return
    if (outcome != "") {
        finished++
        if (outcome == "skipped") skipped++
        if (outcome == "failed" || outcome == "errored" || outcome == "incomplete") {
            print outcome "\t" id "\t" first "\t" message
            reasons++
        }
        if (outcome == "skipped") print "skipped\t" id "\t" first "\t" message
    }
    if (risky || warning) {
        print (warning ? "warning" : "risky") "\t" id "\t" first "\t" message
        reasons++
    }
    id=""; outcome=""; first=""; message=""; risky=0; warning=0
}
# Stores message text until the next event line.
function append_message(line) {
    if (first == "") first=line
    gsub(/\t/, " ", line); gsub(/\r/, "", line)
    if (message == "") message=line; else message=message "\\n" line
}
/^Test (Suite Loaded|Runner Execution Started) \([0-9]+ tests?\)/ {
    n=$0; sub(/^.*\(/,"",n); sub(/ tests?\).*$/,"",n); announced=n+0
}
/^Test Preparation Started \(/ {
    emit(); id=$0; sub(/^Test Preparation Started \(/,"",id); sub(/\)[[:space:]]*$/,"",id); next
}
/^Test (Passed|Failed|Errored|Skipped|Marked Incomplete|Considered Risky|Triggered Warning|Triggered PHP Warning|Triggered PHPUnit Warning|Triggered Error|Triggered PHP Notice|Triggered Notice|Triggered Deprecation|Triggered PHP Deprecation|Triggered PHPUnit Deprecation) \(/ {
    testid=$0; sub(/^[^(]*\(/,"",testid); sub(/\)[[:space:]]*$/,"",testid)
    if (id == "") id=testid
    if ($0 ~ /^Test Passed/) outcome="passed"
    else if ($0 ~ /^Test Failed/) outcome="failed"
    else if ($0 ~ /^Test Errored/) outcome="errored"
    else if ($0 ~ /^Test Skipped/) outcome="skipped"
    else if ($0 ~ /^Test Marked Incomplete/) outcome="incomplete"
    else if ($0 ~ /^Test Considered Risky/) risky=1
    else if ($0 ~ /Triggered (PHPUnit )?Warning/ || $0 ~ /Triggered PHP Warning/) { warning=1; append_message($0); next }
    next
}
/^Test Runner Execution Finished/ { emit(); ended=1; next }
/^PHPUnit Finished \(Shell Exit Code: [0-9]+\)/ { reported=$0; sub(/^.*Code: /,"",reported); sub(/\).*$/,"",reported); next }
/^(Test Runner Triggered Warning|PHPUnit Warning|Before First Test Method Errored|Test Suite Skipped)/ { print "warning\t<runner>\t" $0 "\t" $0; reasons++; next }
/^[A-Za-z][A-Za-z ]* \(/ { emit(); next }
id != "" { append_message($0) }
END { emit(); printf "@summary\t%d\t%d\t%d\t%d\t%d\t%s\n", announced, finished, skipped, reasons, ended, reported }
