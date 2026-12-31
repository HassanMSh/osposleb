// Acts out a cashier's and a stock keeper's day through the browser, then checks the numbers (issue #369).
import fs from "node:fs/promises";
import path from "node:path";
import { spawnSync } from "node:child_process";
import { option, sql, one, money, cents, Run, launch, signIn, settle, beirutDate } from "./lib.mjs";
import {
    ITEMS,
    OFFERS,
    MERCHANTS,
    RECEIVINGS,
    SALES,
    DAY,
    STOCK_STEPS,
    COST,
    MERCHANT_TOTALS,
    RECEIVING_DAY,
} from "./expected.mjs";
import * as phases from "./phases.mjs";

const args = process.argv.slice(2);
const base = option(args, "--base", "http://127.0.0.1:18234").replace(/\/$/, "");
const db = option(args, "--mysql-container", "ospos369-mysql-1");
const app = option(args, "--app-container", "ospos369-ospos-1");
const until = option(args, "--until", "");
const stamp = new Date().toISOString().replace(/[:.]/g, "-");
const out = path.resolve(path.dirname(new URL(import.meta.url).pathname), "out", stamp);
await fs.mkdir(path.join(out, "screenshots"), { recursive: true });

const run = new Run(out);
const ctx = {
    base,
    db,
    app,
    run,
    sql: (q) => sql(db, q),
    one: (q) => one(db, q),
    money,
    cents,
    ids: {},
    expected: { ITEMS, OFFERS, MERCHANTS, RECEIVINGS, SALES, DAY, STOCK_STEPS, COST, MERCHANT_TOTALS, RECEIVING_DAY },
    today: beirutDate(0),
    clearCache() {
        spawnSync("docker", ["exec", app, "sh", "-c", "rm -rf /app/writable/cache/*"]);
    },
};

const browser = await launch();
try {
    // A fresh install has only the admin employee and no items, merchants, sales or receivings.
    const used = ctx.one(`SELECT (SELECT COUNT(*) FROM ospos_sales) + (SELECT COUNT(*) FROM ospos_items)
        + (SELECT COUNT(*) FROM ospos_suppliers) + (SELECT COUNT(*) FROM ospos_receivings)
        + (SELECT COUNT(*) FROM ospos_employees) - 1`);
    if (used !== "0")
        throw new Error("The database is not a fresh install. Run this only against a new throwaway shop.");
    phases.setup(ctx);
    ctx.ar = await signIn(browser, base, "cashier_ar", "pointofsale", run);
    // The setup named the shop in this database; the browser must see that name, or --base is another shop.
    if (!(await ctx.ar.locator("body").innerText()).includes("Cashier Day 369"))
        throw new Error("--base does not show the shop set up in --mysql-container. Stopping.");
    ctx.en = await signIn(browser, base, "cashier_en", "pointofsale", run);
    ctx.admin = await signIn(browser, base, "admin", "pointofsale", run);
    for (const [name, fn] of Object.entries(phases.ORDER)) {
        console.log(`\n=== ${name} ===`);
        try {
            await fn(ctx);
        } catch (error) {
            const page = ctx.current || ctx.ar;
            const shot = await run.screenshot(page, `error-${name}`);
            run.check(`${name} finished without an error`, "no error", error.message.split("\n")[0], () => false);
            run.note("error", `${name}: ${error.stack.split("\n").slice(0, 3).join(" | ")}`, shot);
        }
        for (const page of [ctx.ar, ctx.en, ctx.admin]) {
            while (page.errors.length) run.note("page error", page.errors.shift());
        }
        if (until && name === until) break;
    }
} finally {
    await run.write();
    await browser.close();
    console.log(`\nResults: ${out}`);
}
process.exitCode = run.rows.some((row) => row.result === "fail") ? 1 : 0;
