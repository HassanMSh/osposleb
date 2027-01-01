// Measures visible shop interactions in isolated perf-shop containers.
import fs from "node:fs";
import path from "node:path";
import { execFileSync } from "node:child_process";
import { fileURLToPath } from "node:url";
import { chromium } from "../qa-e2e/node_modules/playwright-core/index.mjs";

const here = path.dirname(fileURLToPath(import.meta.url));
const conf = Object.fromEntries(fs.readFileSync(path.join(here, "perf.conf"), "utf8").split(/\r?\n/).filter((line) => line && !line.startsWith("#")).map((line) => { const i = line.indexOf("="); return [line.slice(0, i), line.slice(i + 1)]; }));
const env = process.env;
const args = process.argv.slice(2);
const value = (key, fallback) => { const i = args.indexOf(key); return i < 0 ? fallback : args[i + 1]; };
const has = (key) => args.includes(key);
if (has("--help")) { console.log("node browser.mjs [--slow 1|2|4] [--layout shop|restaurant] [--lines 10,50] [--only name part,...] [--name NAME] [--trace]"); process.exit(0); }
const slow = Number(value("--slow", "1"));
const explicitLayout = value("--layout", "");
const layouts = explicitLayout ? [explicitLayout] : ["shop", "restaurant"];
const lineCounts = value("--lines", "10,25,50,100,150,200").split(",").map(Number);
const name = value("--name", `browser-${new Date().toISOString().replaceAll(/[:.]/g, "-")}`);
const only = value("--only", "").split(",").filter(Boolean);
if (!/^[A-Za-z0-9_-]+$/.test(name)) throw new Error("--name may contain only letters, numbers, underscores and dashes");
if (![1, 2, 4].includes(slow)) throw new Error("--slow must be 1, 2 or 4");
if (layouts.some((layout) => !["shop", "restaurant"].includes(layout))) throw new Error("--layout must be shop or restaurant");
if (!lineCounts.length || lineCounts.some((n) => !Number.isInteger(n) || n < 1 || n > 400)) throw new Error("--lines must contain positive integers up to 400");
if (has("--self-test")) {
    if (!cartTransition(0, 1, 0, 1) || !cartTransition(1, 1, 2, 3) || cartTransition(1, 2, 2, 3) || cartTransition(1, 1, 2, 2)) throw new Error("cart transition self-test failed");
    if (dailySalesReady("—", true, "") || !dailySalesReady("0", true, "") || dailySalesReady("12", false, "") || dailySalesReady("12", true, "failed")) throw new Error("daily sales readiness self-test failed");
    if (idleWindowExpired(171000, 0, true) || idleWindowExpired(40000, 0, false) || !idleWindowExpired(171000, 0, false) || navigationElapsed(100, 250) !== 0.15) throw new Error("browser timing self-test failed");
    const outcome = { name: "self", kind: "scan", samples: [], attempts: 1, failures: [{ status: "HTTP 500", reason: "test", seconds: 0.1 }] };
    if (outcome.samples.length || outcome.failures.length !== 1 || outcome.attempts !== 1) throw new Error("failure result self-test failed");
    console.log("browser self-test passed"); process.exit(0);
}
const target = pythonJson("--target");
const settings = pythonJson("--settings");
const port = String(target.port);
const base = `http://127.0.0.1:${port}`;

function command(args, input) {
    /** Runs a docker command and stops on a failed safety or setup operation. */
    return execFileSync("docker", args, { input, encoding: "utf8", maxBuffer: 8 * 1024 * 1024 }).trim();
}
function pythonJson(option, value) {
    /** Reads the shared resolved perf target, settings, or machine note. */
    return JSON.parse(execFileSync("python3", [path.join(here, "common.py"), option, ...(value ? [value] : [])], { encoding: "utf8" }));
}
function shopNote() {
    /** Reads the perf pod note, including container-label safety checks. */
    return pythonJson("--note");
}
function atomicWrite(destination, contents) {
    /** Writes one artifact through a unique temporary file in its result directory. */
    const parent = path.dirname(destination); const temporary = path.join(parent, `.${path.basename(destination)}.${process.pid}.${Date.now()}.tmp`);
    fs.writeFileSync(temporary, contents, { flag: "wx" }); fs.renameSync(temporary, destination);
}
function itemData() {
    /** Reads counts plus item IDs, barcodes, categories, and visible restaurant candidates. */
    const db = ["exec", "-i", target.db, "mariadb", "-uroot", "-ppointofsale", "ospos", "-N", "-B"];
    const countsSql = "SELECT (SELECT COUNT(*) FROM ospos_items),(SELECT COUNT(*) FROM ospos_sales),(SELECT COUNT(*) FROM ospos_sales_items),(SELECT COUNT(*) FROM ospos_receivings),(SELECT COUNT(*) FROM ospos_receivings_items),(SELECT COUNT(*) FROM ospos_inventory),IFNULL(DATE(MAX(CASE WHEN sale_status=0 THEN sale_time END)),CURDATE()) FROM ospos_sales;";
    const codesSql = "SELECT i.item_id,i.item_number,IFNULL(i.category,'') FROM ospos_items i WHERE i.deleted=0 AND i.item_number REGEXP '^[0-9]+$' ORDER BY i.item_id LIMIT 500;";
    const counts = command(db, countsSql).split(/\r?\n/)[0].split("\t");
    const items = command(db, codesSql).split(/\r?\n/).filter(Boolean).map((line) => { const [id, barcode, category] = line.split("\t"); return { id: Number(id), barcode, category }; });
    if (items.length < 4) throw new Error(`Need at least 4 numeric item barcodes; found ${items.length}`);
    const codes = items.map((item) => item.barcode);
    return { codes, items, dataSize: { items: +counts[0], sales: +counts[1], sales_items: +counts[2], receivings: +counts[3], receivings_items: +counts[4], inventory: +counts[5], last_sale_day: counts[6] } };
}
function setLayout(layout) {
    /** Sets the till layout only when the setup database currently differs. */
    const current = command(["exec", "-i", target.db, "mariadb", "-uroot", "-ppointofsale", "ospos", "-N", "-B"], "SELECT value FROM ospos_app_config WHERE `key`='till_layout';");
    if (current.trim() === layout) return;
    command(["exec", "-i", target.db, "mariadb", "-uroot", "-ppointofsale", "ospos"], `UPDATE ospos_app_config SET value='${layout}' WHERE \`key\`='till_layout';`);
    command(["exec", target.app, "sh", "-c", "find /app/writable/cache -mindepth 1 -not -name index.html -delete"]);
    const actual = command(["exec", "-i", target.db, "mariadb", "-uroot", "-ppointofsale", "ospos", "-N", "-B"], "SELECT value FROM ospos_app_config WHERE `key`='till_layout';");
    if (actual.trim() !== layout) throw new Error(`till layout expected ${layout}, found ${actual.trim()}`);
}
function wanted(prefix) {
    /** Returns whether a requested action prefix should be measured. */
    return !only.length || only.some((item) => prefix.startsWith(item) || item.startsWith(prefix));
}
async function domStats(page) {
    /** Reads live browser memory and DOM size after an action. */
    return page.evaluate(() => ({ heap_bytes: performance.memory?.usedJSHeapSize ?? null, dom_nodes: document.getElementsByTagName("*").length }));
}
async function measure(page, cdp, actionName, kind, action, mode = "interaction") {
    /** Measures user-to-result time, request bytes, browser work, and script failures separately. */
    const byId = new Map();
    const pending = new Set(); networkPending.set(page, pending);
    const onPageRequest = (request) => pending.add(request);
    const onPageDone = (request) => pending.delete(request);
    page.on("request", onPageRequest); page.on("requestfinished", onPageDone); page.on("requestfailed", onPageDone);
    const onRequest = (e) => byId.set(e.requestId, { url: e.request?.url || "", type: e.type, start: e.timestamp, response: null, end: null, encoded: 0 });
    const onResponse = (e) => { const r = byId.get(e.requestId); if (r) { r.response = e.timestamp; r.http_status = e.response.status; } };
    const onFinished = (e) => { const r = byId.get(e.requestId); if (r) { r.end = e.timestamp; r.encoded = e.encodedDataLength || 0; } };
    const onFailed = (e) => { const r = byId.get(e.requestId); if (r) { r.end = e.timestamp; r.failure = e.errorText; } };
    cdp.on("Network.requestWillBeSent", onRequest); cdp.on("Network.responseReceived", onResponse); cdp.on("Network.loadingFinished", onFinished); cdp.on("Network.loadingFailed", onFailed);
    const m0 = await cdp.send("Performance.getMetrics");
    const resourceStart = await page.evaluate(() => ({ count: performance.getEntriesByType("resource").length, origin: performance.timeOrigin }));
    let resultState = { status: "ok", script_error: null, seconds: null, driver_seconds: null };
    const driverStart = performance.now();
    try {
        const measured = await action();
        resultState = { ...resultState, ...measured };
    } catch (e) {
        const msg = String(e.message || e).split("\n")[0].slice(0, 300);
        const httpError = [...byId.values()].find((r) => r.http_status >= 400 && r.url.startsWith(base) && !r.url.endsWith("/favicon.ico"));
        const whoops = await page.locator("body").innerText().catch(() => "");
        if (httpError || /\bWhoops\b/i.test(whoops)) resultState = { status: "error page", error: msg, http_status: httpError?.http_status ?? null, seconds: null };
        else if (e.name === "TimeoutError" && [...byId.values()].some((r) => r.end === null && (performance.now() - driverStart) >= 179000)) resultState = { status: "no answer", error: msg, seconds: 180 };
        else resultState = { status: "script_error", script_error: msg, seconds: null };
    }
    const httpError = [...byId.values()].find((r) => r.http_status >= 400 && r.url.startsWith(base) && !r.url.endsWith("/favicon.ico"));
    const refusal = await page.locator(".alert-danger:visible, .error:visible").count().catch(() => 0);
    if (resultState.status === "ok" && httpError) resultState = { ...resultState, status: "error page", http_status: httpError.http_status, seconds: null };
    if (resultState.status === "ok" && refusal) resultState = { status: "refused", error: (await page.locator(".alert-danger:visible, .error:visible").first().innerText()).slice(0, 300), seconds: null };
    if (resultState.driver_seconds === undefined) resultState.driver_seconds = (performance.now() - driverStart) / 1000;
    const m1 = await cdp.send("Performance.getMetrics");
    const metrics = (list) => Object.fromEntries(list.metrics.map((m) => [m.name, m.value]));
    const a = metrics(m0), b = metrics(m1), delta = (key) => Math.max(0, (b[key] || 0) - (a[key] || 0));
    const resources = [...byId.values()];
    const timings = await page.evaluate(({ count, origin }) => { const entries = performance.getEntriesByType("resource"); const from = performance.timeOrigin === origin ? count : 0; return entries.slice(from).map((r) => ({ url: new URL(r.name).pathname, encoded_bytes: r.encodedBodySize || 0, decoded_bytes: r.decodedBodySize || 0, transfer_bytes: r.transferSize || 0 })); }, resourceStart);
    const encoded = resources.reduce((sum, r) => sum + r.encoded, 0);
    const decoded = timings.reduce((sum, r) => sum + r.decoded_bytes, 0);
    const main = [...resources].filter((r) => r.response !== null).sort((x, y) => ((y.end ?? y.response) - y.start) - ((x.end ?? x.response) - x.start))[0];
    const serverWait = main ? Math.max(0, main.response - main.start) : null; const download = main?.end === null || !main ? null : Math.max(0, main.end - main.response);
    const stats = await domStats(page);
    cdp.off("Network.requestWillBeSent", onRequest); cdp.off("Network.responseReceived", onResponse); cdp.off("Network.loadingFinished", onFinished); cdp.off("Network.loadingFailed", onFailed);
    page.off("request", onPageRequest); page.off("requestfinished", onPageDone); page.off("requestfailed", onPageDone); networkPending.delete(page);
    const record = { name: actionName, kind, samples: resultState.status === "ok" && resultState.seconds !== null ? [resultState.seconds] : [], attempts: 1, failures: resultState.status === "ok" ? [] : [{ status: resultState.status, reason: resultState.error || resultState.script_error || resultState.status, seconds: resultState.driver_seconds ?? (performance.now() - driverStart) / 1000 }], status: resultState.status, http_status: resultState.http_status ?? main?.http_status ?? null, bytes: { encoded, decoded }, server_wait: serverWait, download, slow, layout: currentLayout,
        script: delta("ScriptDuration"), layout_work: delta("LayoutDuration"), style: delta("RecalcStyleDuration"), rest: resultState.seconds === null ? null : Math.max(0, resultState.seconds - delta("ScriptDuration") - delta("LayoutDuration") - delta("RecalcStyleDuration")), task: delta("TaskDuration"), requests: resources.length, heap_bytes: stats.heap_bytes, dom_nodes: stats.dom_nodes, request_timings: timings };
    if (resultState.driver_seconds !== undefined) record.driver_seconds = resultState.driver_seconds;
    if (resultState.page_reload !== undefined) record.page_reload = resultState.page_reload;
    if (resultState.error) record.error = resultState.error;
    if (resultState.script_error) { record.script_error = resultState.script_error; console.error(`SCRIPT ERROR ${actionName}: ${resultState.script_error}`.toUpperCase()); }
    if (record.status !== "ok") await page.goto(`${base}/sales`, { waitUntil: "domcontentloaded", timeout: 180000 }).catch(() => {});
    console.log(`${record.status.toUpperCase()} ${actionName}${record.samples.length ? ` ${record.samples[0].toFixed(3)}s` : ""} ${encoded}B encoded/${decoded}B decoded`);
    return record;
}
async function signIn(page, user) {
    /** Signs into an unused test account and follows the possible continue prompt. */
    await page.goto(`${base}/login`, { waitUntil: "domcontentloaded", timeout: 180000 });
    await page.locator("input[name=username]").fill(user); await page.locator("input[name=password]").fill("pointofsale");
    await page.locator("button[type=submit],input[type=submit]").first().click();
    const resume = page.locator("button[name=login_action][value=continue]");
    await Promise.race([page.waitForURL((url) => !url.pathname.endsWith("/login"), { timeout: 20000 }), resume.waitFor({ timeout: 20000 })]).catch(() => {});
    if (await resume.count()) { await resume.click(); await page.waitForURL((url) => !url.pathname.endsWith("/login"), { timeout: 20000 }); }
    if (new URL(page.url()).pathname.endsWith("/login")) throw new Error(`${user} could not sign in`);
}
async function prepareScan(page, code, delivery) {
    /** Fills scanner input before timing and returns the current cart state for a change check. */
    const rows = delivery ? ".receiving-line" : ".cart-delete-button";
    const before = await page.locator(`#cart_contents ${rows}`).count();
    await page.locator("#item").fill(code);
    return { before, rows };
}
async function timedScan(page, code, delivery, itemId = null) {
    /** Starts at Enter keydown and stops after the replaced register fragment is ready and painted. */
    const { before, rows } = await prepareScan(page, code, delivery);
    const totalOf = "#overall_sale"; const oldTotal = await page.locator(totalOf).first().innerText();
    const rowForCode = delivery ? page.locator(`#cart_contents .receiving-line[data-item-id="${itemId}"]`) : page.locator(`#cart_contents tr`).filter({ has: page.locator(`input[name="item_id"][value="${itemId}"]`) });
    const priorRows = await rowForCode.count();
    const priorQuantity = priorRows ? Number(await rowForCode.first().locator('input[name="quantity"]').inputValue()) : 0;
    const key = `__ospos_scan_${++interactionId}`; const endKey = `${key}_end`;
    await page.evaluate(({ before, rows, key, totalOf, oldTotal, delivery }) => {
        const oldRegister = document.querySelector("#register_wrapper"); oldRegister.dataset.perfScanKey = key;
        localStorage.setItem(key, JSON.stringify({ start: null, before, origin: performance.timeOrigin }));
        const listener = (event) => { if (event.key !== "Enter") return; const data = JSON.parse(localStorage.getItem(key)); data.start = performance.timeOrigin + performance.now(); localStorage.setItem(key, JSON.stringify(data)); document.querySelector("#item")?.removeEventListener("keydown", listener); };
        document.querySelector("#item").addEventListener("keydown", listener);
        const frame = () => requestAnimationFrame(() => {
            const data = JSON.parse(localStorage.getItem(key) || "{}"); const cart = document.querySelector("#cart_contents");
            const changed = cart && (document.querySelectorAll(`#cart_contents ${rows}`).length > data.before || (document.querySelector(totalOf)?.innerText ?? oldTotal) !== oldTotal);
            if (data.start && changed && (delivery || !document.querySelector(`#register_wrapper[data-perf-scan-key="${key}"]`)) && document.querySelector("#item")?.isConnected && document.querySelector("#item").value === "") requestAnimationFrame(() => requestAnimationFrame(() => localStorage.setItem(`${key}_end`, String(performance.timeOrigin + performance.now()))));
            else frame();
        });
        frame();
    }, { before, rows, key, totalOf, oldTotal, delivery });
    const driverStart = performance.now();
    await page.locator("#item").press("Enter");
    await waitForCondition(page, () => page.waitForFunction(({ key, endKey, rows, totalOf, oldTotal, delivery }) => {
        const data = JSON.parse(localStorage.getItem(key) || "{}"); const cart = document.querySelector("#cart_contents");
        const changed = cart && (document.querySelectorAll(`#cart_contents ${rows}`).length > data.before || (document.querySelector(totalOf)?.innerText ?? oldTotal) !== oldTotal);
        if (!data.start || !changed || (!delivery && document.querySelector(`#register_wrapper[data-perf-scan-key="${key}"]`)) || !document.querySelector("#item")?.isConnected || document.querySelector("#item").value !== "") return false;
        if (!localStorage.getItem(endKey)) requestAnimationFrame(() => requestAnimationFrame(() => localStorage.setItem(endKey, String(performance.timeOrigin + performance.now()))));
        return Boolean(localStorage.getItem(endKey));
    }, { key, endKey, rows, totalOf, oldTotal, delivery }, { timeout: 1100 }));
    const afterRows = await rowForCode.count();
    const afterQuantity = afterRows ? Number(await rowForCode.first().locator('input[name="quantity"]').inputValue()) : 0;
    if (!cartTransition(priorRows, afterRows, priorQuantity, afterQuantity)) throw new Error(`scan did not add exactly one piece of requested item ${code}`);
    const timing = await page.evaluate(({ key, endKey }) => { const data = JSON.parse(localStorage.getItem(key)); const end = Number(localStorage.getItem(endKey)); localStorage.removeItem(key); localStorage.removeItem(endKey); return { seconds: (end - Number(data.start)) / 1000, page_reload: performance.timeOrigin !== data.origin }; }, { key, endKey });
    return { seconds: timing.seconds, driver_seconds: (performance.now() - driverStart) / 1000, page_reload: timing.page_reload };
}
async function timedTap(page, item) {
    /** Taps a menu button of the restaurant till and stops when the sale has one more piece, on a new or an existing line. */
    const itemId = item.id;
    const candidate = page.locator(`#register_wrapper button[name="item"][value="${itemId}"]`).first();
    const panelId = await candidate.locator("xpath=ancestor::section[@role='tabpanel']").getAttribute("id");
    if (panelId) {
        const tabId = await page.locator(`#${panelId}`).getAttribute("aria-labelledby");
        if (tabId) await page.locator(`#${tabId}:visible`).click();
    }
    const button = page.locator(`#register_wrapper button[name="item"][value="${itemId}"]:visible`).first();
    await button.waitFor({ state: "visible" });
    const pieces = `[...document.querySelectorAll('#cart_contents input[name="quantity"]')].reduce((sum, field) => sum + Number(field.value), 0)`;
    const before = await page.evaluate(pieces);
    const result = await timedEvent(page, `#register_wrapper button[name="item"][value="${itemId}"]`, "click", () => button.click(), `${pieces} === ${before + 1}`);
    if (await page.evaluate(pieces) !== before + 1) throw new Error(`restaurant tap did not add exactly one piece of item ${itemId}`);
    return result;
}
function cartTransition(before, after, beforeQty, afterQty) {
    /** Accepts a new single row or exactly one added piece on an existing row. */
    return before === 0 ? after === 1 : after === before && afterQty === beforeQty + 1;
}
function dailySalesReady(sold, tableReady, error) {
    /** Requires the daily sales amount to leave its loading placeholder. */
    return Boolean(tableReady && sold && sold !== "—" && !error);
}
function idleWindowExpired(now, idleSince, requestsActive) {
    /** Checks the idle timeout only while no browser requests are active. */
    return !requestsActive && now - idleSince >= 170000;
}
function navigationElapsed(navStart, paintedAt) {
    /** Returns navigation duration through the frame after the readiness paint. */
    return (paintedAt - navStart) / 1000;
}
async function timedEvent(page, selector, eventName, trigger, ready) {
    /** Starts timing at a browser event and stops after a requested result has painted. */
    const key = `__ospos_perf_${++interactionId}`; const endKey = `${key}_end`;
    const readyText = typeof ready === "string" ? ready : ready.toString();
    await page.evaluate(({ selector, eventName, key }) => {
        const listener = (event) => { if (event.target?.closest(selector)) { localStorage.setItem(key, String(performance.timeOrigin + performance.now())); document.removeEventListener(eventName, listener, true); } };
        document.addEventListener(eventName, listener, true);
    }, { selector, eventName, key });
    const driverStart = performance.now(); await trigger();
    await waitForCondition(page, () => page.waitForFunction(({ key, endKey, readyText }) => {
        if (!localStorage.getItem(key) || !Function(`return (${readyText})`)()) return false;
        if (!localStorage.getItem(endKey)) requestAnimationFrame(() => requestAnimationFrame(() => localStorage.setItem(endKey, String(performance.timeOrigin + performance.now()))));
        return Boolean(localStorage.getItem(endKey));
    }, { key, endKey, readyText }, { timeout: 1100 }));
    const seconds = await page.evaluate(({ key, endKey }) => { const start = Number(localStorage.getItem(key)); const end = Number(localStorage.getItem(endKey)); localStorage.removeItem(key); localStorage.removeItem(endKey); return (end - start) / 1000; }, { key, endKey });
    return { seconds, driver_seconds: (performance.now() - driverStart) / 1000 };
}
async function waitForCondition(page, attempt) {
    /** Allows active network work up to 180 seconds and page work without requests up to 170 seconds. */
    const started = performance.now();
    let idleSince = started;
    while (performance.now() - started < 180000) {
        try { await attempt(); return; }
        catch (error) {
            if (error.name !== "TimeoutError") throw error;
            if (await page.evaluate(() => /^\s*Whoops!/.test(document.body?.innerText || "")).catch(() => false)) throw new Error("the app showed its error page");
            const now = performance.now(); const requestsActive = Boolean(networkPending.get(page)?.size);
            if (requestsActive) idleSince = now;
            else if (idleWindowExpired(now, idleSince, false)) throw new Error("script condition did not become ready within 170 seconds while no request was open");
        }
    }
    const error = new Error("request or result condition did not complete within 180 seconds"); error.name = "TimeoutError"; throw error;
}
function median(values) {
    /** Returns the median of measured numeric values. */
    const sorted = values.filter((v) => typeof v === "number").sort((a, b) => a - b);
    return sorted.length ? sorted[Math.floor(sorted.length / 2)] : null;
}
function combine(name, kind, records) {
    /** Combines repeated user actions and reports medians for timing splits. */
    const times = (key) => records.map((r) => key === "seconds" ? r.samples[0] : r[key]).filter((v) => typeof v === "number");
    const failures = records.flatMap((r) => r.failures || []);
    return { name, kind, samples: records.flatMap((r) => r.samples), attempts: records.reduce((sum, r) => sum + r.attempts, 0), failures, status: failures.length ? records.find((r) => r.status !== "ok").status : "ok", slow, layout: currentLayout,
        bytes: { encoded: records.reduce((sum, r) => sum + r.bytes.encoded, 0), decoded: records.reduce((sum, r) => sum + r.bytes.decoded, 0) }, median_seconds: median(times("seconds")), median_server_wait: median(times("server_wait")), median_download: median(times("download")), median_script: median(times("script")), median_layout_work: median(times("layout_work")), median_style: median(times("style")), requests: records.reduce((sum, r) => sum + r.requests, 0), script_error: records.find((r) => r.script_error)?.script_error || undefined };
}
async function buildCart(context, codes, count, delivery) {
    /** Adds setup lines through authenticated requests outside measured actions. */
    const endpoint = delivery ? "/receivings/add" : "/sales/add";
    if (codes.length < count + 4) throw new Error(`need ${count + 4} distinct barcodes to build and measure a ${count}-line cart`);
    for (let i = 0; i < count; i++) {
        const response = await context.request.post(`${base}${endpoint}`, { form: { item: codes[i] }, timeout: 180000 });
        if (!response.ok()) throw new Error(`cart setup ${endpoint} returned HTTP ${response.status()}`);
        const body = await response.text();
        if (/<div[^>]*class="[^"]*alert-danger|data-op-status="error"|"success"\s*:\s*false/i.test(body)) throw new Error(`cart setup ${endpoint} refused item ${i + 1}`);
    }
    const page = await context.newPage();
    try {
        await page.goto(`${base}/${delivery ? "receivings" : "sales"}`, { waitUntil: "domcontentloaded", timeout: 180000 });
        const selector = delivery ? "#cart_contents .receiving-line" : "#cart_contents .cart-delete-button";
        const actual = await page.locator(selector).count();
        if (actual !== count) throw new Error(`cart setup expected ${count} lines, found ${actual}`);
    } finally { await page.close(); }
}
async function visibleRestaurantItems(page, items) {
    /** Visits menu categories like a cashier and keeps only items with visible buttons. */
    await page.goto(`${base}/sales`, { waitUntil: "domcontentloaded", timeout: 180000 });
    const tabs = page.locator("#register_wrapper .restaurant-menu-tab:visible"); const visibleIds = new Set();
    for (let i = 0; i < await tabs.count(); i++) {
        await tabs.nth(i).click();
        const buttons = await page.locator('#register_wrapper button[name="item"]:visible').evaluateAll((nodes) => nodes.map((node) => Number(node.value)).filter(Number.isInteger));
        for (const id of buttons) visibleIds.add(id);
    }
    const available = items.filter((item) => visibleIds.has(item.id));
    if (available.length < Math.max(...lineCounts) + 4) throw new Error(`restaurant menu exposes ${available.length} items; need ${Math.max(...lineCounts) + 4}`);
    return available;
}
async function cancel(page, context, delivery) {
    /** Clears an uncompleted setup cart through its normal application action. */
    await context.request.post(`${base}${delivery ? "/receivings/cancelReceiving" : "/sales/cancel"}`, { timeout: 180000 });
    await page.goto(`${base}/${delivery ? "receivings" : "sales"}`, { waitUntil: "domcontentloaded", timeout: 180000 });
}
async function openPage(page, route, ready) {
    /** Times a page from its navigation start to a result-specific readiness predicate. */
    await page.goto(`${base}/${route}`, { waitUntil: "domcontentloaded", timeout: 180000 });
    if (networkPending.has(page)) await waitForCondition(page, () => page.waitForFunction(ready, null, { timeout: 1100 }));
    else await page.waitForFunction(ready, null, { timeout: 180000 });
    const timing = await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => { const nav = performance.getEntriesByType("navigation")[0]; resolve({ navStart: nav?.startTime || 0, paintedAt: performance.now() }); }))));
    return navigationElapsed(timing.navStart, timing.paintedAt);
}

let machineStart; let dataSize; let profileText = "unknown"; let scriptErrors = 0; let currentLayout = "shop";
let interactionId = 0;
const networkPending = new WeakMap();
const actions = [];
const browser = await chromium.launch({ executablePath: env.CHROME_PATH || "/usr/bin/google-chrome-stable", headless: true });
const context = await browser.newContext({ viewport: { width: 1366, height: 768 }, locale: "ar-LB" }); context.setDefaultTimeout(180000);
const page = await context.newPage(); const cdp = await context.newCDPSession(page);
await cdp.send("Performance.enable"); await cdp.send("Network.enable"); await cdp.send("Emulation.setCPUThrottlingRate", { rate: slow });
let receiverContext; let ownerContext;
try {
    machineStart = shopNote();
    const data = itemData(); dataSize = data.dataSize; const codes = data.codes;
    const pod = machineStart.pod || {}; const [quota, period] = (pod.cpu_max || "").split(" ").map(Number); const cpus = period ? (quota / period).toString() : "unknown";
    const bytes = Number(pod.limit); const mem = pod.limit === "max" ? "max" : bytes % 1073741824 === 0 ? `${bytes / 1073741824}g` : `${Math.round(bytes / 1048576)}m`;
    profileText = `cpus=${cpus} memory=${mem}`;
    if (!has("--trace") && wanted("login")) actions.push(await measure(page, cdp, "login", "page", async () => { const start = performance.now(); await signIn(page, "reg1"); return { seconds: (performance.now() - start) / 1000 }; })); else await signIn(page, "reg1");
    setLayout(layouts[0]); currentLayout = layouts[0];
    if (!has("--trace") && wanted("sale_open")) actions.push(await measure(page, cdp, "sale_open", "page", async () => ({ seconds: await openPage(page, "sales", () => Boolean(document.querySelector("#item"))) }), "page"));
    if (!has("--trace") && wanted("sale_search")) { const search = await measure(page, cdp, "sale_search", "search", async () => { const input = page.locator("#item"); return timedEvent(page, "#item", "input", () => input.fill("خبز"), "Boolean([...document.querySelectorAll('ul.ui-autocomplete li')].some((li) => li.offsetParent && li.innerText.includes('خبز')))"); }); search.app_wait_ms = 500; actions.push(search); }

    if (!has("--trace")) {
    for (const layout of layouts) {
        if (!wanted(`sale_${layout}_`)) continue;
        setLayout(layout); currentLayout = layout;
        const layoutItems = layout === "restaurant" ? await visibleRestaurantItems(page, data.items) : data.items;
        for (const count of lineCounts) {
            if (!wanted(`sale_${layout}_${count}`)) continue;
            await page.goto(`${base}/sales`, { waitUntil: "domcontentloaded", timeout: 180000 }); await buildCart(context, layoutItems.map((item) => item.barcode), count, false); await page.reload({ waitUntil: "domcontentloaded", timeout: 180000 }); await page.locator("#overall_sale").first().waitFor({ state: "attached" });
            const add = (n) => layout === "restaurant" ? timedTap(page, layoutItems[n]) : timedScan(page, codes[n], false, data.items[n].id);
            const scanRecords = [];
            for (let i = 0; i < 3; i++) scanRecords.push(await measure(page, cdp, `sale_${layout}_${count}_scan_${i + 1}`, "scan", () => add(count + i)));
            actions.push(combine(`sale_${layout}_${count}_scan`, "scan", scanRecords));
            if (wanted(`sale_${layout}_${count}_repeat`)) actions.push(await measure(page, cdp, `sale_${layout}_${count}_repeat`, "scan", () => layout === "restaurant" ? timedTap(page, layoutItems[count + 2]) : timedScan(page, codes[0], false, data.items[0].id)));
            if (count === lineCounts[0] && wanted(`sale_${layout}_${count}_quantity`)) actions.push(await measure(page, cdp, `sale_${layout}_${count}_quantity`, "quantity", async () => {
                const input = page.locator('#cart_contents input[name="quantity"]').first(); const total = page.locator("#overall_sale"); const old = await total.innerText(); await input.fill("2");
                return timedEvent(page, '#cart_contents input[name="quantity"]', "change", () => input.press("Tab"), `document.querySelector("#overall_sale")?.innerText !== ${JSON.stringify(old)}`);
            }));
            if (wanted(`sale_${layout}_${count}_finish`)) actions.push(await measure(page, cdp, `sale_${layout}_${count}_finish`, "finish", async () => timedEvent(page, "#complete_sale_button", "click", () => page.locator("#complete_sale_button").click(), "Boolean(document.querySelector('#receipt_wrapper')) && /POS\\s+[1-9]\\d*/.test(document.querySelector('#receipt_wrapper').innerText) && !document.querySelector('.alert-danger') && !document.querySelector('#cart_contents .cart-delete-button')")));
            await cancel(page, context, false);
        }
    }
    }
    receiverContext = await browser.newContext({ viewport: { width: 1366, height: 768 }, locale: "ar-LB" }); receiverContext.setDefaultTimeout(180000);
    const receiver = await receiverContext.newPage(); const recvCdp = await receiverContext.newCDPSession(receiver); await recvCdp.send("Performance.enable"); await recvCdp.send("Network.enable"); await recvCdp.send("Emulation.setCPUThrottlingRate", { rate: slow });
    await signIn(receiver, "keeper1");
    if (!has("--trace") && wanted("receivings_open")) actions.push(await measure(receiver, recvCdp, "receivings_open", "page", async () => ({ seconds: await openPage(receiver, "receivings", () => Boolean(document.querySelector("#item"))) }), "page"));
    if (!has("--trace")) {
    for (const count of lineCounts) {
        if (!wanted(`delivery_${count}`)) continue;
        await receiver.goto(`${base}/receivings`, { waitUntil: "domcontentloaded", timeout: 180000 }); await buildCart(receiverContext, codes, count, true); await receiver.reload({ waitUntil: "domcontentloaded", timeout: 180000 }); await receiver.locator("#item").waitFor();
        const deliveryActions = [];
        for (let i = 0; i < 3; i++) deliveryActions.push(await measure(receiver, recvCdp, `delivery_${count}_scan_${i + 1}`, "scan", () => timedScan(receiver, codes[count + i], true, data.items[count + i].id)));
        actions.push(combine(`delivery_${count}_scan`, "scan", deliveryActions));
        if (wanted(`delivery_${count}_repeat`)) actions.push(await measure(receiver, recvCdp, `delivery_${count}_repeat`, "scan", () => timedScan(receiver, codes[0], true, data.items[0].id)));
        if (count === lineCounts[0] && wanted(`delivery_${count}_quantity`)) actions.push(await measure(receiver, recvCdp, `delivery_${count}_quantity`, "quantity", async () => { const input = receiver.locator("#cart_contents .receiving-line input[name=quantity]").first(); const total = receiver.locator("#overall_sale"); const old = await total.innerText(); await input.fill("2"); return timedEvent(receiver, "#cart_contents .receiving-line input[name=quantity]", "change", () => input.press("Tab"), `document.querySelector("#overall_sale")?.innerText !== ${JSON.stringify(old)} && !document.querySelector("#cart_contents .receiving-line-unsaved")`); }));
        if (wanted(`delivery_${count}_finish`)) actions.push(await measure(receiver, recvCdp, `delivery_${count}_finish`, "finish", async () => timedEvent(receiver, "#finish_receiving_button", "click", () => receiver.locator("#finish_receiving_button").first().click(), "Boolean(document.querySelector('#sale_id')) && document.querySelectorAll('#cart_contents .receiving-line').length === 0")));
        await cancel(receiver, receiverContext, true);
    }
    }

    if (!has("--trace")) {
    ownerContext = await browser.newContext({ viewport: { width: 1366, height: 768 }, locale: "ar-LB" }); ownerContext.setDefaultTimeout(180000);
    const owner = await ownerContext.newPage(); const ownerCdp = await ownerContext.newCDPSession(owner); await ownerCdp.send("Performance.enable"); await ownerCdp.send("Network.enable"); await ownerCdp.send("Emulation.setCPUThrottlingRate", { rate: slow }); await signIn(owner, "owner");
    const tableReady = () => Boolean(document.querySelector("#table tbody tr") && document.querySelector("#table tbody tr").innerText.trim() && !document.querySelector(".fixed-table-loading.open"));
    const dailyReady = () => { const sold = document.querySelector("#sales-period-sold")?.textContent.trim(); return Boolean(document.querySelector("#table tbody tr") && !document.querySelector(".fixed-table-loading.open") && sold && sold !== "—" && !document.querySelector("#sales-period-error")?.innerText.trim()); };
    for (const [id, route, ready] of [["items_open", "items", tableReady], ["daily_sales", "sales/manage", dailyReady]]) if (wanted(id)) actions.push(await measure(owner, ownerCdp, id, "page", async () => ({ seconds: await openPage(owner, route, ready) }), "page"));
    if (wanted("items_search") || wanted("items_next")) await openPage(owner, "items", tableReady);
    for (const [id, selector, text] of [["items_search", "#table", "خبز"], ["items_next", ".pagination li a", "›"]]) if (wanted(id)) actions.push(await measure(owner, ownerCdp, id, id.endsWith("search") ? "search" : "page", async () => {
        const old = await owner.locator("#table tbody").innerText();
        const ready = `Boolean(document.querySelector("#table tbody")?.innerText.trim() && document.querySelector("#table tbody").innerText !== ${JSON.stringify(old)} && !document.querySelector(".fixed-table-loading.open"))`;
        if (id.endsWith("search")) { const input = owner.locator('input[placeholder="بحث"]:visible, input[placeholder="Search"]:visible').last(); await input.fill(text); return timedEvent(owner, 'input[placeholder="بحث"], input[placeholder="Search"]', "keydown", () => input.press("Enter"), ready); }
        return timedEvent(owner, ".pagination li a", "click", () => owner.locator(selector).filter({ hasText: text }).first().click(), ready);
    }));
    if (wanted("item_form")) { await openPage(owner, "items", tableReady); actions.push(await measure(owner, ownerCdp, "item_form", "page", async () => timedEvent(owner, "#table .modal-dlg[href*='items/view/'], #table .modal-dlg[data-href*='items/view/']", "click", () => owner.locator("#table .modal-dlg[href*='items/view/'], #table .modal-dlg[data-href*='items/view/']").first().click(), "Boolean(document.querySelector('#item_form'))"))); }
    const lastSale = dataSize.last_sale_day; const reportEnd = new Date(`${lastSale}T12:00:00`);
    const ymd = (date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}-${String(date.getDate()).padStart(2, "0")}`;
    for (const days of [30, 365]) {
        const startDate = new Date(reportEnd); startDate.setDate(reportEnd.getDate() - days + 1);
        for (const [id, slug, selector] of [["summary", "summary_sales", "#table tbody"], ["graphical", "graphical_summary_sales", "#chart1"], ["detailed", "detailed_sales", "#table tbody"]]) {
        const key = `report_${id}_${days}`; if (!wanted(key)) continue;
            actions.push(await measure(owner, ownerCdp, key, "report", async () => {
                await owner.goto(`${base}/reports/${slug}/${ymd(startDate)}/${lastSale}/complete/all`, { waitUntil: "domcontentloaded", timeout: 180000 });
                await waitForCondition(owner, () => owner.waitForFunction(({ selector, graphical }) => {
                    if (graphical) return Boolean(document.querySelector(selector)?.querySelector("svg path, svg rect, canvas, .highcharts-series"));
                    if (selector === "#table tbody" && document.querySelector(".reports-detailed-sales")) return Boolean([...document.querySelectorAll("#table tbody tr[data-index]")].some((row) => row.innerText.trim()));
                    return Boolean(document.querySelector(selector)?.children.length && [...document.querySelectorAll(selector + " tr")].some((row) => row.innerText.trim()));
                }, { selector, graphical: id === "graphical" }, { timeout: 1100 }));
                const timing = await owner.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => { const nav = performance.getEntriesByType("navigation")[0]; resolve({ navStart: nav?.startTime || 0, paintedAt: performance.now() }); }))));
                return { seconds: navigationElapsed(timing.navStart, timing.paintedAt) };
            }, "page"));
        }
    }
    }
    if (has("--trace")) {
        for (const count of [100, 200]) {
            await receiver.goto(`${base}/receivings`, { waitUntil: "domcontentloaded", timeout: 180000 }); await buildCart(receiverContext, data.codes, count, true); await receiver.reload({ waitUntil: "domcontentloaded", timeout: 180000 });
            await recvCdp.send("Profiler.enable"); await recvCdp.send("Profiler.start"); let trace; let failure = null;
            try { await timedScan(receiver, data.codes[count], true, data.items[count].id); trace = await recvCdp.send("Profiler.stop"); }
            catch (error) { failure = String(error.message || error); trace = await recvCdp.send("Profiler.stop"); }
            await recvCdp.send("Profiler.disable");
            const nodes = new Map(trace.profile.nodes.map((node) => [node.id, node])); const self = new Map(); const calls = new Map();
            for (let i = 0; i < (trace.profile.samples || []).length; i++) { const id = trace.profile.samples[i]; self.set(id, (self.get(id) || 0) + (trace.profile.timeDeltas?.[i] || 0)); calls.set(id, (calls.get(id) || 0) + 1); }
            const totals = [...nodes.values()].map((node) => { const frame = node.callFrame; const descendants = (id) => (self.get(id) || 0) + (nodes.get(id)?.children || []).reduce((sum, child) => sum + descendants(child), 0); return { function: frame.functionName || "(anonymous)", line: frame.lineNumber + 1, file: frame.url || "(minified source)", self_us: self.get(node.id) || 0, total_us: descendants(node.id), sample_count: calls.get(node.id) || 0 }; });
            atomicWrite(path.join(here, "results", `${name}-delivery-${count}.cpuprofile`), JSON.stringify(trace, null, 2) + "\n");
            const topSelf = [...totals].sort((a, b) => b.self_us - a.self_us).slice(0, 15); const topTotal = [...totals].sort((a, b) => b.total_us - a.total_us).slice(0, 15);
            actions.push({ name: `delivery_${count}_trace`, kind: "trace", samples: [], attempts: 1, failures: failure ? [{ status: "script_error", reason: failure, seconds: null }] : [], script_error: failure || undefined, status: failure ? "script_error" : "ok", slow, layout: currentLayout, bytes: { encoded: 0, decoded: 0 }, top_self: topSelf, top_total: topTotal });
            for (const [label, rows] of [["self", topSelf], ["total", topTotal]]) for (const row of rows) console.log(`TRACE ${count} ${label} ${row.function} ${row.file}:${row.line} ${row.self_us}us/${row.total_us}us samples=${row.sample_count}`);
            await cancel(receiver, receiverContext, true);
        }
    }
} catch (e) {
    scriptErrors++; const error = String(e.message || e); console.error(`SCRIPT ERROR RUN: ${error.toUpperCase()}`);
    actions.push({ name: "run", kind: "script_error", samples: [], attempts: 1, failures: [{ status: "script_error", reason: error, seconds: null }], status: "script_error", script_error: error, bytes: { encoded: 0, decoded: 0 }, slow, layout: currentLayout });
} finally {
    if (machineStart) try { setLayout("shop"); } catch (e) { scriptErrors++; console.error(`SCRIPT ERROR RESTORE LAYOUT: ${String(e.message || e).toUpperCase()}`); }
    await receiverContext?.close().catch(() => {}); await ownerContext?.close().catch(() => {}); await browser.close();
}
const machineEnd = shopNote();
    const result = { kind: "browser", name, set: value("--set", "trial"), profile: profileText, settings, slow, layout: explicitLayout || "shop,restaurant", app_search_wait_ms: 500, data_size: dataSize || {}, machine_start: machineStart || {}, machine_end: machineEnd, actions };
const resultPath = path.join(here, "results", `${name}.json`); atomicWrite(resultPath, JSON.stringify(result, null, 2) + "\n");
console.log(`RESULT ${resultPath}`);
if (scriptErrors || actions.some((action) => action.status === "script_error")) process.exitCode = 1;
