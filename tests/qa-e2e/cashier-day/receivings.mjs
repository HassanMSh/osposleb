// Deliveries and the merchant return, through the Receivings page.
import { settle } from "./lib.mjs";

const q = (value) => `'${String(value).replaceAll("'", "''")}'`;

/** Reads stock for every item of the day, keyed by item key. */
export function stock(ctx) {
    const out = {};
    for (const [key, item] of Object.entries(ctx.expected.ITEMS)) {
        out[key] = Number(
            ctx.one(
                `SELECT q.quantity FROM ospos_item_quantities q JOIN ospos_items i USING(item_id) WHERE i.name=${q(item.name)} AND q.location_id=1`,
            ) ?? 0,
        );
    }
    return out;
}

/** Compares stock with the expected step in STOCK_STEPS (only the items that step names). */
export function checkStock(ctx, step) {
    const entry = ctx.expected.STOCK_STEPS.find(([name]) => name === step);
    if (!entry) return;
    const actual = stock(ctx);
    for (const [key, want] of Object.entries(entry[1]))
        ctx.run.check(`Stock of ${key} after ${step}`, want, actual[key], (e, a) => Number(e) === Number(a));
}

export function cost(ctx, key) {
    return ctx.one(`SELECT cost_price FROM ospos_items WHERE name=${q(ctx.expected.ITEMS[key].name)}`);
}

/** Finds the receiving line form number for an item already in the cart. */
async function receivingLine(page, name) {
    const input = page
        .locator(`tr:has(input[name=quantity]):has-text(${JSON.stringify(name)}) input[name=quantity]`)
        .first();
    await input.waitFor({ timeout: 10000 });
    return (await input.getAttribute("form")).replace("cart_", "");
}

async function typeAndLeave(page, locator, value) {
    await locator.fill(String(value));
    await locator.press("Tab");
    await settle(page, 400);
}

/** Records one delivery or merchant return through the Receivings page and returns its receiving id. */
export async function receive(ctx, page, label, { merchant, currency, reference, mode = "receive", lines }) {
    const { run } = ctx;
    ctx.current = page;
    await page.goto(`${ctx.base}/receivings`, { waitUntil: "domcontentloaded" });
    await settle(page);
    if (await page.locator("input[name=quantity]").count()) {
        await page.locator("#cancel_receiving_button").click();
        await settle(page);
    }
    if (mode === "return") {
        if (!(await page.locator("#receiving_mode").isVisible()))
            await page
                .locator(".receiving-more-toggle, button:has-text('More'), button:has-text('المزيد')")
                .first()
                .click();
        await page.locator("#receiving_mode").selectOption("return");
        await settle(page);
    }
    await page.locator("#receiving_supplier_id").selectOption({ label: ctx.expected.MERCHANTS[merchant] });
    await settle(page);
    await page.locator("#receiving_currency").selectOption(currency);
    await settle(page);
    if (reference && (await page.locator("#recv_reference").isVisible()))
        await typeAndLeave(page, page.locator("#recv_reference"), reference);
    for (const line of lines) {
        const item = ctx.expected.ITEMS[line.item];
        await page.locator("#item").fill(item.barcode || ctx.ids[`${line.item}Barcode`]);
        await page.locator("#item").press("Enter");
        await settle(page, 600);
        const n = await receivingLine(page, item.name);
        if (line.pack) {
            await page.locator(`.receiving-line-more-toggle[data-line="${n}"]`).click();
            await page.locator(`#pack_${n}`).selectOption(String(line.pack));
            await settle(page, 500);
        }
        if (line.discount) {
            if (!(await page.locator(`#discount_${n}`).isVisible()))
                await page.locator(`.receiving-line-more-toggle[data-line="${n}"]`).click();
            await page.locator(`#line_more_${n} select[name=discount_type]`).selectOption({ label: "%" });
            await settle(page, 400);
            await typeAndLeave(page, page.locator(`#discount_${n}`), line.discount);
        }
        await typeAndLeave(page, page.locator(`input[form=cart_${n}][name=quantity]`), line.qty);
        await typeAndLeave(page, page.locator(`input[form=cart_${n}][name=price]`), line.price);
        if (line.free) await typeAndLeave(page, page.locator(`input[form=cart_${n}][name=free_quantity]`), line.free);
    }
    await settle(page, 800);
    const before = await run.screenshot(page, `${label}-before-finish`);
    const lastId = Number(ctx.one("SELECT IFNULL(MAX(receiving_id),0) FROM ospos_receivings"));
    await page.locator("#finish_receiving_button").click();
    await page.waitForURL(/receivings\/(complete|receipt)/, { timeout: 20000 }).catch(() => {});
    await settle(page, 600);
    const id = Number(ctx.one("SELECT IFNULL(MAX(receiving_id),0) FROM ospos_receivings"));
    const receipt = await run.screenshot(page, `${label}-receipt`);
    if (id === lastId) {
        run.check(`${label}: Finish saves the receiving`, "saved", "not saved", () => false);
        run.note(
            "fail",
            `${label} did not save. Page: ${(await page.locator("body").innerText()).slice(0, 300)}`,
            before,
        );
        return null;
    }
    ctx.ids[label] = id;
    return { id, text: await page.locator("body").innerText(), receipt };
}

export async function checkReceiving(ctx, label, result) {
    const { run } = ctx;
    const want = ctx.expected.RECEIVINGS[label];
    if (!result) return;
    const [row] = ctx.sql(`SELECT r.currency, IFNULL(r.lbp_total,'NULL'), IFNULL(s.company_name,''),
        SUM(CASE WHEN ri.discount_type=0 THEN ri.item_unit_price*(ri.quantity_purchased-ri.free_quantity)*ri.receiving_quantity*(1-ri.discount/100)
                 ELSE ri.item_unit_price*(ri.quantity_purchased-ri.free_quantity)*ri.receiving_quantity-ri.discount END),
        SUM(ri.vat_amount)
        FROM ospos_receivings r JOIN ospos_receivings_items ri USING(receiving_id) LEFT JOIN ospos_suppliers s ON s.person_id=r.supplier_id
        WHERE r.receiving_id=${result.id} GROUP BY r.receiving_id`);
    const [currency, lbp, merchant, subtotal, vat] = row;
    const total = (Math.round(Number(subtotal) * 100) / 100 + Number(vat)).toFixed(2);
    run.check(`${label} (${want.lines}): merchant`, ctx.expected.MERCHANTS[want.merchant], merchant);
    run.check(`${label}: currency`, want.currency, currency);
    run.check(`${label}: saved net`, want.subtotal, Number(subtotal).toFixed(2));
    run.check(`${label}: saved VAT`, want.vat, Number(vat).toFixed(2));
    run.check(`${label}: saved total`, want.total, total);
    run.check(`${label}: saved LL total`, want.ll, lbp, (e, a) => Number(e) === Number(a));
    const shownUsd = `$${Math.abs(Number(want.total)).toFixed(2)}`;
    run.check(`${label}: receipt shows ${shownUsd}`, "shown", result.text.includes(shownUsd) ? "shown" : "not shown");
    const shownLL = Math.abs(want.ll).toLocaleString("en");
    run.check(
        `${label}: receipt shows ${shownLL} LL`,
        "shown",
        result.text.replace(/[٬]/g, ",").includes(shownLL) ? "shown" : "not shown",
    );
}

export async function receivings(ctx) {
    const { run } = ctx;
    checkStock(ctx, "start");
    let r = await receive(ctx, ctx.ar, "R1", {
        merchant: 0,
        currency: "USD",
        reference: "DAIRY-101",
        lines: [{ item: "milk", qty: 24, price: "1.00" }],
    });
    await checkReceiving(ctx, "R1", r);
    checkStock(ctx, "R1");
    run.check("Wholesale price of milk after R1 (first delivery)", ctx.expected.COST.milk.afterR1, cost(ctx, "milk"));
    r = await receive(ctx, ctx.ar, "R2", {
        merchant: 1,
        currency: "LBP",
        reference: "BEV-202",
        lines: [
            { item: "cola", qty: 48, price: 60000, free: 6 },
            { item: "chips", qty: 30, price: 30000 },
        ],
    });
    await checkReceiving(ctx, "R2", r);
    checkStock(ctx, "R2");
    run.check(
        "Wholesale price of cola after R2 (48 with 6 free at 60,000 LL)",
        ctx.expected.COST.cola.afterR2,
        cost(ctx, "cola"),
    );
    run.check("Wholesale price of chips after R2", ctx.expected.COST.chips.afterR2, cost(ctx, "chips"));
    r = await receive(ctx, ctx.en, "R3", {
        merchant: 2,
        currency: "USD",
        reference: "INV-3003",
        lines: [
            { item: "rice", qty: 2, price: "3.50", pack: 10 },
            { item: "detergent", qty: 12, price: "8.00", discount: 5 },
        ],
    });
    await checkReceiving(ctx, "R3", r);
    checkStock(ctx, "R3");
    run.check("Wholesale price of rice after R3 (pack of 10)", ctx.expected.COST.rice.afterR3, cost(ctx, "rice"));
    run.check(
        "Wholesale price of detergent after R3 (5% discount)",
        ctx.expected.COST.detergent.afterR3,
        cost(ctx, "detergent"),
    );
    r = await receive(ctx, ctx.en, "RR", {
        merchant: 2,
        currency: "USD",
        mode: "return",
        lines: [{ item: "detergent", qty: 2, price: "8.00" }],
    });
    await checkReceiving(ctx, "RR", r);
    checkStock(ctx, "RR");
    run.check(
        "Wholesale price of detergent after the merchant return",
        ctx.expected.COST.detergent.afterRR,
        cost(ctx, "detergent"),
    );
}
