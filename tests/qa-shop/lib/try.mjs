// Tries steps from a file against lane a and prints every value. For writing checks, not for the run.
import fs from "node:fs"; import { Shop, launch } from "./shop.mjs"; import { ACTIONS, READERS } from "./actions.mjs";
const b = await launch(); const s = new Shop(process.env.LANE || "a", b); const out = process.argv[3] || "/tmp"; if (process.env.PREPARE) s.prepare();
for (const [name, steps] of Object.entries((await import(process.argv[2])).default)) {
    await s.reset(); const c = { shop: s, page: null, sales: {}, memory: {}, saved: false }; console.log(`\n### ${name}`);
    for (const st of steps) { const [a, ...r] = st; try { if (a === "?") console.log(`  ${JSON.stringify(r)} => ${String(await READERS[r[0]](c, ...r.slice(1))).slice(0, 1500)}`); else if (a === "shot" && c.page) await c.page.screenshot({ path: `${out}/${r[0]}.png`, fullPage: !!r[1] }); else await ACTIONS[a](c, ...r); } catch (e) { console.log(`  !! ${JSON.stringify(st)}: ${e.message.split("\n")[0].slice(0, 300)}`); await c.page?.screenshot({ path: `${out}/err.png` }).catch(() => {}); } }
    if (c.page?.problems.length) console.log("  problems", c.page.problems); if (c.page?.dialogs.length) console.log("  dialogs", c.page.dialogs);
}
await b.close();
