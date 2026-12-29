// Writes checklist.json from the files in build/. Expected values are frozen there; the run only reads that file.
import fs from "node:fs"; import path from "node:path"; import { HERE, readSettings, setting } from "./lib/shop.mjs"; import { checks } from "./build/kit.mjs"; import { ACTIONS, READERS } from "./lib/actions.mjs"; import { money } from "./build/money.mjs";
// The expected amounts are worked out for these settings only.
for (const [key, value] of Object.entries({ lbp_exchange_rate: "90000", default_tax_1_rate: "11", tax_included: "1", max_discount_percent: "20" })) if (readSettings().find((s) => s.key === key)?.value !== value) throw new Error(`${key} is not ${value}: change build/ to the new value first, then this line`);
money(); for (const f of ["work.mjs"]) { const p = path.join(HERE, "build", f); if (fs.existsSync(p)) for (const run of Object.values(await import(p))) if (typeof run === "function") run(); }
for (const c of checks) for (const s of c.steps) if (s[0] === "expect" ? !READERS[s[1]] : !ACTIONS[s[0]]) throw new Error(`${c.id}: unknown step ${s.slice(0, 2)}`);
checks.sort((a, b) => a.priority - b.priority); fs.writeFileSync(path.join(HERE, "checklist.json"), `${JSON.stringify({ version: [setting("QA_IMAGE"), setting("QA_COMMIT")], checks }, null, 1)}\n`);
const by = {}; for (const c of checks) by[c.area] = (by[c.area] ?? 0) + 1; console.log(checks.length, by, checks.reduce((n, c) => n + c.steps.filter((s) => s[0] === "expect").length, 0), "expected values");
// The same list for a person to read.
const areas = [...new Set(checks.map((c) => c.area))];
fs.writeFileSync(path.join(HERE, "checklist.md"), `# Checklist\n\nWritten by build-checklist.mjs from build/. Do not edit by hand.\n\n${areas.map((a) => `## ${a}\n\n${checks.filter((c) => c.area === a).map((c) => `### ${c.id} ${c.title}\n\n- Issues: ${c.issues.map((i) => `#${i}`).join(" ") || "none"}. Correct because: ${c.source}\n- Who: ${c.user} (${c.permission}). Settings changed: ${JSON.stringify(c.settings)}. Checked by: ${c.how}. Priority ${c.priority}\n${c.look ? `- Look: ${c.look}\n` : ""}${c.words.map((w, i) => `${i + 1}. ${w}`).join("\n")}\n`).join("\n")}`).join("\n")}`);
