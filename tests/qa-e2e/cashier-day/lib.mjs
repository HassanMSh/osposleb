// Small helpers for the cashier day run: browser sessions, SQL reads, money parsing and the result log.
import { chromium } from "playwright-core";
import { spawnSync } from "node:child_process";
import fs from "node:fs/promises";
import path from "node:path";

export function option(args, name, fallback) {
    const index = args.indexOf(name);
    return index >= 0 ? args[index + 1] : fallback;
}

/** Runs one SQL statement in the throwaway MySQL container and returns its rows as arrays. */
export function sql(container, query) {
    const result = spawnSync(
        "docker",
        [
            "exec",
            "-i",
            container,
            "mysql",
            "--default-character-set=utf8mb4",
            "-uroot",
            "-ppointofsale",
            "ospos",
            "-N",
            "-B",
        ],
        { input: query, encoding: "utf8", maxBuffer: 30 * 1024 * 1024 },
    );
    if (result.status !== 0) throw new Error(`SQL failed: ${result.stderr}`);
    return result.stdout
        .split("\n")
        .filter((line) => line !== "")
        .map((line) => line.split("\t"));
}

export function one(container, query) {
    const rows = sql(container, query);
    return rows.length ? rows[0][0] : null;
}

/** Parses "$1,234.56", "1,234,000 LL", "-$1.51" or Arabic digits into a number. */
export function money(text) {
    if (text === null || text === undefined) return null;
    const western = String(text)
        .replace(/[٠-٩]/g, (d) => String("٠١٢٣٤٥٦٧٨٩".indexOf(d)))
        .replace(/[٫]/g, ".")
        .replace(/[٬]/g, ",")
        .replace(/−/g, "-");
    const negative = /-|\(/.test(western);
    const digits = western.replace(/[^0-9.]/g, "");
    if (digits === "" || digits === ".") return null;
    const value = Number(digits);
    return negative ? -value : value;
}

export function cents(value) {
    return Math.round(Number(value) * 100);
}

export class Run {
    constructor(out) {
        this.out = out;
        this.rows = [];
        this.notes = [];
        this.shot = 0;
    }

    /** Records one check. expected and actual are compared as text unless a compare function is given. */
    check(action, expected, actual, compare) {
        const pass = compare ? compare(expected, actual) : String(expected) === String(actual);
        this.rows.push({ action, expected: String(expected), actual: String(actual), result: pass ? "pass" : "fail" });
        console.log(`${pass ? "PASS" : "FAIL"} ${action}: expected ${expected}, got ${actual}`);
        return pass;
    }

    note(kind, text, screenshot = "") {
        this.notes.push({ kind, text, screenshot });
        console.log(`NOTE ${kind}: ${text}${screenshot ? " (" + screenshot + ")" : ""}`);
    }

    async screenshot(page, name) {
        this.shot++;
        const file = path.join(this.out, "screenshots", `${String(this.shot).padStart(3, "0")}-${name}.png`);
        await page.screenshot({ path: file, fullPage: true }).catch(() => {});
        return file;
    }

    async write() {
        await fs.writeFile(
            path.join(this.out, "results.json"),
            JSON.stringify({ rows: this.rows, notes: this.notes }, null, 2),
        );
        const lines = ["# Cashier day results", "", "| Action | Expected | Actual | Result |", "|---|---|---|---|"];
        for (const row of this.rows) lines.push(`| ${row.action} | ${row.expected} | ${row.actual} | ${row.result} |`);
        lines.push("", "## Notes", "");
        for (const n of this.notes) lines.push(`- ${n.kind}: ${n.text}${n.screenshot ? ` (${n.screenshot})` : ""}`);
        await fs.writeFile(path.join(this.out, "summary.md"), lines.join("\n") + "\n");
    }
}

export async function launch() {
    return chromium.launch({ executablePath: process.env.CHROME_PATH || "/usr/bin/google-chrome", headless: true });
}

/** Opens a fresh browser context and signs in. Page errors and server errors are collected on the page. */
export async function signIn(browser, base, username, password, run) {
    const context = await browser.newContext({ viewport: { width: 1400, height: 900 } });
    const page = await context.newPage();
    page.errors = [];
    page.on("pageerror", (error) => page.errors.push(`script error: ${error.message}`));
    page.on("response", (response) => {
        if (response.status() >= 500) page.errors.push(`HTTP ${response.status()} ${response.url()}`);
    });
    page.on("dialog", (dialog) => {
        run.note("dialog", `${username}: ${dialog.message()}`);
        dialog.accept();
    });
    await page.goto(`${base}/login`, { waitUntil: "domcontentloaded" });
    await page.fill("input[name=username]", username);
    await page.fill("input[name=password]", password);
    // Wait for the page after sign-in to load, or for the "open on another PC" question.
    // The login page is already loaded when the button is clicked, so waiting for a load state alone returns at once.
    const resume = page.locator("button[name=login_action][value=continue]");
    const leftLogin = () =>
        page.waitForURL((url) => !url.pathname.endsWith("/login"), { waitUntil: "load", timeout: 20000 });
    await page.click("button[type=submit],input[type=submit]");
    await Promise.race([leftLogin(), resume.waitFor({ timeout: 20000 })]).catch(() => {});
    if (await resume.count()) {
        await resume.click();
        await leftLogin().catch(() => {});
    }
    if (page.url().includes("/login")) throw new Error(`${username} could not sign in`);
    return page;
}

export async function settle(page, ms = 300) {
    await page.waitForLoadState("networkidle", { timeout: 20000 }).catch(() => {});
    await page.waitForTimeout(ms);
}

/** Today in Beirut as Y-m-d, plus the m/d/Y form the date fields use. */
export function beirutDate(offsetDays = 0) {
    const now = new Date(Date.now() + offsetDays * 86400000);
    const parts = Object.fromEntries(
        new Intl.DateTimeFormat("en-CA", { timeZone: "Asia/Beirut", year: "numeric", month: "2-digit", day: "2-digit" })
            .formatToParts(now)
            .map((p) => [p.type, p.value]),
    );
    return { ymd: `${parts.year}-${parts.month}-${parts.day}`, mdy: `${parts.month}/${parts.day}/${parts.year}` };
}
