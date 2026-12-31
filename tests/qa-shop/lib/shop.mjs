// One test shop (a "lane"): database reads, settings, clean start, sign-in and browser contexts.
import { spawnSync } from "node:child_process";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { chromium } from "../../qa-e2e/node_modules/playwright-core/index.mjs";

export const HERE = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
/** Reads one value of config.env; a variable of the shell wins. */
export function setting(name) {
    const line = fs.readFileSync(path.join(HERE, "config.env"), "utf8").split("\n").find((l) => l.startsWith(`${name}=`));
    return process.env[name] || line.slice(name.length + 1).trim();
}
const FIRST_PORT = Number(setting("QA_PORT"));
const PORTS = { a: FIRST_PORT, b: FIRST_PORT + 1, c: FIRST_PORT + 2 };
const PROJECT = setting("QA_PROJECT");
const PASSWORD = "pointofsale";
const USERS = ["admin", "owner", "cashier1", "cashier2", "limited", "keeper", "english1"];

/** Reads the settings file, the single place that holds the shop's settings. */
export function readSettings() {
    return fs.readFileSync(path.resolve(HERE, setting("QA_SETTINGS")), "utf8").split("\n").filter((l) => l && !l.startsWith("#"))
        .map((l) => { const [key, value, source, why] = l.split("\t"); return { key, value, source, why }; });
}

const quote = (v) => `'${String(v).replaceAll("\\", "\\\\").replaceAll("'", "''")}'`;

export class Shop {
    constructor(lane, browser) {
        if (!PORTS[lane]) throw new Error(`Unknown lane ${lane}`);
        this.lane = lane; this.browser = browser;
        this.base = `http://127.0.0.1:${PORTS[lane]}`;
        this.db = `${PROJECT}-${lane}-db`; this.app = `${PROJECT}-${lane}-app`;
        this.sessions = new Map(); this.changedSettings = false;
    }

    exec(container, args, input) {
        const r = spawnSync("docker", ["exec", "-i", container, ...args], { input, encoding: "utf8", maxBuffer: 64e6 });
        if (r.status !== 0) throw new Error(`Container command failed: ${r.stderr.slice(0, 400)}`);
        return r.stdout;
    }

    /** Runs SQL and returns rows of text. */
    sql(query) {
        return this.exec(this.db, ["mariadb", "--default-character-set=utf8mb4", "-uroot", "-ppointofsale", "ospos", "-N", "-B"], query)
            .split("\n").filter((l) => l !== "").map((l) => l.split("\t"));
    }

    one(query) { const r = this.sql(query); return r.length ? r[0][0] : null; }

    /** Builds the clean copy: the untouched install, the shop's settings and the start data. */
    prepare() {
        this.exec(this.db, ["sh", "-c", "[ -f /tmp/install.sql ] || mariadb-dump -uroot -ppointofsale ospos > /tmp/install.sql; mariadb -uroot -ppointofsale ospos < /tmp/install.sql"]);
        const rows = readSettings().map((s) => `(${quote(s.key)},${quote(s.value)})`).join(",");
        this.sql(`REPLACE INTO ospos_app_config(\`key\`,value) VALUES ${rows};\n${fs.readFileSync(path.join(HERE, "fixture.sql"), "utf8")}`);
        this.exec(this.db, ["sh", "-c", "mariadb-dump -uroot -ppointofsale ospos > /tmp/clean.sql"]);
        this.clearCache();
    }

    clearCache() { this.exec(this.app, ["sh", "-c", "find /app/writable/cache -mindepth 1 -not -name index.html -delete"]); }

    /** Puts the database back to the clean copy and signs everyone out. */
    async reset(overrides = {}) {
        for (const s of this.sessions.values()) await s.context.close().catch(() => {});
        this.sessions.clear();
        this.exec(this.db, ["sh", "-c", "mariadb -uroot -ppointofsale ospos < /tmp/clean.sql"]);
        const keys = Object.keys(overrides);
        if (keys.length) this.set(overrides);
        if (keys.length || this.changedSettings) this.clearCache();
        this.changedSettings = keys.length > 0;
    }

    set(values) {
        this.sql(Object.entries(values).map(([k, v]) => `REPLACE INTO ospos_app_config(\`key\`,value) VALUES (${quote(k)},${quote(v)});`).join("\n"));
        this.clearCache(); this.changedSettings = true;
    }

    /** Returns the signed-in page of a user, signing in on first use. `slot` gives the same user a second browser. */
    async page(user, { size = [1366, 768], theme = "", slot = "" } = {}) {
        const key = user + slot;
        if (this.sessions.has(key)) return this.sessions.get(key).page;
        const context = await this.browser.newContext({ viewport: { width: size[0], height: size[1] }, acceptDownloads: true });
        const jobs = { n: 0 };
        await context.exposeFunction("qaPrintJob", () => { jobs.n += 1; });
        await context.addInitScript(() => { window.print = () => { window.qaPrintJob(); }; });
        context.setDefaultTimeout(8000);
        const page = await context.newPage();
        page.problems = []; page.jobs = jobs;
        page.dialogs = [];
        context.on("page", (p) => { p.problems = page.problems; p.dialogs = page.dialogs; p.jobs = jobs; this.watch(p, page.problems, page.dialogs); });
        this.watch(page, page.problems, page.dialogs);
        this.sessions.set(key, { context, page });
        if (USERS.includes(user)) await this.signIn(page, user);
        else if (user !== "nobody") await this.signIn(page, user);
        if (theme) await this.theme(page, theme);
        return page;
    }

    watch(page, problems, dialogs) {
        page.on("pageerror", (e) => problems.push(`script error: ${e.message.slice(0, 200)}`));
        page.on("response", (r) => { if (r.status() >= 500) problems.push(`HTTP ${r.status()} ${new URL(r.url()).pathname}`); });
        page.on("dialog", (d) => { dialogs.push(d.message()); d.accept().catch(() => {}); });
    }

    async signIn(page, user, password = PASSWORD) {
        await page.goto(`${this.base}/login`, { waitUntil: "domcontentloaded" });
        await page.fill("input[name=username]", user);
        await page.fill("input[name=password]", password);
        await Promise.all([page.waitForLoadState("load"), page.click("button[type=submit],input[type=submit]")]);
        const resume = page.locator("button[name=login_action][value=continue]");
        await Promise.race([page.waitForURL((u) => !u.pathname.endsWith("/login"), { timeout: 15000 }), resume.waitFor({ timeout: 15000 })]).catch(() => {});
        if (await resume.count()) { await resume.click(); await page.waitForURL((u) => !u.pathname.endsWith("/login"), { timeout: 15000 }).catch(() => {}); }
        if (new URL(page.url()).pathname.endsWith("/login")) throw new Error(`${user} could not sign in`);
    }

    /** Stores the colour theme the way the theme switch does and applies it. */
    async theme(page, theme) {
        await page.evaluate((t) => { localStorage.setItem("ospos-theme", t); document.documentElement.setAttribute("data-ospos-theme", t); }, theme);
    }
}

export function launch() {
    return chromium.launch({ executablePath: process.env.CHROME_PATH || "/usr/bin/google-chrome-stable", headless: true });
}

export async function settle(page, ms = 120) {
    await page.waitForLoadState("networkidle", { timeout: 15000 }).catch(() => {});
    await page.waitForTimeout(ms);
}
