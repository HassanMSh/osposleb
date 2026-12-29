// Puts the pictures of a run on contact sheets with one yes/no question per check, and records the answers.
// node sheets.mjs [--name run] [--all]               writes sheets/*.png and questions.tsv; --all also takes checks without a question
// node sheets.mjs [--name run] --answer U-till-ar=yes  or  --answer "U-till-ar=no:the total is cut"
import fs from "node:fs"; import path from "node:path"; import { HERE, launch } from "./lib/shop.mjs";
const args = process.argv.slice(2); const opt = (n, d) => (args.includes(`--${n}`) ? args[args.indexOf(`--${n}`) + 1] : d); const out = path.join(HERE, "results", opt("name", "run")); const file = path.join(out, "results.jsonl");
const checks = new Map(JSON.parse(fs.readFileSync(path.join(HERE, "checklist.json"), "utf8")).checks.map((c) => [c.id, c])); const last = new Map(); for (const l of fs.readFileSync(file, "utf8").split("\n").filter(Boolean)) { const r = JSON.parse(l); last.set(r.id, r); }
if (opt("answer")) {
    const [, id, yes, why] = opt("answer").match(/^([^=]+)=(yes|no)(?::(.*))?$/) ?? []; const r = last.get(id); if (!r || !yes) throw new Error("Use --answer ID=yes or --answer \"ID=no:reason\" for a check that has run"); if (yes === "no" && !why) throw new Error("A no needs a reason");
    const result = yes === "no" ? "failed" : r.result === "needs a look" ? "passed" : r.result; fs.appendFileSync(file, `${JSON.stringify({ ...r, result, looked: yes, lookNote: why ?? "" })}\n`); console.log(`${id}: ${result}`); process.exit(0);
}
const list = [...last.values()].filter((r) => (checks.get(r.id)?.look || args.includes("--all")) && r.shots.length && !r.looked); const dir = path.join(out, "sheets"); fs.rmSync(dir, { recursive: true, force: true }); fs.mkdirSync(dir, { recursive: true });
const browser = await launch(); const page = await browser.newPage({ viewport: { width: 1800, height: 1000 } }); const rows = [];
for (const r of list) {
    const html = `<body style="margin:12px;font:20px sans-serif;background:#ddd"><b>${r.id} ${r.title.replace(/</g, "&lt;")}</b><div style="display:flex;flex-wrap:wrap;gap:12px;margin-top:8px">${r.shots.filter((s) => r.shots.length === 1 || s !== `${r.id}.png` || !/^U-/.test(r.id)).map((s) => `<figure style="margin:0;background:#fff"><img src="data:image/png;base64,${fs.readFileSync(path.join(out, "shots", s)).toString("base64")}" style="max-width:${/phone/.test(s) ? 390 : 870}px;max-height:900px;display:block"><figcaption>${s}</figcaption></figure>`).join("")}</div></body>`;
    await page.setContent(html); await page.screenshot({ path: path.join(dir, `${r.id}.png`), fullPage: true }); rows.push(`${r.id}\tsheets/${r.id}.png\t${checks.get(r.id).look}\t${r.result}`);
}
await browser.close(); fs.writeFileSync(path.join(out, "questions.tsv"), `check\tpicture\tquestion\tresult so far\n${rows.join("\n")}\n`); console.log(`${rows.length} pictures to look at: ${path.join(out, "questions.tsv")}`);
