"""Combines one named set of performance results into grouped tables."""
import argparse
import json
import tempfile
from collections import defaultdict
from pathlib import Path
from statistics import median

from common import HERE, RESULTS, safe_name, write_json


def percentile(samples):
    """Returns nearest-rank p95, or maximum for fewer than twenty samples."""
    values = sorted(float(value) for value in samples)
    if not values:
        return None
    rank = len(values) if len(values) < 20 else (len(values) * 95 + 99) // 100
    return values[rank - 1]


def data_label(value):
    """Formats data-size counts for a report group."""
    if isinstance(value, dict):
        return ", ".join(f"{key}={value[key]}" for key in sorted(value))
    return str(value if value is not None else "not recorded")


def action_row(action, limits):
    """Builds a report row, retaining failure-only actions and correctness faults."""
    samples = [float(v) for v in action.get("samples", []) if isinstance(v, (int, float))]
    failures = action.get("failures", [])
    attempts = int(action.get("attempts", len(samples) + len(failures)))
    failed = len(failures)
    kind = str(action.get("kind", "page")).lower()
    p95 = percentile(samples)
    band = "not measured" if p95 is None else classify(kind, p95, limits)
    if attempts and failed / attempts > .05 or attempts and failed == attempts:
        band = "stops working"
    correctness = action.get("correctness")
    if isinstance(correctness, dict) and correctness_failed(correctness):
        band = "stops working"
    details = "; ".join(f"{failure.get('status', '?')}: {failure.get('reason', 'failed')} ({failure.get('seconds') or 0:.2f}s)" for failure in failures if isinstance(failure, dict))
    return {"name": str(action.get("name", "unnamed")), "kind": kind, "samples": samples, "median": median(samples) if samples else None, "p95": p95, "attempts": attempts, "failed": failed, "failure_details": details, "band": band, "script_error": action.get("script_error"), "correctness": correctness}


def correctness_failed(result):
    """Returns whether a reconciliation contains any discrepancy count."""
    return any(result.get(key) for key in (
        "lost", "doubled", "wrong", "ambiguous", "untracked", "not_saved",
    ))


def classify(kind, seconds, limits):
    """Assigns a timing band using the configured kind thresholds."""
    good, stop = limits.get(kind, limits.get("page", [2, 5]))
    return "comfortable" if seconds <= good else "slow" if seconds <= stop else "stops working"


def read_results(selected):
    """Yields only valid result records belonging to the selected set."""
    for path in sorted(RESULTS.glob("*.json")):
        if path.name == "limits.json":
            continue
        try:
            value = json.loads(path.read_text(encoding="utf8"))
        except (OSError, json.JSONDecodeError):
            continue
        if isinstance(value, dict) and value.get("set", "trial") == selected and isinstance(value.get("actions"), list):
            yield path, value


def make_report(selected="trial"):
    """Writes one table for each data size, profile, and settings combination."""
    selected = safe_name(selected)
    limits = json.loads((HERE / "limits.json").read_text(encoding="utf8"))
    groups, script_errors = defaultdict(list), []
    for path, value in read_results(selected):
        settings = json.dumps(value.get("settings", {}), sort_keys=True, separators=(",", ":"))
        slow = str(value.get("slow", value.get("slow_factor", "not recorded")))
        group_base = (data_label(value.get("data_size")), str(value.get("profile", "not recorded")), settings, slow)
        sources = ((step, step["actions"]) for step in value["steps"]) if value.get("steps") else [(None, value["actions"])]
        for step, actions in sources:
            for action in actions:
                row = action_row({**action, "correctness": step["correctness"]} if step else action, limits)
                if row["script_error"]:
                    row["band"] = "stops working"
                    script_errors.append((path.name, row["name"], row["script_error"]))
                row["source"] = path.name
                if step:
                    row["name"] += f" ({step['registers']} registers, {step['receivers']} receivers, {step['pause']} pauses)"
                layout = action.get("layout", value.get("settings", {}).get("till_layout"))
                group = (*group_base,)
                groups[group].append({**row, "name": f"{row['name']} [{layout}]" if layout else row["name"]})
    lines = [f"# Performance results: set {selected}", "", "P95 uses the maximum when fewer than twenty successful samples exist. Failure counts use all attempts; above 5% failed, or all failed, means ‘stops working’.", ""]
    if not groups:
        lines.append("No compatible result JSON files were found for this set.")
    for (size, profile, settings, slow), rows in sorted(groups.items()):
        lines += [f"## Data size: {size} | Profile: {profile} | Settings: `{settings}` | Slow factor: {slow}", "", "| Action | Kind | Median (s) | P95 (s) | Attempts | Failures | Failure details | Band | Result file |", "|---|---|---:|---:|---:|---:|---|---|---|"]
        for row in sorted(rows, key=lambda item: (item["kind"], item["name"], item["source"])):
            med = "—" if row["median"] is None else f"{row['median']:.3f}"
            p95 = "—" if row["p95"] is None else f"{row['p95']:.3f}"
            lines.append(f"| {row['name']} | {row['kind']} | {med} | {p95} | {row['attempts']} | {row['failed']} | {row.get('failure_details', '')} | {row['band']} | {row['source']} |")
        lines.append("")
    rows = [row for group in groups.values() for row in group if row["p95"] is not None]
    lines += ["## Slowest actions", ""]
    lines.extend(f"- {r['name']}: {r['p95']:.3f}s p95, {r['band']}, {r['source']}" for r in sorted(rows, key=lambda item: item["p95"], reverse=True)[:10])
    if not rows:
        lines.append("No measured actions are available.")
    lines += ["", "## Script errors", ""]
    lines.extend(f"- {file}: {name}: {error}" for file, name, error in script_errors)
    if not script_errors:
        lines.append("None.")
    output = RESULTS / f"report-{selected}.md"
    output.write_text("\n".join(lines) + "\n", encoding="utf8")
    print(f"report: set={selected} {sum(map(len, groups.values()))} actions, {len(script_errors)} script errors -> {output}")


def self_test():
    """Checks list-shaped discrepancies and per-step results without duration rows."""
    limits = {"scan": [.5, 2]}
    assert action_row({"name": "http", "kind": "scan", "samples": [.2], "attempts": 2, "failures": [{"status": 500}]}, limits)["band"] == "stops working"
    assert action_row({"name": "all bad", "kind": "scan", "samples": [], "attempts": 1, "failures": [{"status": 500}]}, limits)["band"] == "stops working"
    assert action_row({"name": "correctness", "kind": "scan", "samples": [.1], "attempts": 1, "failures": [], "correctness": {"lost": 1}}, limits)["band"] == "stops working"
    assert action_row({"name": "untracked", "kind": "scan", "samples": [.1], "correctness": {"untracked": [42]}}, limits)["band"] == "stops working"
    assert correctness_failed({"not_saved": 1})
    assert not correctness_failed({"untracked": []})
    global RESULTS, HERE
    old_results, old_here = RESULTS, HERE
    try:
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            RESULTS, HERE = root, root
            (root / "limits.json").write_text(json.dumps(limits), encoding="utf8")
            (root / "clean.json").write_text(json.dumps({
                "set": "test", "actions": [{"name": "pooled", "kind": "scan", "samples": [.1], "attempts": 1}],
                "slow": "4x", "settings": {}, "steps": [
                    {"registers": 1, "receivers": 0, "pause": "none", "correctness": {}, "actions": [{"name": "scan", "kind": "scan", "samples": [.1], "attempts": 1}]},
                    {"registers": 16, "receivers": 0, "pause": "none", "correctness": {"not_saved": 1}, "actions": [{"name": "scan", "kind": "scan", "samples": [.1], "attempts": 1}]},
                ],
            }), encoding="utf8")
            make_report("test")
            rendered = (root / "report-test.md").read_text(encoding="utf8")
            assert "Slow factor: 4x" in rendered
            assert "scan (1 registers, 0 receivers, none pauses)" in rendered
            assert "scan (16 registers, 0 receivers, none pauses)" in rendered
            assert "load step" not in rendered
            failed_line = next(line for line in rendered.splitlines() if "16 registers" in line)
            assert failed_line.endswith("stops working | clean.json |")
    finally:
        RESULTS, HERE = old_results, old_here


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--set", default="trial")
    parser.add_argument("--self-test", action="store_true")
    args = parser.parse_args()
    if args.self_test:
        self_test()
        print("report self-test passed")
    else:
        make_report(args.set)
