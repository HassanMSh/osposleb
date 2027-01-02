// The shared parts of every check. ACTIONS do something, READERS return what the shop shows or saved.
// A step in checklist.json is ["action", ...arguments] or ["expect", "reader", [arguments], "is|has|hasnt|match|near", value].
import { settle } from "./shop.mjs";
import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";

const acceptedColoursPath = fileURLToPath(new URL("../accepted-colours.tsv", import.meta.url));
/** Reads the list of pale places the owner accepted. A wrong row stops the run and names its line. */
export function parseAcceptedColours(text) {
    const rows = [];
    for (const [index, line] of text.split(/\r?\n/).entries()) {
        if (!line || line.startsWith("#")) continue;
        const columns = line.split("\t"); const number = index + 1;
        if (columns.length !== 5) throw new Error(`${acceptedColoursPath}:${number}: expected five columns`);
        const [theme, selector, value, contrast, source] = columns;
        if (!["default", "dark", "tech", "earthy"].includes(theme)) throw new Error(`${acceptedColoursPath}:${number}: unknown theme ${theme}`);
        if (!/^\d+\.\d{2}$/.test(contrast)) throw new Error(`${acceptedColoursPath}:${number}: contrast must have two decimals`);
        if (value.startsWith("/") && value.endsWith("/")) { try { new RegExp(value.slice(1, -1)); } catch { throw new Error(`${acceptedColoursPath}:${number}: the expression cannot be read`); } }
        rows.push({ theme, selector, value, contrast: Number(contrast), source });
    }
    return rows;
}
const acceptedColours = parseAcceptedColours(readFileSync(acceptedColoursPath, "utf8"));

/** Western digits, plain spaces and no direction marks, so Arabic and English pages read the same. */
export function plain(text) {
    return String(text ?? "").replace(/[٠-٩]/g, (d) => "٠١٢٣٤٥٦٧٨٩".indexOf(d)).replace(/٬/g, ",").replace(/٫/g, ".")
        .replace(/[\u200e\u200f\u061c\u2066-\u2069\u202a-\u202e]/g, "").replace(/[\u00a0\u202f]/g, " ").replace(/\s+/g, " ").trim();
}

/** The first number of a text without its currency marks or grouping commas, as text. */
export function amount(text) {
    const t = plain(text); const m = t.match(/\d[\d,]*(?:\.\d+)?/);
    if (!m) return "";
    const before = t.slice(0, m.index); const after = t.slice(m.index + m[0].length);
    const negative = /[-−(]\s*\$?\s*$/.test(before) || /^\s*-(?!\d)/.test(after);
    return (negative ? "-" : "") + m[0].replaceAll(",", "");
}

const esc = (v) => String(v).replaceAll("\\", "\\\\").replaceAll("'", "''");
const first = async (loc, ms = 4000) => { await loc.first().waitFor({ state: "attached", timeout: ms }).catch(() => {}); return (await loc.count()) ? loc.first() : null; };
const text = async (page, sel) => { const l = await first(page.locator(sel)); return l ? plain(await l.innerText()) : "(not on the page)"; };
const go = async (c, url) => { c.response = await c.page.goto(/^http/.test(url) ? url : `${c.shop.base}/${url}`, { waitUntil: "domcontentloaded" }); await settle(c.page); };
const pick = (page, sel, value) => page.locator(sel).first().selectOption(value, { force: true });

/** Rows of the till cart, newest first, each with its form id. */
function cartRow(page, name, nth = 0) { return page.locator("#cart_contents > tr:not(:has(.cart-description-cell))").filter({ hasText: name }).nth(nth); }
async function typeInto(input, value) { await input.fill(String(value)); await input.press("Tab"); }
function recvRow(page, name, nth = 0) { return page.locator("#cart_contents tr.receiving-line").filter({ has: page.locator(".receiving-item-name", { hasText: name }) }).nth(nth); }

/** Reads ids, bounded row batches, and totals from a paged report's JSON parts. */
async function readPagedReportParts(page) {
    return page.evaluate(async () => {
        async function part(values) {
            const url = new URL(window.location.href);
            for (const [key, value] of Object.entries(values)) url.searchParams.set(key, String(value));
            const response = await fetch(url, { credentials: "same-origin", cache: "no-store" });
            if (!response.ok) throw new Error(`Report part returned ${response.status}`);
            return response.json();
        }
        for (let attempt = 0; attempt < 4; attempt++) {
            const ids = (await part({ part: "ids" })).ids;
            const rows = [];
            let changed = false;
            for (let offset = 0; offset < ids.length; offset += 500) {
                const result = await part({ part: "rows", ids: ids.slice(offset, offset + 500).join("-") });
                if (result.changed) { changed = true; break; }
                rows.push(...result.rows);
            }
            if (changed) continue;
            const number = (key) => Number(String(key).split("_", 1)[0]);
            const last = ids.reduce((maximum, id) => Math.max(maximum, number(id)), 0);
            const totals = await part({ part: "totals", last });
            if (totals.count !== ids.length || totals.id_sum !== ids.reduce((sum, id) => sum + number(id), 0)) continue;
            const summary = document.createElement("div");
            summary.innerHTML = totals.html;
            return { rows, summary: [...summary.querySelectorAll(".summary_row")].map((row) => row.innerText) };
        }
        throw new Error("Paged report changed repeatedly while reading its parts");
    });
}
/** The open dialog on top. */
function dialog(page) { return page.locator(".modal.in, .modal.show").last(); }

const saleCount = (shop) => Number(shop.one("SELECT IFNULL(MAX(sale_id),0) FROM ospos_sales"));

export const ACTIONS = {
    // ---- people, screens ----
    async as(c, user, options = {}) { c.user = user; c.page = await c.shop.page(user, options); },
    /** Changes the screen size and waits until the page has not changed for 0.4 s, at most 3 s after its requests ended. */
    async size(c, w, h) { await c.page.setViewportSize({ width: w, height: h }); await settle(c.page); await c.page.evaluate(() => new Promise((resolve) => { let timer; const finish = () => { observer.disconnect(); resolve(); }; const observer = new MutationObserver(() => { clearTimeout(timer); timer = setTimeout(finish, 400); }); observer.observe(document, { childList: true, attributes: true, characterData: true, subtree: true }); timer = setTimeout(finish, 400); setTimeout(finish, 3000); })); },
    async theme(c, name) { await c.shop.theme(c.page, name); await settle(c.page, 200); },
    async open(c, url) { await go(c, url); },
    async reload(c) { await c.page.reload({ waitUntil: "domcontentloaded" }); await settle(c.page); },
    async back(c) { await c.page.goBack({ waitUntil: "domcontentloaded" }).catch(() => {}); await settle(c.page); },
    async press(c, key) { await c.page.keyboard.press(key); await settle(c.page, 300); },
    async typeText(c, value) { await c.page.keyboard.type(String(value)); await settle(c.page, 300); },
    async click(c, sel) { await c.page.locator(sel).first().click(); await settle(c.page, 400); },
    async clickText(c, label) { await dialogOrPage(c).getByText(label, { exact: true }).first().click(); await settle(c.page, 400); },
    async fill(c, sel, value) { const l = c.page.locator(sel).first(); await l.fill(String(value)); await l.dispatchEvent("change"); await settle(c.page, 200); },
    /** Moves a month/day/year date in a box one day back. */
    async setYesterday(c, sel) { const l = c.page.locator(sel).first(); const m = (await l.inputValue()).match(/^(\d+)\/(\d+)\/(\d+)(.*)$/); const d = new Date(Date.UTC(+m[3], +m[1] - 1, +m[2] - 1)); await l.evaluate((e, v) => { e.value = v; }, `${String(d.getUTCMonth() + 1).padStart(2, "0")}/${String(d.getUTCDate()).padStart(2, "0")}/${d.getUTCFullYear()}${m[4]}`); },
    /** Opens the category of a dish when needed, then presses the dish. */
    async tapDish(c, id) { const b = c.page.locator(`button[name=item][value='${id}']`).first(); if (!(await b.isVisible())) { const name = c.shop.one(`SELECT category FROM ospos_items WHERE item_id=${id}`); await c.page.locator("[data-restaurant-category]").filter({ hasText: name }).first().click(); await settle(c.page, 200); } await b.click(); await settle(c.page, 400); },
    async choose(c, sel, value) { await pick(c.page, sel, value); await settle(c.page, 300); },
    async tick(c, sel, on = true) { const l = c.page.locator(sel).first(); if ((await l.isChecked()) !== on) await l.evaluate((e) => e.click()); await settle(c.page, 200); },
    async wait(c, ms) { await c.page.waitForTimeout(ms); },
    /** Waits until something is on the screen. */
    async waitFor(c, sel, ms = 8000) { await c.page.locator(sel).first().waitFor({ timeout: ms }); },
    async signOut(c) { await go(c, "home/logout"); },
    async signInAs(c, user, password = "pointofsale") { await c.shop.signIn(c.page, user, password); },
    /** Signs in by hand and waits up to ms for the page that answers. Without an answer the old page stays, so the next expected value fails. */
    async tryPassword(c, user, password, ms = 15000) { await go(c, "login"); await c.page.fill("input[name=username]", user); await c.page.fill("input[name=password]", password); await c.page.evaluate(() => { window.qaOldPage = true; }); await c.page.keyboard.press("Enter"); await c.page.waitForFunction(() => !window.qaOldPage && document.readyState !== "loading", null, { timeout: ms }).catch(() => {}); await settle(c.page, 500); },
    async expireSession(c) { c.shop.sql("DELETE FROM ospos_sessions"); },
    async offline(c, on = true) { await c.page.context().setOffline(on); },
    /** Lets the next request to a path reach the shop but loses its answer, after a wait when one is given. */
    async loseAnswer(c, path, ms = 0) { let done = false; await c.page.route(`**/${path}*`, async (r) => { if (done) return r.continue(); done = true; await r.fetch().catch(() => {}); await new Promise((ok) => setTimeout(ok, ms)); await r.abort(); }); },
    /** Lets the next request to a path reach the shop at once but holds its answer back. */
    async slowAnswer(c, path, ms) { let done = false; await c.page.route(`**/${path}*`, async (r) => { if (done) return r.continue(); done = true; const a = await r.fetch(); await new Promise((ok) => setTimeout(ok, ms)); await r.fulfill({ response: a }).catch(() => {}); }); },
    /** Stops the next request to a path before it reaches the shop, like a network break of a moment. */
    async dropRequest(c, path) { let done = false; await c.page.route(`**/${path}*`, async (r) => { if (done) return r.continue(); done = true; await r.abort(); }); },
    async slow(c, path, ms) { await c.page.route(`**/${path}*`, async (r) => { await new Promise((ok) => setTimeout(ok, ms)); await r.continue().catch(() => {}); }); },
    async set(c, values) { c.shop.set(values); },
    async sql(c, label, query) { c.shop.sql(query.replaceAll("$SALE", c.sale ?? 0)); },
    /** Sends a request straight to an address with the signed-in session, without the page's buttons. */
    async send(c, method, url, form = {}) {
        c.answer = await c.page.evaluate(async ({ u, method, form }) => {
            const r = await fetch(u, method === "GET" ? {} : { method, body: new URLSearchParams(form), headers: { "X-Requested-With": "XMLHttpRequest" } });
            return { status: r.status, url: r.url, text: (await r.text()).slice(0, 20000) };
        }, { u: `${c.shop.base}/${url.replaceAll("$SALE", c.sale ?? 0)}`, method, form });
    },
    async remember(c, key, reader, args = []) { c.memory[key] = await READERS[reader](c, ...args); },

    /** Two people do something at the same moment: [[user, action, ...args], ...]. */
    async both(c, list) {
        const pages = []; for (const [user] of list) pages.push(await c.shop.page(user));
        c.together = await Promise.all(list.map(async ([, action, ...args], i) => { const own = { ...c, page: pages[i] }; try { await ACTIONS[action](own, ...args); return "done"; } catch (e) { return `stopped: ${e.message.split("\n")[0].slice(0, 120)}`; } }));
    },
    async doubleClick(c, sel) { await c.page.locator(sel).first().evaluate((e) => { e.click(); e.click(); }); await settle(c.page, 900); const id = saleCount(c.shop); if (id) c.sale = id; },
    /** Keeps a picture of this moment; the end of every check is always kept. */
    async shot(c, name) { await c.shoot(name); },
    /** Takes a picture of every part of the open window, from its top to its bottom. Stops when the window hides a part that cannot be scrolled to. */
    async shotParts(c, name) {
        const body = c.page.locator(".modal.in .modal-body, .modal.show .modal-body").last(); if (!(await body.count())) throw new Error("There is no open dialog");
        const scrollTo = (y) => body.evaluate((e, top) => { e.scrollTop = top; return { at: e.scrollTop, height: e.clientHeight, left: e.scrollHeight - e.clientHeight - e.scrollTop }; }, y);
        if (await body.evaluate((e) => e.getBoundingClientRect().bottom > innerHeight + 1)) throw new Error("The window goes below the screen, so its end cannot be seen");
        let now = await scrollTo(0); await c.shoot(`${name}-1`);
        for (let part = 2; now.left > 1; part += 1) { const before = now.at; now = await scrollTo(before + Math.max(1, now.height - 60)); if (now.at <= before) throw new Error("The window hides a part that cannot be scrolled to"); await c.shoot(`${name}-${part}`); }
    },

    // ---- till ----
    async till(c) { await go(c, "sales"); },
    async scan(c, ...codes) { for (const code of codes) { await c.page.fill("#item", String(code)); await c.page.press("#item", "Enter"); await settle(c.page, 150); } },
    /** Types part of a name, waits for the list and picks the entry. */
    async search(c, part, entry) {
        await c.page.locator("#item").click(); await c.page.locator("#item").pressSequentially(part, { delay: 20 });
        const row = c.page.locator("ul.ui-autocomplete:visible li").filter({ hasText: entry }).first();
        await row.waitFor({ timeout: 8000 }); await row.click(); await settle(c.page, 300);
    },
    async quickOpen(c) { await c.page.click("#quick_categories_button"); await c.page.locator("#quick_categories_modal.in").waitFor(); await settle(c.page, 350); },
    async quickAdd(c, name, group = "") {
        const root = group === "offers" ? c.page.locator("#quick-category-offers") : group === "boxes" ? c.page.locator("#quick-category-boxes") : c.page.locator("#quick_categories_modal");
        await root.locator("button.quick-category-item").filter({ hasText: name }).first().click(); await settle(c.page, 350);
    },
    async quickClose(c) { await c.page.click(".quick-category-close"); await c.page.locator("#quick_categories_modal").waitFor({ state: "hidden" }); await settle(c.page); },
    async qty(c, name, value, nth = 0) { await typeInto(cartRow(c.page, name, nth).locator("input[name=quantity]"), value); await settle(c.page, 250); },
    async discount(c, name, value, nth = 0) { await typeInto(cartRow(c.page, name, nth).locator("input[name=discount]"), value); await settle(c.page, 250); },
    async price(c, name, value, nth = 0) { await typeInto(cartRow(c.page, name, nth).locator("input[name=price]"), value); await settle(c.page, 250); },
    async saleDiscount(c, value) { await c.page.fill("#sale_discount_input", String(value)); await c.page.click("#apply_sale_discount_button"); await settle(c.page, 250); },
    async trash(c, name, nth = 0) { await cartRow(c.page, name, nth).locator(".cart-delete-button").click(); await settle(c.page, 350); },
    async removeLine(c, name, nth = 0) { await ACTIONS.trash(c, name, nth); await c.page.click("#remove_line_confirm"); await settle(c.page, 400); },
    async mode(c, value) { await pick(c.page, "select[name=mode]", value); await settle(c.page, 400); },
    async helper(c, currency, value) { await pick(c.page, "#change_helper_currency", currency); await c.page.fill("#change_helper_amount", String(value)); await settle(c.page, 200); },
    /** Presses Complete. A taken-back sale keeps its number, so finished sales are compared, not the highest number. */
    async complete(c, name = "") {
        const finished = () => new Set(c.shop.sql("SELECT sale_id FROM ospos_sales WHERE sale_status=0").map((r) => Number(r[0]))); const before = finished();
        await c.page.locator("#complete_sale_button, #finish_sale_button").first().click(); await c.page.waitForURL(/addPaymentAndComplete|complete|receipt/i, { timeout: 8000 }).catch(() => {}); await settle(c.page, 250);
        const added = [...finished()].filter((id) => !before.has(id)); c.saved = added.length > 0; if (c.saved) { c.sale = Math.max(...added); if (name) c.sales[name] = c.sale; }
    },
    /** Types a discount and stays in the box, like a cashier who presses F12 at once. */
    async typeDiscount(c, name, value) { const l = cartRow(c.page, name).locator("input[name=discount]"); await l.click(); await l.press("Control+a"); await l.pressSequentially(String(value)); },
    /** Clicks something that opens a new window and goes on in that window. */
    async openWindow(c, sel) { const [w] = await Promise.all([c.page.waitForEvent("popup"), c.page.locator(sel).first().click()]); c.page = w; await w.waitForLoadState("domcontentloaded"); await settle(w, 800); },
    /** Presses a Print label button in the item form, asks for copies and goes on in the label window. */
    async labelCopies(c, sel, copies) { await c.page.locator(sel).first().click(); await settle(c.page, 700); const d = dialog(c.page); await d.locator("input:visible").first().fill(String(copies)); const [w] = await Promise.all([c.page.waitForEvent("popup"), d.locator(".modal-footer button").first().click()]); c.page = w; await w.waitForLoadState("domcontentloaded"); await settle(w, 800); },
    async suspend(c) { await c.page.click("#suspend_sale_button"); await settle(c.page, 400); },
    async cancelSale(c) { await c.page.click("#cancel_sale_button"); await settle(c.page, 400); },
    async heldList(c) { await c.page.click("#show_suspended_sales_button"); await dialog(c.page).locator("#suspended_sales_table").waitFor(); await settle(c.page, 300); },
    async resume(c, nth = 0) { await ACTIONS.heldList(c); await c.page.locator("#suspended_sales_table input[type=submit]").nth(nth).click(); await settle(c.page, 400); },
    async sell(c, ...codes) { await ACTIONS.till(c); await ACTIONS.scan(c, ...codes); await ACTIONS.complete(c); },
    /** Scans a receipt's barcode while in Return mode. */
    async scanReceipt(c, name = "") { await ACTIONS.scan(c, `POS ${name ? c.sales[name] : c.sale}`); },
    async receipt(c, name = "") { await go(c, `sales/receipt/${name ? c.sales[name] : c.sale}`); },
    async returnMode(c, kind = "return") { await ACTIONS.till(c); await ACTIONS.mode(c, kind); },

    // ---- receivings ----
    async receivings(c) { await go(c, "receivings"); },
    async recvMode(c, value) { await pick(c.page, "#receiving_mode", value); await settle(c.page, 600); },
    async recvScan(c, ...codes) { for (const code of codes) { await c.page.fill("#item", String(code)); await c.page.press("#item", "Enter"); await settle(c.page, 500); } },
    async recvSet(c, name, field, value, nth = 0) {
        const input = recvRow(c.page, name, nth).locator(`[name=${field}]:not([type=hidden])`).first();
        if ((await input.evaluate((e) => e.tagName)) === "SELECT") await input.selectOption(value, { force: true }); else await typeInto(input, value);
        await settle(c.page, 700);
    },
    async recvPercent(c, name, nth = 0) { await recvRow(c.page, name, nth).locator("button.receiving-discount-type").click(); await settle(c.page, 700); },
    async recvRemove(c, name, nth = 0) { await recvRow(c.page, name, nth).locator(".receiving-delete").click(); await settle(c.page, 700); },
    async recvEditItem(c, name, nth = 0) { await recvRow(c.page, name, nth).locator(".receiving-item-edit").click(); await dialog(c.page).locator("#item_form").waitFor(); await settle(c.page, 500); },
    async currency(c, value) { await pick(c.page, "#receiving_currency", value); await settle(c.page, 700); },
    async merchant(c, typed, entry) {
        await c.page.click("#receiving_supplier_name"); await c.page.fill("#receiving_supplier_name", ""); await c.page.locator("#receiving_supplier_name").pressSequentially(typed, { delay: 20 });
        const row = c.page.locator("#receiving_merchant_list .receiving-merchant-option").filter({ hasText: entry }).first(); await row.waitFor({ timeout: 8000 }); await row.click(); await settle(c.page, 600);
    },
    async payWith(c, value) { await pick(c.page, "#payment_types", value); await settle(c.page, 200); },
    async finishReceiving(c) {
        const q = "SELECT IFNULL(MAX(receiving_id),0) FROM ospos_receivings"; const before = Number(c.shop.one(q));
        await c.page.click("#finish_receiving_button"); await c.page.waitForURL(/complete|receipt/i, { timeout: 8000 }).catch(() => {}); await settle(c.page, 400);
        const after = Number(c.shop.one(q)); c.saved = after > before; if (c.saved) c.receiving = after;
    },
    async receive(c, code, name, qty, cost) { await ACTIONS.receivings(c); await ACTIONS.recvScan(c, code); await ACTIONS.recvSet(c, name, "price", cost); await ACTIONS.recvSet(c, name, "quantity", qty); await ACTIONS.finishReceiving(c); },
    async recvReceiptReturn(c) { await ACTIONS.receivings(c); await ACTIONS.recvMode(c, "return"); await ACTIONS.recvScan(c, `RECV ${c.receiving}`); },

    // ---- items ----
    async itemNew(c) { await go(c, "items"); await c.page.locator("button[data-href^='items/view'], button[data-href*='items/view']").first().click(); await dialog(c.page).locator("#item_form").waitFor(); await settle(c.page, 500); },
    async itemOpen(c, id) { await go(c, "items"); await c.page.locator(`a.modal-dlg[href*='items/view/${id}']`).first().click({ timeout: 8000 }); await dialog(c.page).locator("#item_form").waitFor(); await settle(c.page, 500); },
    async item(c, values) {
        const form = c.page.locator("#item_form");
        for (const [name, value] of Object.entries(values)) {
            const l = form.locator(`[name="${name}"]:not([type=hidden]), [id="${name}"]:not([type=hidden])`).first(); const kind = await l.evaluate((e) => (e.tagName === "SELECT" ? "select" : e.type));
            if (kind === "select") await l.selectOption(String(value), { force: true }); else if (kind === "checkbox" || kind === "radio") await l.setChecked(Boolean(value), { force: true });
            else { await l.fill(String(value)); await l.press("Tab"); }
            await c.page.waitForTimeout(60);
        }
        await settle(c.page, 200);
    },
    async extraBarcode(c, ...codes) { const box = c.page.locator("#extra_barcodes_enabled"); if (!(await box.isChecked())) await box.check({ force: true }); for (const code of codes) { await c.page.fill("#extra_barcode_input", code); await c.page.click("#add_extra_barcode"); await settle(c.page, 300); } },
    async itemSave(c) { await dialog(c.page).locator("#submit").click(); await settle(c.page, 700); },
    async itemSaveNew(c) { await dialog(c.page).locator("#new").click(); await settle(c.page, 900); },
    /** Presses Save in the item window and closes it at once, before the answer comes. */
    async itemSaveAndClose(c) { const d = dialog(c.page); const sent = c.page.waitForRequest(/items\/save\//); await d.locator("#submit").click(); await sent; await d.locator(".close, .bootstrap-dialog-close-button").first().click(); await d.waitFor({ state: "hidden" }); },
    async dialogClose(c) { await dialog(c.page).locator(".close, .bootstrap-dialog-close-button").first().click(); await settle(c.page, 500); },
    async stockChange(c, id, by, comment) { await go(c, "items"); await c.page.locator(`a[href*='items/inventory/${id}']`).first().click(); await dialog(c.page).locator("#newquantity").waitFor(); await c.page.fill("#newquantity", String(by)); await c.page.fill("#trans_comment", comment); await dialog(c.page).locator("#submit").click(); await settle(c.page, 700); },
    async listSearch(c, value) { const l = c.page.locator('input[placeholder="بحث"]:visible, input[placeholder="Search"]:visible').last(); await l.fill(""); await l.pressSequentially(value, { delay: 15 }); await settle(c.page, 1200); },
    async selectRow(c, name) { await c.page.locator("#table tbody tr").filter({ hasText: name }).first().locator("input[name=btSelectItem]").check({ force: true }); await settle(c.page, 200); },

    // ---- expenses, reports, employees ----
    async expense(c, values) { await go(c, "expenses"); await c.page.locator("button[data-href*='expenses/view'], button.modal-dlg").first().click(); await dialog(c.page).locator("form").waitFor(); await settle(c.page, 400); for (const [n, v] of Object.entries(values)) { const l = dialog(c.page).locator(`[name="${n}"]:not([type=hidden])`).first(); if ((await l.evaluate((e) => e.tagName)) === "SELECT") await l.selectOption(String(v), { force: true }); else await typeInto(l, v); } await dialog(c.page).locator("#submit").click(); await settle(c.page, 700); },
    /** Opens a report and caches rows and totals from its paged JSON parts. */
    async report(c, slug, type = "") {
        c.reportParts = null;
        await go(c, `reports/${slug}`); if (type && (await c.page.locator("#input_type").count())) await pick(c.page, "#input_type", type);
        if (await c.page.locator("#generate_report").count()) { await Promise.all([c.page.waitForURL((u) => u.pathname.split("/").length > 4, { timeout: 15000 }).catch(() => {}), c.page.click("#generate_report")]); }
        await settle(c.page, 500);
        if (await c.page.locator(".reports-paged-details").count()) c.reportParts = await readPagedReportParts(c.page);
    },
    async showSales(c) { await go(c, "sales/manage"); await settle(c.page, 600); },
    async employeeOpen(c, id) { await go(c, "employees"); await c.page.locator(`a[href*='employees/view/${id}']`).first().click(); await dialog(c.page).locator("form").waitFor(); await settle(c.page, 400); },
    async employeeNew(c) { await go(c, "employees"); await c.page.locator("button[data-href*='employees/view']").first().click(); await dialog(c.page).locator("form").waitFor(); await settle(c.page, 400); },
    async dialogTab(c, href) { await dialog(c.page).locator(`a[href='${href}']`).click(); await settle(c.page, 700); },
    async dialogSave(c) { await dialog(c.page).locator("#submit").click(); await settle(c.page, 700); },
};

function dialogOrPage(c) { return c.page.locator(".modal.in").last().or(c.page.locator("body")).last(); }

const saleValue = (sql) => (c, name = "") => c.shop.one(sql.replaceAll("$ID", name ? c.sales[name] : c.sale ?? 0)) ?? "";
const fixed = (v) => (v === null || v === "" ? "" : Number(v).toFixed(2));

export const READERS = {
    // ---- the page ----
    async path(c) { return new URL(c.page.url()).pathname.replace(/^\//, ""); },
    async page(c) { return plain(await c.page.locator("body").innerText()); },
    async text(c, sel) { return text(c.page, sel); },
    async amount(c, sel) { return amount(await text(c.page, sel)); },
    async value(c, sel) { const l = await first(c.page.locator(sel)); return l ? plain(await l.inputValue()) : "(not on the page)"; },
    /** How often a text stands on the page. */
    async times(c, value) { return String(plain(await c.page.locator("body").innerText()).split(value).length - 1); },
    async count(c, sel) { return String(await c.page.locator(sel).count()); },
    async visible(c, sel) { const l = c.page.locator(sel).first(); return (await l.count()) && (await l.isVisible()) ? "yes" : "no"; },
    async enabled(c, sel) { const l = c.page.locator(sel).first(); return (await l.count()) && (await l.isEnabled()) ? "yes" : "no"; },
    async focus(c) { return c.page.evaluate(() => document.activeElement?.id || document.activeElement?.tagName || ""); },
    async attr(c, sel, name) { const l = await first(c.page.locator(sel)); return l ? String(await l.getAttribute(name)) : "(not on the page)"; },
    async dir(c) { return c.page.evaluate(() => document.documentElement.dir || getComputedStyle(document.body).direction); },
    async status(c) { return String(c.answer?.status ?? ""); },
    async answer(c) { return plain(c.answer?.text ?? ""); },
    async answerPath(c) { return new URL(c.answer.url).pathname.replace(/^\//, ""); },
    /** "refused" when a direct request ended on the no-access page, the login page or an error answer. */
    async access(c) { const a = c.answer; return a.status >= 400 || /no_access|\/login/.test(a.url) || /"success":\s*false/.test(a.text) ? "refused" : "allowed"; },
    async dialogs(c) { return c.page.dialogs.join(" | "); },
    async printed(c) { return String(c.page.jobs.n); },
    async memory(c, key) { return c.memory[key]; },
    async note(c) { return plain((await c.page.locator("[data-notify=container], .alert:visible, .modal.in .alert, .modal.in label.error:visible, .modal.in .has-error .help-block:visible, #error_message_box:visible").allInnerTexts()).join(" | ")); },
    /** Finds text cut off, covering its neighbour or running out of the screen, and text too faint to read. */
    /** Names the till fades on purpose are not counted as cut off. */
    async layout(c, root = "body") { return c.page.evaluate(LAYOUT, [root, false]); },
    /** Finds text whose contrast is too low to read. */
    async faint(c, root = "body") { return c.page.evaluate(LAYOUT, [root, true, acceptedColours]); },

    // ---- till ----
    async due(c) { return amount(await text(c.page, "#sale_amount_due")); },
    async dueLL(c) { return amount(await text(c.page, "#sale_amount_due_lbp")); },
    async totalUsd(c) { return amount(await text(c.page, "#sale_total")); },
    async totalLL(c) { return amount(await text(c.page, "#sale_total_lbp")); },
    async vatShown(c) { const rows = (await c.page.locator("#sale_totals tr").allInnerTexts()).map(plain).filter((t) => /VAT/.test(t)); return rows.reduce((s, t) => s + Number(amount(t.replace(/\d+(\.\d+)?\s*%/, "")) || 0), 0).toFixed(2); },
    async lines(c) { return String(await c.page.locator("#cart_contents .cart-delete-button").count()); },
    async lineTotalLL(c, name, nth = 0) { return amount(await cartRow(c.page, name, nth).locator(".till-line-total").innerText()); },
    async lineTotalUsd(c, name, nth = 0) { return amount(await cartRow(c.page, name, nth).locator("td:has(.till-line-total) small").innerText()); },
    async lineQty(c, name, nth = 0) { return cartRow(c.page, name, nth).locator("input[name=quantity]").inputValue(); },
    async lineDiscount(c, name, nth = 0) { return cartRow(c.page, name, nth).locator("input[name=discount]").inputValue(); },
    async linePrice(c, name, nth = 0) { const i = cartRow(c.page, name, nth).locator("input[name=price]"); return amount((await i.count()) ? await i.first().inputValue() : await cartRow(c.page, name, nth).locator("td").nth(1).innerText()); },
    async lineText(c, name, nth = 0) { return plain(await cartRow(c.page, name, nth).innerText()); },
    async notice(c) { return plain((await c.page.locator("#till_notice, #quick_categories_notice:visible").allInnerTexts()).join(" ")); },
    async change(c) { return `${amount(await text(c.page, "#change_helper_dollars"))} / ${amount(await text(c.page, "#change_helper_pounds"))}`; },
    async helper(c) { return `${await c.page.locator("#change_helper_currency").inputValue()} ${await c.page.locator("#change_helper_amount").inputValue()}`.trim(); },
    async modeNow(c) { return c.page.locator("select[name=mode]").inputValue(); },
    async quickCount(c, name) { return amount(await c.page.locator("#quick_categories_modal button.quick-category-item").filter({ hasText: name }).first().locator(".quick-category-count").textContent()); },

    // ---- receipt ----
    async receiptText(c) { return text(c.page, "#receipt_wrapper"); },
    async receiptTotal(c) { const r = c.page.locator("#receipt_wrapper tr").filter({ hasText: /المجموع المطلوب دفعه|TOTAL TO PAY/i }).first(); return amount(await r.locator("td.total-value").first().innerText()); },
    async receiptLL(c) { const r = c.page.locator("#receipt_wrapper tr").filter({ hasText: /المجموع المطلوب دفعه|TOTAL TO PAY/i }).first(); return amount(await r.locator("xpath=following-sibling::tr[1]").innerText()); },

    // ---- saved sale ----
    async saved(c) { return c.saved ? "yes" : "no"; },
    saleVat: async (c, n) => fixed(saleValue("SELECT IFNULL(SUM(sale_tax_amount),0) FROM ospos_sales_taxes WHERE sale_id=$ID")(c, n)),
    salePaid: async (c, n) => fixed(saleValue("SELECT IFNULL(SUM(payment_amount),0) FROM ospos_sales_payments WHERE sale_id=$ID")(c, n)),
    saleLL: async (c, n) => saleValue("SELECT lbp_total FROM ospos_sales WHERE sale_id=$ID")(c, n),
    saleStatus: async (c, n) => saleValue("SELECT sale_status FROM ospos_sales WHERE sale_id=$ID")(c, n),
    salePayType: async (c, n) => saleValue("SELECT GROUP_CONCAT(payment_type) FROM ospos_sales_payments WHERE sale_id=$ID")(c, n),
    async salesSaved(c) { return c.shop.one("SELECT COUNT(*) FROM ospos_sales WHERE sale_status=0"); },
    async held(c) { return c.shop.one("SELECT COUNT(*) FROM ospos_sales WHERE sale_status=1"); },
    async stock(c, id) { return String(Number(c.shop.one(`SELECT quantity FROM ospos_item_quantities WHERE item_id=${Number(id)} AND location_id=1`))); },
    async stockLog(c, id) { return String(Number(c.shop.one(`SELECT IFNULL(SUM(trans_inventory),0) FROM ospos_inventory WHERE trans_items=${Number(id)}`))); },
    async audit(c) { return plain(c.shop.sql("SELECT * FROM ospos_audit_log ORDER BY 1").map((r) => r.join(" ")).join(" | ")); },
    async db(c, label, query) { return c.shop.sql(query.replaceAll("$SALE", c.sale ?? 0).replaceAll("$RECV", c.receiving ?? 0)).map((r) => r.join(" ")).join(" | "); },

    // ---- receivings ----
    async recvLine(c, name, part, nth = 0) { const r = recvRow(c.page, name, nth); if (!(await r.count())) return "(no line)"; const l = r.locator(`[data-live="${part}"]`).first(); return (await l.count()) ? plain(await l.innerText()) : "(not on the page)"; },
    async recvAmount(c, name, part, nth = 0) { return amount(await READERS.recvLine(c, name, part, nth)); },
    async recvField(c, name, field, nth = 0) { const l = recvRow(c.page, name, nth).locator(`[name=${field}]`).first(); return (await l.count()) ? plain(await l.inputValue()) : "(not on the page)"; },
    async recvUnits(c, name, nth = 0) { return plain((await recvRow(c.page, name, nth).locator("select[name=pack_unit] option").allTextContents()).join(" ")); },
    async recvTotal(c, part) { return amount(await text(c.page, `[data-live="${part}"]`)); },
    async recvLines(c) { return String(await c.page.locator("#cart_contents tr.receiving-line").count()); },

    // ---- saved item ----
    async itemField(c, code, field) { const r = c.shop.one(`SELECT ${field} FROM ospos_items WHERE item_number='${esc(code)}' ORDER BY item_id DESC LIMIT 1`); return r === null ? "(no item)" : r; },
    async itemByName(c, name, field) { const r = c.shop.one(`SELECT ${field} FROM ospos_items WHERE name='${esc(name)}' ORDER BY item_id DESC LIMIT 1`); return r === null ? "(no item)" : r; },

    // ---- reports ----
    /** Returns one report footer amount, using fetched paged totals when available. */
    async summary(c, label) { const rows = (c.reportParts?.summary ?? await c.page.locator("#report_summary .summary_row, #chart_report_summary .summary_row").allInnerTexts()).map(plain); const r = rows.find((x) => x.startsWith(label + ":")); return r ? amount(r.slice(label.length + 1)) : `(no line ${label}; the page has: ${rows.join(" | ")})`; },
    /** Returns the report's summary text from fetched parts or the existing page. */
    async summaryText(c) { return plain(c.reportParts ? c.reportParts.summary.join(" ") : (await c.page.locator("#report_summary, #chart_report_summary").allInnerTexts()).join(" ")); },
    /** Returns all visible report row values from fetched parts or the existing page. */
    async table(c) { return c.reportParts ? plain(c.reportParts.rows.map((row) => Object.entries(row).filter(([key]) => !["edit", "key"].includes(key)).map(([, value]) => value).join(" ")).join(" ")) : text(c.page, "#table_holder"); },
    /** Returns the first report row containing the requested name. */
    async row(c, name) { if (c.reportParts) { const row = c.reportParts.rows.find((item) => Object.entries(item).some(([key, value]) => !["edit", "key"].includes(key) && plain(value).includes(name))); return row ? plain(Object.entries(row).filter(([key]) => !["edit", "key"].includes(key)).map(([, value]) => value).join(" ")) : "(no row)"; } const l = c.page.locator("#table tbody tr, .fixed-table-body tbody tr").filter({ hasText: name }).first(); return (await first(l)) ? plain(await l.innerText()) : "(no row)"; },
    async figure(c, id) { return amount(await text(c.page, `#sales-period-${id}`)); },
    async overview(c, id) { return amount(await text(c.page, `#reports-overview-${id}`)); },
};

/** Runs in the page: reports text that is cut off, off the screen or below the readable contrast. */
function LAYOUT([rootSelector, faint, accepted = []]) {
    const root = document.querySelector(rootSelector); if (!root) return "(not on the page)";
    const found = []; const width = document.documentElement.clientWidth;
    const add = (message) => { if (!faint || !found.includes(message)) found.push(message); };
    if (!faint && document.documentElement.scrollWidth > width + 2) found.push(`page wider than the screen by ${document.documentElement.scrollWidth - width}px`);
    const rgb = (v) => { const m = v.match(/^rgba?\((.*)\)$/); if (m) { const p = m[1].replaceAll(",", " ").replace("/", " / ").trim().split(/\s+/); const alpha = p[3] === "/" ? p[4] : p[3]; return [Number(p[0]), Number(p[1]), Number(p[2]), alpha === undefined ? 1 : Number(alpha)]; } const s = v.match(/^color\(srgb\s+([\d.e+-]+)\s+([\d.e+-]+)\s+([\d.e+-]+)(?:\s*\/\s*([\d.e+-]+))?\s*\)$/i); if (s) return [...[1, 2, 3].map((i) => Math.min(1, Math.max(0, Number(s[i]))) * 255), s[4] === undefined ? 1 : Number(s[4])]; return null; };
    const lum = ([r, g, b]) => { const f = (x) => { x /= 255; return x <= 0.03928 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4; }; return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b); };
    const over = (a, b) => { const k = a[3] ?? 1; return [0, 1, 2].map((i) => a[i] * k + b[i] * (1 - k)); };
    const blend = (a, b) => { const alpha = a[3] + b[3] * (1 - a[3]); return [...[0, 1, 2].map((i) => alpha ? (a[i] * a[3] + b[i] * b[3] * (1 - a[3])) / alpha : 0), alpha]; };
    const seen = new Set();
    for (const el of root.querySelectorAll("*")) {
        const own = [...el.childNodes].filter((n) => n.nodeType === 3 && n.textContent.trim()).map((n) => n.textContent.trim()).join(" ") || (["INPUT", "SELECT"].includes(el.tagName) && el.type !== "hidden" ? el.value : "");
        if (!own || (!faint && seen.has(own))) continue;
        const box = el.getBoundingClientRect(); const s = getComputedStyle(el);
        if (!box.width || !box.height || box.width < 3 || s.visibility === "hidden" || Number(s.opacity) === 0 || el.closest(".sr-only,.ui-helper-hidden-accessible,[aria-hidden=true],option") || ["checkbox", "radio"].includes(el.type)) continue;
        seen.add(own); const fullText = own.replace(/\s+/g, " ").trim(); const label = fullText.slice(0, 40);
        if (!faint && (box.right < 0 || box.left > width || box.left < -4 || box.right > width + 4) && !el.closest(".fixed-table-body,.table-responsive")) found.push(`off the screen: ${label}`);
        if (!faint && !el.classList.contains("mk-fade") && el.scrollWidth > el.clientWidth + 3 && s.overflowX !== "visible" && s.textOverflow !== "ellipsis" && el.clientWidth > 0 && el.tagName !== "SELECT") found.push(`cut off: ${label}`);
        if (el.disabled || el.closest("[disabled],.disabled")) continue;
        let opacity = 1; if (faint) for (let p = el; p; p = p.parentElement) opacity *= Number(getComputedStyle(p).opacity); if (!opacity) continue;
        const layers = []; let e = el; let picture = false;
        while (e) { const st = getComputedStyle(e); if (st.backgroundImage !== "none") { picture = true; break; } const value = st.backgroundColor; const b = rgb(value); if (!b) { if (faint && value !== "transparent" && value !== "rgba(0, 0, 0, 0)") add(`colour not read (${value}): ${label}`); picture = true; break; } if (b[3] > 0) { layers.push(b); if (b[3] === 1) break; } e = e.parentElement; }
        const foreground = rgb(s.color); if (!foreground) { if (faint) add(`colour not read (${s.color}): ${label}`); continue; }
        if (picture) continue;
        let bg = [255, 255, 255]; for (const l of layers.reverse()) bg = over(l, bg);
        let fg = over(foreground, bg);
        // A see-through box fades its text and its background together over what is behind it.
        if (opacity < 1) { let front = foreground; let back = [0, 0, 0, 0]; for (let p = el; p; p = p.parentElement) { const st = getComputedStyle(p); const own = rgb(st.backgroundColor) ?? [0, 0, 0, 0]; [front, back] = [front, back].map((c) => { const c2 = blend(c, own); c2[3] *= Number(st.opacity); return c2; }); } bg = over(back, [255, 255, 255]); fg = over(front, [255, 255, 255]); }
        const a = lum(fg); const b = lum(bg); const ratio = (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
        if (!faint) continue;
        const large = parseFloat(s.fontSize) >= 24 || (parseFloat(s.fontSize) >= 18.6 && Number(s.fontWeight) >= 700);
        if (ratio < (large ? 2 : 3)) {
            const theme = document.documentElement.getAttribute("data-ospos-theme") || "default";
            const row = accepted.find((item) => {
                if (item.theme !== theme || !el.matches(item.selector)) return false;
                if (item.value.startsWith("/") && item.value.endsWith("/")) { if (!new RegExp(item.value.slice(1, -1)).test(fullText)) return false; }
                else if (!item.value.split(" | ").includes(fullText)) return false;
                return true;
            });
            const rounded = Number(ratio.toFixed(2));
            if (row && rounded >= row.contrast) continue;
            const message = row ? `too faint (${rounded.toFixed(2)}, accepted at ${row.contrast.toFixed(2)}): ${label}` : `too faint (${ratio.toFixed(1)}): ${label}`;
            add(message);
        }
    }
    return found.length ? `${found.length > 12 ? `${found.length} found, the first 12: ` : ""}${found.slice(0, 12).join(" | ")}` : "ok";
}
