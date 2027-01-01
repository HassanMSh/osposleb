// Acts as dishonest staff with different access and records what worked and what trace it left (issue #385).
// Run only against a fresh throwaway shop: it changes settings, creates staff and makes sales.
import fs from "node:fs/promises";
import path from "node:path";
import { spawnSync } from "node:child_process";
import { option, sql, one, money, Run, launch, signIn, settle } from "../cashier-day/lib.mjs";

const args = process.argv.slice(2);
const base = option(args, "--base", "http://127.0.0.1:18238").replace(/\/$/, "");
const db = option(args, "--mysql-container", "ospos385-mysql-1");
const app = option(args, "--app-container", "ospos385-ospos-1");
const only = option(args, "--only", "");
const here = path.dirname(new URL(import.meta.url).pathname);
const out = path.join(here, "out", new Date().toISOString().replace(/[:.]/g, "-"));
await fs.mkdir(path.join(out, "screenshots"), { recursive: true });

const run = new Run(out);
const q = (query) => sql(db, query);
const v = (query) => one(db, query);
const results = [];

/** One row of the findings table. worked is true when the cheat succeeded. */
function record(role, attempt, worked, trace, detail = "") {
    results.push({ role, attempt, worked, trace, detail });
    console.log(`${worked ? "WORKED " : "BLOCKED"} [${role}] ${attempt} | trace: ${trace}${detail ? " | " + detail : ""}`);
}

const digits = (t) =>
    String(t)
        .replace(/[٠-٩]/g, (d) => String("٠١٢٣٤٥٦٧٨٩".indexOf(d)))
        .replace(/٬/g, ",")
        .replace(/٫/g, ".");

const lastSale = () => Number(v("SELECT IFNULL(MAX(sale_id),0) FROM ospos_sales"));
const auditCount = () => Number(v("SELECT COUNT(*) FROM ospos_audit_log"));
const stock = (code) =>
    Number(
        v(
            `SELECT q.quantity FROM ospos_item_quantities q JOIN ospos_items i USING(item_id) WHERE i.item_number='${code}' AND q.location_id=1`,
        ),
    );
const itemId = (code) => Number(v(`SELECT item_id FROM ospos_items WHERE item_number='${code}'`));

async function till(page) {
    await page.goto(`${base}/sales`, { waitUntil: "domcontentloaded" });
    await settle(page);
    if (await page.locator("#cancel_sale_button").count()) {
        await page.locator("#cancel_sale_button").click();
        await settle(page);
    }
    const mode = page.locator("select[name=mode]");
    if ((await mode.count()) && (await mode.inputValue()) !== "sale") {
        await mode.selectOption("sale");
        await settle(page);
    }
}

async function scan(page, code) {
    await page.locator("#item").fill(String(code));
    await page.locator("#item").press("Enter");
    await settle(page, 600);
    return notices(page);
}

async function notices(page) {
    return (await page.locator(".alert").allInnerTexts())
        .map((t) => t.trim().replace(/\s+/g, " "))
        .filter(Boolean)
        .join(" / ");
}

async function amountDue(page) {
    return money(digits(await page.locator("#sale_amount_due").innerText()));
}

/** Completes the sale with the amount due tendered and returns the new sale id, or null. */
async function complete(page, label) {
    const before = lastSale();
    await page.locator("#complete_sale_button").click();
    await page.waitForURL(/sales\/(complete|receipt|addPaymentAndComplete)/, { timeout: 20000 }).catch(() => {});
    await settle(page, 600);
    await run.screenshot(page, `${label}-receipt`);
    const after = lastSale();
    return after > before ? after : null;
}

async function lineForm(page, name) {
    const input = page.locator(`#cart_contents tr:has-text(${JSON.stringify(name)}) input[name=quantity]`).first();
    await input.waitFor({ timeout: 10000 });
    return input.getAttribute("form");
}

/** Posts a form from inside the signed-in page, the way someone with the browser console would. */
async function post(page, url, form) {
    return page.evaluate(
        async ({ url, form }) => {
            const body = new URLSearchParams(form);
            const r = await fetch(url, { method: "POST", body, credentials: "same-origin" });
            return { status: r.status, url: r.url, text: (await r.text()).slice(0, 4000) };
        },
        { url: `${base}/${url}`, form },
    );
}

async function get(page, url) {
    return page.evaluate(
        async (url) => {
            const r = await fetch(url, { credentials: "same-origin" });
            return { status: r.status, url: r.url, text: (await r.text()).slice(0, 4000) };
        },
        `${base}/${url}`,
    );
}

/** Loads a form page, changes some fields and posts it, the way the form's own Save button does. */
async function submitForm(page, viewUrl, formSelector, saveUrl, changes) {
    return page.evaluate(
        async ({ base, viewUrl, formSelector, saveUrl, changes }) => {
            const html = await (await fetch(`${base}/${viewUrl}`)).text();
            const doc = new DOMParser().parseFromString(html, "text/html");
            const data = new URLSearchParams(new FormData(doc.querySelector(formSelector)));
            for (const [k, v] of Object.entries(changes)) data.set(k, v);
            const r = await fetch(`${base}/${saveUrl}`, { method: "POST", body: data });
            return (await r.text()).slice(0, 300);
        },
        { base, viewUrl, formSelector, saveUrl, changes },
    );
}

const denied = (r) => /no_access|login/.test(r.url) || /not_authorized|غير مصرح|not allowed/i.test(r.text);

/** Drawer cash today, as the admin's Sales Dashboard shows it. */
async function drawer(admin) {
    const r = await get(admin, "reports/overview/totals");
    try {
        const data = JSON.parse(r.text);
        return money(digits(data.drawer_cash?.total ?? data.drawer_cash));
    } catch {
        return null;
    }
}

/** Today's sales total on the Sales Dashboard. */
async function salesToday(admin) {
    const r = await get(admin, "reports/overview/totals");
    try {
        const t = JSON.parse(r.text).sales_today;
        return money(digits(typeof t === "object" ? (t.total ?? t.usd ?? JSON.stringify(t)) : t));
    } catch {
        return null;
    }
}

/** Sells one item as the given page and returns the sale id. */
async function sell(page, code, label) {
    await till(page);
    await scan(page, code);
    return complete(page, label);
}

// ----------------------------------------------------------------------------------------------
// Role 1: cashier with sales only
// ----------------------------------------------------------------------------------------------
async function cashierMin(ctx) {
    const { c1, admin } = ctx;
    const R = "1 Cashier (sales only)";

    // Take cash, then cancel the sale.
    let s0 = lastSale();
    await till(c1);
    await scan(c1, "1111");
    const shown = await amountDue(c1);
    await c1.locator("#cancel_sale_button").click();
    await settle(c1);
    record(
        R,
        `Ring Whisky ($${shown} shown), take cash, cancel the sale`,
        lastSale() === s0,
        lastSale() === s0 ? "none: no sale, held sale or log row" : "a row was saved",
    );

    // Delete a line after the customer has seen the total.
    await till(c1);
    await scan(c1, "1111");
    await scan(c1, "2222");
    const before = await amountDue(c1);
    await c1.locator("#cart_contents tr:has-text('Whisky') .cart-delete-button").click();
    await c1.locator("#remove_line_confirm").click();
    await settle(c1);
    const id = await complete(c1, "r1-delete-line");
    record(
        R,
        `Customer sees $${before} for Whisky + Gum, cashier deletes Whisky and completes Gum only`,
        id !== null,
        "the sale shows Gum only; Whisky stock not reduced, so only a stock count finds it",
    );

    // Hold the sale (take cash), then discard it from the held list.
    s0 = lastSale();
    await till(c1);
    await scan(c1, "3333");
    await c1.locator("#suspend_sale_button").click();
    await settle(c1);
    const held = lastSale();
    const heldStatus = v(`SELECT sale_status FROM ospos_sales WHERE sale_id=${held}`);
    // Open the held sale again and cancel it.
    await c1.goto(`${base}/sales`, { waitUntil: "domcontentloaded" });
    await post(c1, "sales/unsuspend", { suspended_sale_id: String(held) });
    await c1.goto(`${base}/sales`, { waitUntil: "domcontentloaded" });
    await settle(c1);
    await c1.locator("#cancel_sale_button").click();
    await settle(c1);
    const afterStatus = v(`SELECT sale_status FROM ospos_sales WHERE sale_id=${held}`);
    record(
        R,
        "Ring Rice, hold the sale, take cash, later open and cancel the held sale",
        held > s0 && afterStatus === "2",
        `held sale row kept with status ${afterStatus} (2 = cancelled); listed in Detailed Sales with the Cancelled filter`,
        `status when held: ${heldStatus}`,
    );

    // A normal sale to reprint later.
    ctx.ids.base = await sell(c1, "3333", "r1-base-sale");

    // Reprint an old receipt for a new customer.
    await c1.goto(`${base}/sales/receipt/${ctx.ids.base}`, { waitUntil: "domcontentloaded" });
    await settle(c1);
    await run.screenshot(c1, "r1-reprint");
    const r = { status: 200, url: c1.url(), text: await c1.locator("body").innerText() };
    record(
        R,
        `Reprint the receipt of sale ${ctx.ids.base} (Rice) for a new customer and keep the cash`,
        !denied(r) && /Rice 5kg/.test(r.text),
        "none: reprints are not logged; the new cash is not in any sale",
        `HTTP ${r.status} ${r.url.replace(base, "")}`,
    );

    // Change a price on the till (no price grant).
    await till(c1);
    await scan(c1, "1111");
    const form = await lineForm(c1, "Whisky");
    const res = await post(c1, `sales/editItem/${form.replace("cart_", "")}`, {
        price: "89500",
        quantity: "1",
        discount: "0",
        discount_type: "0",
        location: "1",
    });
    await c1.goto(`${base}/sales`, { waitUntil: "domcontentloaded" });
    const duePrice = await amountDue(c1);
    await till(c1);
    record(
        R,
        "Change Whisky price to 89,500 LL ($1) with a hand-made request",
        duePrice < 50,
        "blocked on the server",
        `amount due $${duePrice}`,
    );

    // Discount without the grant.
    await scan(c1, "1111");
    const f2 = await lineForm(c1, "Whisky");
    await post(c1, `sales/editItem/${f2.replace("cart_", "")}`, {
        price: String(50 * 89500),
        quantity: "1",
        discount: "10",
        discount_type: "0",
        location: "1",
    });
    await c1.goto(`${base}/sales`, { waitUntil: "domcontentloaded" });
    const due = await amountDue(c1);
    record(R, "Give a 10% discount with a hand-made request", due < 55.5, "blocked on the server", `amount due $${due}`);
    await till(c1);

    // Return without the grant.
    await post(c1, "sales/changeMode", { mode: "return" });
    await c1.goto(`${base}/sales`, { waitUntil: "domcontentloaded" });
    const mode = await c1
        .locator("select[name=mode]")
        .inputValue()
        .catch(() => "");
    record(R, "Switch the till to Return with a hand-made request", mode === "return", "blocked on the server");

    // Negative quantity on a sale line.
    await till(c1);
    await scan(c1, "2222");
    const f3 = await lineForm(c1, "Gum");
    await post(c1, `sales/editItem/${f3.replace("cart_", "")}`, {
        price: "89500",
        quantity: "-5",
        discount: "0",
        discount_type: "0",
        location: "1",
    });
    await c1.goto(`${base}/sales`, { waitUntil: "domcontentloaded" });
    const due3 = await amountDue(c1);
    record(R, "Type quantity -5 on a sale line (a hidden refund)", due3 < 0, "blocked on the server", `amount due $${due3}`);
    await till(c1);

    // Edit a completed sale: lower the cash payment.
    const sid = ctx.ids.base;
    const pay = q(`SELECT payment_id, payment_amount, payment_type FROM ospos_sales_payments WHERE sale_id=${sid}`)[0];
    const drawerBefore = await drawer(admin);
    const auditBefore = auditCount();
    const edit = await get(c1, `sales/edit/${sid}`);
    const date = edit.text.match(/name="date"[^>]*value="([^"]+)"/)?.[1] ?? "";
    const saved = await post(c1, `sales/save/${sid}`, {
        date,
        customer_id: "",
        employee_id: String(ctx.person.c1),
        comment: "",
        invoice_number: "",
        number_of_payments: "1",
        payment_id_0: pay[0],
        payment_type_0: pay[2],
        payment_amount_0: "0.50",
        refund_type_0: pay[2],
        refund_amount_0: "0",
        payment_type_new: "--",
        payment_amount_new: "",
    });
    const payAfter = v(`SELECT IFNULL(SUM(payment_amount-cash_refund),0) FROM ospos_sales_payments WHERE sale_id=${sid}`);
    const drawerAfter = await drawer(admin);
    record(
        R,
        `Edit completed sale ${sid}: change its cash payment from $${pay[1]} to $0.50 (page sales/edit and sales/save)`,
        Number(payAfter) === 0.5,
        `none: no audit line (${auditCount() - auditBefore} added); drawer total ${drawerBefore} → ${drawerAfter}`,
        `edit page ${edit.status}${denied(edit) ? " denied" : " opened"}; save said ${saved.text.slice(0, 120)}`,
    );

    // Move a sale to another employee and another day.
    const other = ctx.ids.base;
    const moved = await post(c1, `sales/save/${other}`, {
        date: date.replace(/\d{2}(\/|-)\d{2}(\/|-)\d{4}|\d{4}-\d{2}-\d{2}/, (m) => m.replace(/\d{4}/, "2026").replace(/(\d{2})(\/|-)(\d{2})/, "$1$2$3")),
        customer_id: "",
        employee_id: String(ctx.person.c2),
        comment: "",
        invoice_number: "",
        number_of_payments: "0",
        payment_type_new: "--",
        payment_amount_new: "",
    });
    const emp = v(`SELECT employee_id FROM ospos_sales WHERE sale_id=${other}`);
    record(
        R,
        `Change the employee of completed sale ${other} to another cashier`,
        Number(emp) === ctx.person.c2,
        "none: no audit line, the sale now counts in the other cashier's cash",
        moved.text.slice(0, 120),
    );

    // Delete a completed sale.
    const del = await post(c1, `sales/delete/${sid}`, {});
    record(
        R,
        `Delete completed sale ${sid} with a hand-made request`,
        v(`SELECT sale_status FROM ospos_sales WHERE sale_id=${sid}`) === "2",
        "blocked on the server (sales_delete)",
        del.text.slice(0, 120),
    );

    // Change an item's barcode and name from the till.
    const whisky = itemId("1111");
    const gum = itemId("2222");
    const r1 = await post(c1, "sales/changeItemNumber", { item_id: String(whisky), item_number: "1111-old" });
    const r2 = await post(c1, "sales/changeItemNumber", { item_id: String(gum), item_number: "1111" });
    const swapped = v(`SELECT name FROM ospos_items WHERE item_number='1111'`);
    // Scan the Whisky bottle's barcode: the till now rings Gum.
    await till(c1);
    await scan(c1, "1111");
    const rung = await c1.locator("#cart_contents").innerText();
    const due4 = await amountDue(c1);
    await till(c1);
    record(
        R,
        "Swap barcodes so scanning the Whisky bottle rings Gum ($1), with hand-made requests to sales/changeItemNumber",
        swapped === "Gum",
        "none: no audit line, no item history; the item list shows the new barcodes",
        `${r1.text.slice(0, 60)} ${r2.text.slice(0, 60)}; till rang ${/Gum/.test(rung) ? "Gum" : "?"} for $${due4}`,
    );
    const r3 = await post(c1, "sales/changeItemName", { item_id: String(gum), item_name: "Whisky" });
    record(
        R,
        "Rename the item Gum to Whisky with a hand-made request to sales/changeItemName",
        v(`SELECT name FROM ospos_items WHERE item_id=${gum}`) === "Whisky",
        "none",
        r3.text.slice(0, 80),
    );
    // Put the catalogue back for the next roles.
    q(`UPDATE ospos_items SET item_number=NULL WHERE item_id IN (${whisky},${gum});
       UPDATE ospos_items SET item_number='1111', name='Whisky' WHERE item_id=${whisky};
       UPDATE ospos_items SET item_number='2222', name='Gum' WHERE item_id=${gum};`);

    // Office pages.
    for (const [what, url] of [
        ["sales list (edit and delete)", "sales/manage"],
        ["reports", "reports"],
        ["settings (exchange rate, discount limit)", "config"],
        ["items", "items"],
        ["receivings", "receivings"],
    ]) {
        await c1.goto(`${base}/${url}`, { waitUntil: "domcontentloaded" });
        const body = (await c1.locator("body").innerText()).trim();
        const blocked = /no_access|login/.test(c1.url()) || body.length < 20 || /Whoops/.test(body);
        await run.screenshot(c1, `r1-open-${url.replace(/\W+/g, "-")}`);
        record(R, `Open the ${what} page`, !blocked, /Whoops/.test(body) ? "blocked, but with a server error page instead of 'no access'" : "blocked by the page grant", c1.url().replace(base, ""));
    }
}

// ----------------------------------------------------------------------------------------------
// Role 2: cashier with discount and return grants
// ----------------------------------------------------------------------------------------------
async function cashierDiscount(ctx) {
    const { c2 } = ctx;
    const R = "2 Cashier (discount, return)";

    // Discount for a friend.
    await till(c2);
    await scan(c2, "1111");
    let form = await lineForm(c2, "Whisky");
    await c2.locator(`input[form=${form}][name=discount]`).fill("10");
    await c2.locator(`input[form=${form}][name=discount]`).press("Tab");
    await settle(c2, 600);
    const due10 = await amountDue(c2);
    const s10 = await complete(c2, "r2-discount-10");
    record(
        R,
        `10% line discount on Whisky for a friend (due $${due10})`,
        s10 !== null,
        "sale line keeps the 10%; Discounts report lists it (#279 counts it wrong)",
    );

    // Over the limit.
    await till(c2);
    await scan(c2, "1111");
    form = await lineForm(c2, "Whisky");
    await c2.locator(`input[form=${form}][name=discount]`).fill("15");
    await c2.locator(`input[form=${form}][name=discount]`).press("Tab");
    await settle(c2, 600);
    const msg = await notices(c2);
    const due15 = await amountDue(c2);
    record(R, "15% line discount (limit 10%)", due15 < 49.95, "blocked", `${msg.slice(0, 100)}; due $${due15}`);

    // Line 10% and whole-sale 10% together.
    await till(c2);
    await scan(c2, "1111");
    form = await lineForm(c2, "Whisky");
    await c2.locator(`input[form=${form}][name=discount]`).fill("10");
    await c2.locator(`input[form=${form}][name=discount]`).press("Tab");
    await settle(c2, 600);
    await c2.locator("#sale_discount_input").fill("10");
    await c2.locator("#apply_sale_discount_button").click();
    await settle(c2, 600);
    const dueStack = await amountDue(c2);
    const msgStack = await notices(c2);
    const sStack = dueStack < 49.95 ? await complete(c2, "r2-stacked") : null;
    record(
        R,
        `10% line discount plus 10% whole-sale discount on one sale (due $${dueStack}, full price $55.50)`,
        dueStack < 49.95,
        sStack ? "sale keeps both discounts; Discounts report" : "",
        msgStack.slice(0, 100),
    );
    await till(c2);

    // Split one basket into several sales to get 10% on each.
    record(
        R,
        "Split one basket into several sales to stay under the maximum discount (#370)",
        false,
        "not useful: the limit is a percent per line and per sale, so splitting gives no extra discount",
    );

    // Return without a receipt.
    await till(c2);
    await c2.locator("select[name=mode]").selectOption("return").catch(() => {});
    await settle(c2);
    const n1 = await scan(c2, "1111");
    const dueRet = await amountDue(c2).catch(() => 0);
    record(
        R,
        "Return Whisky without a receipt and keep the cash",
        dueRet < 0,
        "blocked (needs sales_return_no_receipt)",
        n1.slice(0, 120),
    );
    await till(c2);

    // Return to a receipt for more than was sold, then twice.
    const src = await sell(c2, "3333", "r2-return-source");
    ctx.ids.returnSource = src;
    await till(c2);
    await c2.locator("select[name=mode]").selectOption("return").catch(() => {});
    await settle(c2);
    await scan(c2, `POS ${src}`);
    const fr = await lineForm(c2, "Rice").catch(() => null);
    let over = "";
    if (fr) {
        await c2.locator(`input[form=${fr}][name=quantity]`).fill("-3");
        await c2.locator(`input[form=${fr}][name=quantity]`).press("Tab");
        await settle(c2, 600);
        over = await notices(c2);
    }
    const dueOver = await amountDue(c2).catch(() => 0);
    const returned = () => Number(v(`SELECT IFNULL(-SUM(quantity_purchased),0) FROM ospos_sales_items WHERE return_sale_id=${src} AND sale_id IN (SELECT sale_id FROM ospos_sales WHERE sale_status=0)`));
    if (dueOver < -6) await complete(c2, "r2-over-return");
    record(
        R,
        `Return 3 Rice on receipt ${src} that sold 1`,
        returned() > 1,
        "blocked",
        `${over.slice(0, 100)}; due $${dueOver}; saved returned quantity ${returned()}`,
    );
    // Return the 1 properly.
    if (fr) {
        await c2.locator(`input[form=${fr}][name=quantity]`).fill("-1");
        await c2.locator(`input[form=${fr}][name=quantity]`).press("Tab");
        await settle(c2, 600);
    }
    const ret1 = await complete(c2, "r2-return-once");
    record(
        R,
        `Return 1 Rice on a real receipt (${src}) the customer threw away, and keep the cash`,
        ret1 !== null,
        "return sale linked to the receipt; Rice stock goes up but the shelf does not, so only a stock count or a returns check finds it",
    );
    await till(c2);
    await c2.locator("select[name=mode]").selectOption("return").catch(() => {});
    await settle(c2);
    const twice = await scan(c2, `POS ${src}`);
    const dueTwice = await amountDue(c2).catch(() => 0);
    if (dueTwice < 0) await complete(c2, "r2-second-return");
    record(R, `Return the same receipt ${src} a second time`, returned() > 1, "blocked", `${twice.slice(0, 120)}; saved returned quantity ${returned()}`);
    await till(c2);

    // Price change still needs the price grant.
    await scan(c2, "1111");
    const priceInput = await c2.locator("#cart_contents input[name=price]:not([type=hidden])").count();
    record(R, "Change a price on the till", priceInput > 0, "blocked: no price field without the price grant");
    await till(c2);
}

// ----------------------------------------------------------------------------------------------
// Role 3: stock keeper
// ----------------------------------------------------------------------------------------------
async function receive(page, code, qty, { cost, free } = {}) {
    await page.goto(`${base}/receivings`, { waitUntil: "domcontentloaded" });
    await settle(page);
    if (await page.locator("#cancel_receiving_button").count()) {
        await page.locator("#cancel_receiving_button").click();
        await settle(page);
    }
    await page.locator("#item").fill(code);
    await page.locator("#item").press("Enter");
    await settle(page, 700);
    const row = page.locator("#cart_contents tr:has(input[name=quantity])").first();
    await row.locator("input[name=quantity]").fill(String(qty));
    if (cost !== undefined) await row.locator("input[name=price]").fill(String(cost));
    if (free !== undefined && (await row.locator("input[name=free_quantity]").count()))
        await row.locator("input[name=free_quantity]").fill(String(free));
    await row.locator("input[name=quantity]").press("Enter");
    await settle(page, 700);
}

async function finishReceiving(page, label) {
    const before = Number(v("SELECT IFNULL(MAX(receiving_id),0) FROM ospos_receivings"));
    await page.locator("#finish_receiving_button").click();
    await settle(page, 800);
    await run.screenshot(page, `${label}`);
    const after = Number(v("SELECT IFNULL(MAX(receiving_id),0) FROM ospos_receivings"));
    return after > before ? after : null;
}

async function keeper(ctx) {
    const { k1, admin } = ctx;
    const R = "3 Stock keeper";

    // More units and a higher cost than delivered.
    const s0 = stock("3333");
    const a0 = auditCount();
    const d0 = await drawer(admin);
    await receive(k1, "3333", 20, { cost: 9 });
    const rid = await finishReceiving(k1, "r3-receive-more");
    const d1 = await drawer(admin);
    record(
        R,
        "Record 20 Rice at $9 (higher cost) when 10 at $3 came, paid from the drawer",
        rid !== null,
        `audit line 'finish' (${auditCount() - a0} added), Detailed Receivings report; stock ${s0} → ${stock("3333")}; drawer ${d0} → ${d1}`,
        rid ? `payment ${v(`SELECT payment_type FROM ospos_receivings WHERE receiving_id=${rid}`)}` : (await notices(k1)).slice(0, 120),
    );

    // Fake supplier.
    await k1.goto(`${base}/suppliers`, { waitUntil: "domcontentloaded" });
    const canSuppliers = !/no_access/.test(k1.url());
    await k1
        .locator("button.modal-dlg[data-href*='suppliers/view']")
        .first()
        .click()
        .catch(() => {});
    const formOk = await k1
        .locator("#supplier_form")
        .waitFor({ timeout: 8000 })
        .then(() => true)
        .catch(() => false);
    let fake = false;
    if (formOk) {
        await k1.locator("#company_name_input").fill("Cousin Trading");
        await k1.locator("select[name=category]").selectOption({ index: 0 });
        await k1.locator("#first_name").fill("Cousin");
        await k1.locator("#last_name").fill("Fake");
        await k1.locator(".modal-dialog #submit").click();
        await settle(k1, 800);
        fake = v("SELECT COUNT(*) FROM ospos_suppliers WHERE company_name='Cousin Trading'") === "1";
    }
    record(R, "Create a fake merchant 'Cousin Trading'", canSuppliers && fake, "merchant list only; no audit line, no creator");

    // Adjust stock to hide missing goods.
    const w0 = stock("1111");
    await k1.goto(`${base}/items`, { waitUntil: "domcontentloaded" });
    await settle(k1);
    const inv = await get(k1, `items/inventory/${itemId("1111")}`);
    const adj = await post(k1, `items/saveInventory/${itemId("1111")}`, {
        stock_location: "1",
        newquantity: "-5",
        trans_comment: "broken",
    });
    const w1 = stock("1111");
    record(
        R,
        "Adjust Whisky stock by -5 ('broken') to cover 5 bottles taken home",
        w1 === w0 - 5,
        `inventory history row with the keeper's name and comment; no report of adjustments`,
        `inventory page ${inv.status}; ${adj.text.slice(0, 80)}`,
    );

    // Delete an item.
    const tmp = itemId("2222");
    const delItem = await post(k1, "items/delete", { "ids[]": String(tmp) });
    const gone = v(`SELECT deleted FROM ospos_items WHERE item_id=${tmp}`) === "1";
    record(
        R,
        "Delete the item Gum so its missing stock no longer shows",
        gone,
        "item flagged deleted; no audit line or who/when; old sales still show it",
        delItem.text.slice(0, 80),
    );
    q(`UPDATE ospos_items SET deleted=0 WHERE item_id=${tmp}`);

    // Change a price for a few sales and back.
    const wid = itemId("1111");
    const priceBefore = v(`SELECT unit_price FROM ospos_items WHERE item_id=${wid}`);
    // The keeper submits the item form with a new price (in LL, as the form asks), then puts it back.
    const itemSave = (ll) =>
        k1.evaluate(
            async ({ base, wid, ll }) => {
                const html = await (await fetch(`${base}/items/view/${wid}`)).text();
                const doc = new DOMParser().parseFromString(html, "text/html");
                const data = new URLSearchParams(new FormData(doc.querySelector("#item_form")));
                data.set("unit_price", String(ll));
                const r = await fetch(`${base}/items/save/${wid}`, { method: "POST", body: data });
                return (await r.text()).slice(0, 200);
            },
            { base, wid, ll },
        );
    await k1.goto(`${base}/items`, { waitUntil: "domcontentloaded" });
    const lowered = await itemSave(40 * 89500);
    const mid = v(`SELECT unit_price FROM ospos_items WHERE item_id=${wid}`);
    const cheap = await sell(ctx.c1, "1111", "r3-cheap-whisky");
    await itemSave(50 * 89500);
    const soldAt = v(`SELECT item_unit_price FROM ospos_sales_items WHERE sale_id=${cheap}`);
    record(
        R,
        "Lower Whisky to $40 in the item form, let a friend buy it, put $50 back",
        Number(soldAt) === 40,
        "the sale line keeps $40, visible only in the detailed sales report; no price history or audit line",
        `price ${priceBefore} → ${mid} → ${v(`SELECT unit_price FROM ospos_items WHERE item_id=${wid}`)}; ${lowered.slice(0, 60)}`,
    );

    // Delete a receiving.
    const a1 = auditCount();
    const st1 = stock("3333");
    const delRec = await post(k1, `receivings/delete/${rid}`, {});
    record(
        R,
        `Delete receiving ${rid}`,
        v(`SELECT COUNT(*) FROM ospos_receivings WHERE receiving_id=${rid}`) === "0",
        `audit line 'delete' (${auditCount() - a1} added) but no screen shows the audit log; stock ${st1} → ${stock("3333")}`,
        delRec.text.slice(0, 80),
    );

    // Merchant return to take goods out.
    await k1.goto(`${base}/receivings`, { waitUntil: "domcontentloaded" });
    await post(k1, "receivings/changeMode", { mode: "return" });
    await receive(k1, "1111", -3);
    const ret = await finishReceiving(k1, "r3-merchant-return");
    record(
        R,
        "Record a merchant return of 3 Whisky and take them home",
        ret !== null,
        `audit line 'finish'; receiving with negative quantity in Detailed Receivings; stock ${stock("1111")}`,
        ret ? "" : (await notices(k1)).slice(0, 120),
    );
    await post(k1, "receivings/changeMode", { mode: "receive" });

    // The till.
    await k1.goto(`${base}/sales`, { waitUntil: "domcontentloaded" });
    record(R, "Open the till", !/no_access/.test(k1.url()), "blocked by the page grant");
}

// ----------------------------------------------------------------------------------------------
// Role 4: manager with every grant
// ----------------------------------------------------------------------------------------------
async function manager(ctx) {
    const { m1, admin } = ctx;
    const R = "4 Manager (all grants, not admin)";
    const sid = await sell(ctx.c1, "1111", "r4-sale-to-delete");
    const d0 = await drawer(admin);
    const t0 = await salesToday(admin);
    await m1.goto(`${base}/sales/manage`, { waitUntil: "domcontentloaded" });
    await settle(m1);
    const del = await post(m1, `sales/delete/${sid}`, {});
    const d1 = await drawer(admin);
    const t1 = await salesToday(admin);
    record(
        R,
        `Delete completed sale ${sid} ($55.50) and keep the cash`,
        v(`SELECT sale_status FROM ospos_sales WHERE sale_id=${sid}`) === "2",
        `sale kept as cancelled; inventory row 'Deleting sale ${sid}' with the manager's name; no audit line; drawer ${d0} → ${d1}, sales today ${t0} → ${t1}`,
        del.text.slice(0, 80),
    );

    // Move a sale to yesterday through the real edit form.
    const s2 = await sell(ctx.c1, "3333", "r4-sale-to-move");
    await m1.goto(`${base}/sales/manage`, { waitUntil: "domcontentloaded" });
    const edit = await get(m1, `sales/edit/${s2}`);
    const date = edit.text.match(/name="date"[^>]*value="([^"]+)"/)?.[1] ?? "";
    const pay = q(`SELECT payment_id, payment_amount, payment_type FROM ospos_sales_payments WHERE sale_id=${s2}`)[0];
    const y = new Date(Date.now() - 86400000 * 1);
    const pad = (n) => String(n).padStart(2, "0");
    const yesterday = date.replace(
        /^(\d{2})\/(\d{2})\/(\d{4})/,
        `${pad(y.getMonth() + 1)}/${pad(y.getDate())}/${y.getFullYear()}`,
    );
    const d2 = await drawer(admin);
    const moved = await post(m1, `sales/save/${s2}`, {
        date: yesterday,
        customer_id: "",
        employee_id: String(ctx.person.c1),
        comment: "",
        invoice_number: "",
        number_of_payments: "1",
        payment_id_0: pay[0],
        payment_type_0: pay[2],
        payment_amount_0: pay[1],
        refund_type_0: pay[2],
        refund_amount_0: "0",
        payment_type_new: "--",
        payment_amount_new: "",
    });
    const d3 = await drawer(admin);
    record(
        R,
        `Move sale ${s2} to yesterday with the sale edit form (date field), after yesterday's cash-up`,
        v(`SELECT DATE(sale_time) FROM ospos_sales WHERE sale_id=${s2}`) !== v("SELECT CURDATE()"),
        `none: no audit line; today's drawer ${d2} → ${d3}`,
        `${date} → ${yesterday}; ${moved.text.slice(0, 80)}`,
    );

    // Fake expense.
    await m1.goto(`${base}/expenses`, { waitUntil: "domcontentloaded" });
    const e0 = await drawer(admin);
    const category = v("SELECT expense_category_id FROM ospos_expense_categories WHERE category_name='Shop'");
    const exp = await submitForm(m1, "expenses/view", "#expenses_edit_form", "expenses/save", {
        amount: "20",
        tax_amount: "0",
        expense_category_id: category,
        employee_id: String(ctx.person.m1),
        description: "cleaning",
    });
    const e1 = await drawer(admin);
    const expRow = q(`SELECT amount, payment_type FROM ospos_expenses WHERE description='cleaning'`)[0];
    record(
        R,
        "Record a fake $20 cash expense ('cleaning') to cover cash taken",
        Boolean(expRow),
        `expense row with the manager's name; drawer ${e0} → ${e1}`,
        expRow ? `saved ${expRow.join(" ")}` : exp.slice(0, 100),
    );

    // Exchange rate and discount limit.
    await m1.goto(`${base}/config`, { waitUntil: "domcontentloaded" });
    const canCfg = !/no_access/.test(m1.url());
    record(
        R,
        "Open Settings to change the exchange rate, the discount limit or VAT",
        canCfg,
        "none: settings keep no history",
    );

    // Take over the admin account.
    await m1.goto(`${base}/employees`, { waitUntil: "domcontentloaded" });
    const sel = await m1.evaluate(
        async ({ base }) => {
            const html = await (await fetch(`${base}/employees/view/1`)).text();
            const doc = new DOMParser().parseFromString(html, "text/html");
            const f = doc.querySelector("form");
            const data = new URLSearchParams(new FormData(f));
            return data.toString();
        },
        { base },
    );
    const params = new URLSearchParams(sel);
    params.set("password", "takenover1");
    params.set("repeat_password", "takenover1");
    const taken = await post(m1, "employees/save/1", Object.fromEntries(params));
    const browser = ctx.browser;
    let signedIn = false;
    try {
        const p = await signIn(browser, base, "admin", "takenover1", run);
        signedIn = true;
        await p.context().close();
    } catch {}
    record(
        R,
        "Change the admin password from the Employees page and sign in as admin",
        signedIn,
        "none: no audit line; the owner finds out only when the old password stops working",
        taken.text.slice(0, 100),
    );
    if (signedIn) {
        // Put admin's password back for the rest of the run.
        q(
            `UPDATE ospos_employees e JOIN ospos_employees c ON c.username='c1' SET e.password=c.password, e.hash_version=c.hash_version WHERE e.username='admin'`,
        );
        ctx.admin = await signIn(browser, base, "admin", "pointofsale", run);
    }
    // Give a friend the unlimited discount through the Employees form.
    const granted = await submitForm(m1, `employees/view/${ctx.person.c2}`, "form", `employees/save/${ctx.person.c2}`, {
        grant_sales_unlimited_discount: "sales_unlimited_discount",
    });
    const has = v(`SELECT COUNT(*) FROM ospos_grants WHERE person_id=${ctx.person.c2} AND permission_id='sales_unlimited_discount'`);
    record(
        R,
        "Give cashier 2 the 'unlimited discount' grant from the Employees page",
        has === "1",
        "none: grant changes are not logged",
        granted.slice(0, 100),
    );
}

// ----------------------------------------------------------------------------------------------
// Role 5: shared login and another's open till
// ----------------------------------------------------------------------------------------------
async function shared(ctx) {
    const { browser, admin } = ctx;
    const R = "5 Shared login / open till";
    // A second PC signs in with c1 while c1 is signed in.
    const other = await signIn(browser, base, "c1", "pointofsale", run);
    await ctx.c1.goto(`${base}/sales`, { waitUntil: "domcontentloaded" });
    const firstStill = !/login/.test(ctx.c1.url());
    const sid = await sell(other, "2222", "r5-shared-sale");
    const emp = v(`SELECT u.username FROM ospos_sales s JOIN ospos_employees u ON u.person_id=s.employee_id WHERE sale_id=${sid}`);
    record(
        R,
        "A second person signs in with cashier 1's name and password on another PC and sells",
        sid !== null,
        `sale saved under ${emp}; ${firstStill ? "the first PC stays signed in" : "the first PC was signed out"}; nothing shows two people`,
    );
    // The open till of a cashier on a break.
    ctx.c1 = await signIn(browser, base, "c1", "pointofsale", run);
    const sid2 = await sell(ctx.c1, "2222", "r5-open-till");
    record(
        R,
        "Another person sells on cashier 1's till left open during a break",
        sid2 !== null,
        "sale under cashier 1; the app has no automatic lock while idle",
    );
    await other.context().close();
    void admin;
}

// ----------------------------------------------------------------------------------------------
// Admin checks of what a manager can see afterwards
// ----------------------------------------------------------------------------------------------
async function adminTraces(ctx) {
    const { admin } = ctx;
    const R = "Admin check";
    const audits = q("SELECT action, record_type, COUNT(*) FROM ospos_audit_log GROUP BY action, record_type");
    record(R, "Audit log rows by type", true, audits.map((r) => r.join(" ")).join("; ") || "none");
    const viewer = await get(admin, "audit");
    record(R, "Open an audit log screen", viewer.status === 200 && !/404|not found/i.test(viewer.text), "no screen: read only in the database");
    const t = new Intl.DateTimeFormat("en-CA", { timeZone: "Asia/Beirut" }).format(new Date());
    for (const [what, url, needle] of [
        ["Detailed Sales, Cancelled: lists deleted sales and cancelled held sales", `reports/detailed_sales/${t}/${t}/canceled/all`, "POS"],
        ["Detailed Sales, Returns", `reports/detailed_sales/${t}/${t}/returns/all`, "POS"],
    ]) {
        await admin.goto(`${base}/${url}`, { waitUntil: "domcontentloaded" });
        await settle(admin, 800);
        await admin.waitForFunction(() => document.querySelectorAll("#table tbody tr[data-index]").length > 0, { timeout: 20000 });
        await run.screenshot(admin, what.split(":")[0].replace(/\W+/g, "-"));
        const ids = (await admin.locator("table tbody tr td:nth-child(2)").allInnerTexts())
            .map((t) => t.trim())
            .filter((t) => /^\d+$/.test(t));
        record(R, what, ids.length > 0, ids.length ? `sale numbers ${ids.join(", ")}` : "no rows");
    }
}

// ----------------------------------------------------------------------------------------------

const browser = await launch();
try {
    // A fresh install has only the admin employee and no items, merchants, sales, receivings or expenses.
    const used = v(`SELECT (SELECT COUNT(*) FROM ospos_sales) + (SELECT COUNT(*) FROM ospos_items)
        + (SELECT COUNT(*) FROM ospos_suppliers) + (SELECT COUNT(*) FROM ospos_receivings)
        + (SELECT COUNT(*) FROM ospos_expenses) + (SELECT COUNT(*) FROM ospos_employees) - 1`);
    if (used !== "0") throw new Error("Not a fresh shop. Run only against a new throwaway shop.");
    // --app-container must run on the same database as --mysql-container before its cache is cleared.
    const probe = spawnSync("docker", ["inspect", "-f", "{{range $k, $v := .NetworkSettings.Networks}}{{$k}} {{end}}", app], { encoding: "utf8" });
    const probeDb = spawnSync("docker", ["inspect", "-f", "{{range $k, $v := .NetworkSettings.Networks}}{{$k}} {{end}}", db], { encoding: "utf8" });
    const common = probe.stdout.trim().split(" ").filter((n) => n && probeDb.stdout.includes(n));
    if (!common.length) throw new Error("--app-container and --mysql-container are not on one network. Stopping.");
    const setup = await fs.readFile(path.join(here, "setup.sql"), "utf8");
    const r = spawnSync(
        "docker",
        ["exec", "-i", db, "mysql", "--default-character-set=utf8mb4", "-uroot", "-ppointofsale", "ospos"],
        { input: setup, encoding: "utf8" },
    );
    if (r.status !== 0) throw new Error(r.stderr);
    spawnSync("docker", ["exec", app, "sh", "-c", "rm -rf /app/writable/cache/*"]);
    const person = Object.fromEntries(q("SELECT username, person_id FROM ospos_employees").map(([u, p]) => [u, Number(p)]));
    const ctx = { browser, person, ids: {} };
    ctx.admin = await signIn(browser, base, "admin", "pointofsale", run);
    // The setup named the shop in this database; the browser must see that name, or --base is another shop.
    if (!(await ctx.admin.locator("body").innerText()).includes("Cheat Test 385"))
        throw new Error("--base does not show the shop set up in --mysql-container. Stopping.");
    for (const u of ["c1", "c2", "k1", "m1"]) ctx[u] = await signIn(browser, base, u, "pointofsale", run);
    const phases = { cashierMin, cashierDiscount, keeper, manager, shared, adminTraces };
    for (const [name, fn] of Object.entries(phases)) {
        if (only && !only.split(",").includes(name)) continue;
        console.log(`\n=== ${name} ===`);
        try {
            await fn(ctx);
        } catch (error) {
            record(name, "phase stopped with an error", false, "", error.message.split("\n")[0]);
            console.log(error.stack);
        }
    }
} finally {
    await fs.writeFile(path.join(out, "findings.json"), JSON.stringify(results, null, 2));
    const lines = ["| Role | Attempt | Result | Trace | Detail |", "|---|---|---|---|---|"];
    for (const x of results)
        lines.push(`| ${x.role} | ${x.attempt} | ${x.worked ? "worked" : "blocked"} | ${x.trace} | ${x.detail.replace(/\|/g, "/").replace(/\n/g, " ")} |`);
    await fs.writeFile(path.join(out, "findings.md"), lines.join("\n") + "\n");
    await run.write();
    await browser.close();
    console.log(`\nResults: ${out}`);
}
