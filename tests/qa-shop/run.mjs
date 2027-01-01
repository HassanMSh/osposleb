// Runs the frozen checklist against the test shops. It never decides what is right: checklist.json does.
// node run.mjs [--lanes a,b,c] [--area till] [--id S-001,S-002] [--part client] [--failed] [--fresh] [--prove] [--name results-folder]
import fs from "node:fs"; import path from "node:path";
import { Shop, launch, HERE, readSettings } from "./lib/shop.mjs"; import { ACTIONS, READERS } from "./lib/actions.mjs";
const args = process.argv.slice(2); const opt = (n, d = "") => (args.includes(`--${n}`) ? args[args.indexOf(`--${n}`) + 1] : d); const flag = (n) => args.includes(`--${n}`);
if (!/^[\w-]+$/.test(opt("name", "run"))) throw new Error("--name takes letters, digits, - and _ only");
const out = path.join(HERE, "results", opt("name", "run")); const file = path.join(out, "results.jsonl"); const shots = path.join(out, "shots");
if (flag("fresh")) fs.rmSync(out, { recursive: true, force: true }); fs.mkdirSync(shots, { recursive: true });
const all = JSON.parse(fs.readFileSync(path.join(HERE, "checklist.json"), "utf8")).checks;
const settingsMark = readSettings().map((s) => `${s.key}=${s.value}`).join("\n");

/** Newest result of every check, so a stopped run goes on where it stopped. */
function latest() { const m = new Map(); if (fs.existsSync(file)) for (const l of fs.readFileSync(file, "utf8").split("\n").filter(Boolean)) { const r = JSON.parse(l); m.set(r.id, r); } return m; }
const done = latest(); const ids = opt("id") ? opt("id").split(",") : null;
let list = all.filter((c) => (!ids || ids.includes(c.id)) && (!opt("area") || opt("area").split(",").includes(c.area)) && (!opt("part") || c.part === opt("part")));
if (flag("failed")) list = list.filter((c) => ["failed", "blocked"].includes(done.get(c.id)?.result)); else if (!ids) list = list.filter((c) => !done.has(c.id));
if (opt("limit")) list = list.slice(0, Number(opt("limit")));

function test(op, actual, value) {
    const a = String(actual);
    if (op === "is") return a === value; if (op === "has") return a.includes(value); if (op === "hasnt") return !a.includes(value) && !a.startsWith("(not on the page)");
    if (op === "match") return new RegExp(value).test(a); if (op === "near") return a !== "" && Math.abs(Number(a) - Number(value[0])) <= value[1] + 1e-9;
    throw new Error(`Unknown comparison ${op}`);
}
/** Turns an expected value into a wrong one, to prove that the check notices. */
function spoil(op, v) { return op === "near" ? [String(Number(v[0]) + 1000 + 3 * v[1]), v[1]] : op === "hasnt" ? "" : op === "match" ? "^never this$" : `${v} (wrong on purpose)`; }

async function runOne(shop, check) {
    const started = Date.now(); const r = { id: check.id, area: check.area, title: check.title, result: "passed", values: [], shots: [], steps: 0, at: new Date().toISOString(), lane: shop.lane };
    const c = { shop, page: null, sales: {}, memory: {}, saved: false, shoot: async (name) => { if (!c.page) return; const f = `${check.id}${name ? `-${name}` : ""}.png`; await c.page.screenshot({ path: path.join(shots, f), fullPage: true, timeout: 15000 }); if (!r.shots.includes(f)) r.shots.push(f); } };
    try {
        await shop.reset(check.settings);
        for (const step of check.steps) {
            if (step[0] === "expect") {
                const [, reader, a, op, value, why] = step; const want = flag("prove") ? spoil(op, value) : value; const actual = await READERS[reader](c, ...a); const ok = test(op, actual, want);
                r.values.push({ step: r.steps + 1, what: check.words[r.steps], ok, expected: op === "near" ? `${want[0]} ± ${want[1]}` : want, actual: String(actual).slice(0, 2000) }); if (!ok) { if (r.result !== "failed") await c.shoot("failed"); r.result = "failed"; } void why;
            } else await ACTIONS[step[0]](c, ...step.slice(1));
            r.steps += 1;
        }
    } catch (e) { r.result = r.result === "failed" ? "failed" : "blocked"; r.error = `Step ${r.steps + 1} (${check.words[r.steps]}): ${e.message.split("\n")[0].slice(0, 400)}`; }
    const problems = [...shop.sessions.values()].flatMap((s) => s.page.problems);
    if (problems.length) { r.problems = [...new Set(problems)].slice(0, 8); if (r.result === "passed") r.result = "failed"; }
    try { await c.shoot(""); } catch (e) { r.shotError = e.message.split("\n")[0]; }
    if (check.look && r.result === "passed") r.result = "needs a look";
    r.seconds = Math.round((Date.now() - started) / 100) / 10; return r;
}

if (!list.length) { console.log("Nothing to run."); process.exit(0); }
const lanes = opt("lanes", "a").split(","); const browser = await launch(); const queue = [...list]; const start = Date.now(); let n = 0;
console.log(`${list.length} checks on ${lanes.length} test shop(s)`);
await Promise.all(lanes.map(async (lane) => {
    const shop = new Shop(lane, browser); shop.prepare(settingsMark);
    while (queue.length) {
        const check = queue.shift(); const r = await runOne(shop, check);
        fs.appendFileSync(file, `${JSON.stringify(r)}\n`); n += 1;
        console.log(`${String(n).padStart(3)}/${list.length} ${r.result.toUpperCase().padEnd(12)} ${check.id} ${check.title} (${r.seconds} s)${r.error ? ` | ${r.error}` : ""}`);
        for (const v of r.values.filter((x) => !x.ok).slice(0, 4)) console.log(`      ${v.what} | got "${v.actual.slice(0, 160)}"`);
        if (r.problems) console.log(`      page problems: ${r.problems.join(" | ")}`);
    }
}));
await browser.close(); const now = latest(); const count = {}; for (const c of all) { const k = now.get(c.id)?.result ?? "not run"; count[k] = (count[k] ?? 0) + 1; }
console.log(`\nAfter ${Math.round((Date.now() - start) / 1000)} s: ${Object.entries(count).map(([k, v]) => `${v} ${k}`).join(", ")}`);
