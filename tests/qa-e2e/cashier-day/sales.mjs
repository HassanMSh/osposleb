// Till sales, the held sale, the linked return and the reprint, through the shop till.
import { settle, money } from "./lib.mjs";
import { checkStock } from "./receivings.mjs";

const digits = (text) =>
    String(text)
        .replace(/[٠-٩]/g, (d) => String("٠١٢٣٤٥٦٧٨٩".indexOf(d)))
        .replace(/٬/g, ",")
        .replace(/٫/g, ".");

async function openTill(ctx, page) {
    ctx.current = page;
    await page.goto(`${ctx.base}/sales`, { waitUntil: "domcontentloaded" });
    await settle(page);
    if (await page.locator("#cart_contents input[name=quantity]").count()) {
        await page.locator("#cancel_sale_button").click();
        await settle(page);
    }
}

async function warnings(page) {
    return (await page.locator(".alert, .register-return-notice").allInnerTexts()).map((t) => t.trim()).filter(Boolean);
}

/** Scans a barcode into the till and returns any notice shown after it. */
async function scan(page, code) {
    await page.locator("#item").fill(String(code));
    await page.locator("#item").press("Enter");
    await settle(page, 700);
    return warnings(page);
}

async function lineForm(page, name, nth = 0) {
    const input = page.locator(`#cart_contents tr:has-text(${JSON.stringify(name)}) input[name=quantity]`).nth(nth);
    await input.waitFor({ timeout: 10000 });
    return input.getAttribute("form");
}

async function lineDiscount(page, name, value) {
    const form = await lineForm(page, name);
    await page.locator(`input[form=${form}][name=discount]`).fill(String(value));
    await page.locator(`input[form=${form}][name=discount]`).press("Tab");
    await settle(page, 700);
}

async function saleDiscount(page, value) {
    await page.locator("#sale_discount_input").fill(String(value));
    await page.locator("#apply_sale_discount_button").click();
    await settle(page, 700);
}

/** Reads the till's amount due in dollars and pounds (the sale total while nothing is paid yet). */
async function panelText(page) {
    return {
        usd: money(digits(await page.locator("#sale_amount_due").innerText())),
        ll: money(digits(await page.locator("#sale_amount_due_lbp").innerText())),
    };
}

/** Reads the receipt's "total to pay" row and the LL row under it. */
async function receiptTotals(page) {
    const row = page
        .locator("tr:has(td.receipt-label)")
        .filter({ hasText: /TOTAL TO PAY|المجموع المطلوب دفعه/ })
        .first();
    const usd = await row
        .locator("td.total-value")
        .first()
        .innerText()
        .catch(() => "");
    const ll = await row
        .locator("xpath=following-sibling::tr[1]/td[contains(@class,'total-value')]")
        .first()
        .innerText()
        .catch(() => "");
    return { usd: money(digits(usd)), ll: money(digits(ll)) };
}

/** Uses the change helper and returns the change it shows in dollars and pounds. */
async function changeHelper(page, tender) {
    await page.locator("#change_helper_currency").selectOption(tender.currency);
    await page.locator("#change_helper_amount").fill(String(tender.amount));
    await page.waitForTimeout(300);
    return changeShown(page);
}

/** Reads the change shown in the change helper without typing anything. */
async function changeShown(page) {
    return {
        usd: digits(await page.locator("#change_helper_dollars").innerText()),
        ll: digits(await page.locator("#change_helper_pounds").innerText()),
    };
}

/** Reads the currency and amount typed in the change helper. */
async function helperEntry(page) {
    return `${await page.locator("#change_helper_currency").inputValue()} ${await page.locator("#change_helper_amount").inputValue()}`;
}

async function complete(ctx, page, label) {
    const done = () => new Set(ctx.sql("SELECT sale_id FROM ospos_sales WHERE sale_status=0").map((r) => Number(r[0])));
    const before = done();
    await page.locator("#complete_sale_button").click();
    await page.waitForURL(/sales\/(complete|receipt|addPaymentAndComplete)/, { timeout: 20000 }).catch(() => {});
    await settle(page, 700);
    const added = [...done()].filter((id) => !before.has(id));
    const shot = await ctx.run.screenshot(page, `${label}-receipt`);
    if (added.length !== 1) {
        ctx.run.check(`${label}: Complete saves the sale`, "saved", "not saved", () => false);
        ctx.run.note("fail", `${label} did not save: ${(await page.locator("body").innerText()).slice(0, 300)}`, shot);
        return null;
    }
    ctx.ids[label] = added[0];
    const receiptLabels = await page.locator("#receipt_wrapper .receipt-label").allInnerTexts();
    return {
        id: added[0],
        totals: await receiptTotals(page),
        hasChange: receiptLabels.some((label) => /Change Due|الباقي/i.test(label)),
        shot,
    };
}

/** Checks the till totals before completion, the change helper, then the saved sale and its receipt. */
async function checkSale(ctx, page, label, till, change, result) {
    const { run } = ctx;
    const want = ctx.expected.SALES[label];
    const sameMoney = (e, a) => a !== null && a !== undefined && Math.abs(Number(e) - Number(a)) < 0.005;
    const sameLL = (e, a) => a !== null && a !== undefined && Number(e) === Number(a);
    run.check(`${label} (${want.what}): till total`, want.total, till.usd, sameMoney);
    run.check(`${label}: till LL total`, want.ll, till.ll, sameLL);
    if (change) {
        run.check(
            `${label}: change helper, ${want.tender.amount} ${want.tender.currency.toUpperCase()} tendered, change in dollars`,
            want.tender.changeUsd,
            money(change.usd)?.toFixed(2),
        );
        run.check(`${label}: change helper, change in pounds`, want.tender.changeLL, money(change.ll), sameLL);
    }
    if (!result) return;
    const lbp = ctx.one(`SELECT IFNULL(lbp_total,'NULL') FROM ospos_sales WHERE sale_id=${result.id}`);
    const tax = Number(
        ctx.one(`SELECT IFNULL(SUM(sale_tax_amount),0) FROM ospos_sales_taxes WHERE sale_id=${result.id}`),
    );
    const paid = Number(
        ctx.one(
            `SELECT IFNULL(SUM(payment_amount),0) FROM ospos_sales_payments WHERE sale_id=${result.id}`,
        ),
    );
    const cashRefund = Number(
        ctx.one(`SELECT IFNULL(SUM(cash_refund),0) FROM ospos_sales_payments WHERE sale_id=${result.id}`),
    );
    run.check(`${label}: saved TVA`, want.tax, tax.toFixed(2));
    run.check(`${label}: saved payment equals the exact total`, want.total, paid.toFixed(2));
    run.check(`${label}: no change is saved`, "0.00", cashRefund.toFixed(2));
    run.check(`${label}: saved LL total`, want.ll, lbp, sameLL);
    run.check(`${label}: receipt total to pay`, want.total, result.totals.usd, sameMoney);
    run.check(`${label}: receipt LL total`, want.ll, result.totals.ll, sameLL);
    run.check(`${label}: receipt shows no change`, false, result.hasChange);
}

export async function sales(ctx) {
    const { run, ar, en } = ctx;
    const I = ctx.expected.ITEMS;
    const S = ctx.expected.SALES;

    // S1: milk x2 (reminder notice), cola x1, paid with a $5 note.
    await openTill(ctx, ar);
    let notes = await scan(ar, I.milk.barcode);
    await run.screenshot(ar, "S1-milk-reminder");
    run.check(
        "Milk scanned on its reminder date shows a reminder notice",
        "notice",
        notes.length ? `notice: ${notes.join(" / ")}` : "no notice",
        (e, a) => a.startsWith("notice"),
    );
    await scan(ar, I.milk.barcode);
    await scan(ar, I.cola.barcode);
    let text = await panelText(ar);
    let change = await changeHelper(ar, S.S1.tender);
    await run.screenshot(ar, "S1-before-complete");
    let result = await complete(ctx, ar, "S1");
    await checkSale(ctx, ar, "S1", text, change, result);
    checkStock(ctx, "S1");

    // S2: chips (expired), detergent with 10% off, paid 1,300,000 LL.
    await openTill(ctx, ar);
    notes = await scan(ar, ctx.ids.chipsBarcode);
    await run.screenshot(ar, "S2-chips-expired");
    run.check(
        "Chips scanned the day after expiry shows an expired notice",
        "expired notice",
        notes.length ? `notice: ${notes.join(" / ")}` : "no notice",
        (e, a) => a.startsWith("notice"),
    );
    await scan(ar, I.detergent.barcode);
    await lineDiscount(ar, I.detergent.name, 10);
    change = await changeHelper(ar, S.S2.tender);
    text = await panelText(ar);
    await run.screenshot(ar, "S2-before-complete");
    result = await complete(ctx, ar, "S2");
    await checkSale(ctx, ar, "S2", text, change, result);
    checkStock(ctx, "S2");

    // S3: cola 6-pack offer plus two single colas, 10% off the whole sale.
    await openTill(ctx, ar);
    await scan(ar, ctx.ids.cola6Barcode);
    await scan(ar, I.cola.barcode);
    await scan(ar, I.cola.barcode);
    const colaLines = await ar
        .locator(`#cart_contents tr:has-text(${JSON.stringify(I.cola.name)}) input[name=discount]`)
        .count();
    run.check("S3: the offer and the single colas stay on separate lines", 2, colaLines);
    await saleDiscount(ar, 10);
    text = await panelText(ar);
    change = await changeHelper(ar, S.S3.tender);
    await run.screenshot(ar, "S3-before-complete");
    result = await complete(ctx, ar, "S3");
    await checkSale(ctx, ar, "S3", text, change, result);
    checkStock(ctx, "S3");

    // S4: rice and milk, held for later.
    await openTill(ctx, ar);
    await scan(ar, I.rice.barcode);
    await scan(ar, I.milk.barcode);
    const heldText = await panelText(ar);
    await ar.locator("#suspend_sale_button").click();
    await settle(ar, 700);
    await run.screenshot(ar, "S4-held");
    const held = ctx.one("SELECT COUNT(*) FROM ospos_sales WHERE sale_status=1");
    run.check("S4: Suspend keeps the sale as held", "1", held);
    run.check(
        "S4: the till is empty after Suspend",
        0,
        await ar.locator("#cart_contents input[name=quantity]").count(),
    );

    // S5 (English cashier): two cola offers, the chips offer, rice x2 with 10% off.
    await openTill(ctx, en);
    await scan(en, ctx.ids.cola6Barcode);
    await scan(en, ctx.ids.cola6Barcode);
    await scan(en, ctx.ids.chips3Barcode);
    await scan(en, I.rice.barcode);
    await scan(en, I.rice.barcode);
    run.check(
        "S5: LL discount selectors are gone",
        0,
        await en.locator('#cart_contents select[name="discount_type"], #sale_discount_form select[name="sale_discount_type"]').count(),
    );
    await lineDiscount(en, I.rice.name, 10);
    change = await changeHelper(en, S.S5.tender);
    text = await panelText(en);
    await run.screenshot(en, "S5-before-complete");
    result = await complete(ctx, en, "S5");
    await checkSale(ctx, en, "S5", text, change, result);
    if (result) {
        const offerLines = ctx.sql(
            `SELECT quantity_purchased FROM ospos_sales_items WHERE sale_id=${result.id} AND offer_id IS NOT NULL AND item_id=${ctx.ids.cola}`,
        );
        run.check(
            "S5: scanning the cola offer twice gives one offer line of 12 colas",
            "1 line(s) of 12",
            `${offerLines.length} line(s) of ${offerLines.map((r) => Number(r[0])).join(", ")}`,
        );
    }
    checkStock(ctx, "S5");

    // S4 picked up again by the Arabic cashier and completed.
    await openTill(ctx, ar);
    await ar.locator("#show_suspended_sales_button").click();
    await settle(ar, 800);
    await run.screenshot(ar, "S4-held-list");
    await ar.locator(".modal-dialog input[type=submit][name=submit]").first().click();
    await settle(ar, 800);
    text = await panelText(ar);
    run.check(
        "S4: the held sale comes back with the same total",
        `${heldText.usd} / ${heldText.ll}`,
        `${text.usd} / ${text.ll}`,
    );
    change = await changeHelper(ar, S.S4.tender);
    result = await complete(ctx, ar, "S4");
    await checkSale(ctx, ar, "S4", text, change, result);
    run.check("S4: no held sale is left", "0", ctx.one("SELECT COUNT(*) FROM ospos_sales WHERE sale_status=1"));
    checkStock(ctx, "S4");

    // S6: detergent and milk, 10% off the whole sale, paid 1,500,000 LL.
    await openTill(ctx, en);
    await scan(en, I.detergent.barcode);
    await scan(en, I.milk.barcode);
    run.check("S6: the change helper starts empty for a new customer", "usd ", await helperEntry(en));
    // The typed cash stays when a line is removed and when the whole-sale discount is applied.
    const typedCash = `${S.S6.tender.currency} ${S.S6.tender.amount}`;
    await scan(en, I.rice.barcode);
    await changeHelper(en, S.S6.tender);
    const riceForm = await lineForm(en, I.rice.name);
    await en.locator(`#cart_contents tr:has(input[form=${riceForm}]) .cart-delete-button`).first().click();
    await en.locator("#remove_line_confirm").click();
    await settle(en, 800);
    run.check("S6: removing a line keeps the change helper", typedCash, await helperEntry(en));
    await saleDiscount(en, 10);
    run.check("S6: the whole-sale discount keeps the change helper", typedCash, await helperEntry(en));
    change = await changeShown(en);
    text = await panelText(en);
    await run.screenshot(en, "S6-before-complete");
    result = await complete(ctx, en, "S6");
    await checkSale(ctx, en, "S6", text, change, result);
    checkStock(ctx, "S6");
}

/** S7: linked return of one milk from the S1 receipt; then a return attempt on the offer receipt S5; then a reprint. */
export async function returns(ctx) {
    const { run, en, ar } = ctx;
    const I = ctx.expected.ITEMS;
    await openTill(ctx, en);
    await en.locator("select[name=mode]").selectOption("return");
    await settle(en, 800);
    let notes = await scan(en, `POS ${ctx.ids.S1}`);
    await run.screenshot(en, "S7-receipt-loaded");
    run.check("S7: the cash typed for S6 is gone", "usd ", await helperEntry(en));
    const colaForm = await lineForm(en, I.cola.name).catch(() => null);
    if (colaForm) {
        await en.locator(`#cart_contents tr:has(input[form=${colaForm}]) .cart-delete-button`).first().click();
        await en.locator("#remove_line_confirm").click();
        await settle(en, 800);
    }
    const milkForm = await lineForm(en, I.milk.name);
    await en.locator(`input[form=${milkForm}][name=quantity]`).fill("-1");
    await en.locator(`input[form=${milkForm}][name=quantity]`).press("Tab");
    await settle(en, 800);
    const text = await panelText(en);
    await run.screenshot(en, "S7-before-complete");
    const result = await complete(ctx, en, "S7");
    await checkSale(ctx, en, "S7", text, null, result);
    if (result) {
        const link = ctx.one(
            `SELECT IFNULL(MAX(return_sale_id),'none') FROM ospos_sales_items WHERE sale_id=${result.id}`,
        );
        run.check("S7: the return is linked to the S1 receipt", String(ctx.ids.S1), link);
    }
    checkStock(ctx, "S7");

    // Return attempt on S5, which has offers: offers stay out, the rice comes back, then cancel.
    await openTill(ctx, en);
    await en.locator("select[name=mode]").selectOption("return");
    await settle(en, 800);
    notes = await scan(en, `POS ${ctx.ids.S5}`);
    await run.screenshot(en, "S5-return-offers-left-out");
    const names = await en.locator("#cart_contents tr input[name=quantity]").count();
    run.check(
        "Returning the S5 receipt leaves the offer lines out",
        "rice line only",
        `${names} line(s); notice: ${notes.join(" / ") || "none"}`,
        (e, a) => a.startsWith("1 line"),
    );
    run.check(
        "Returning the S5 receipt tells the cashier offers cannot be returned",
        "notice",
        notes.some((n) => /offer|عرض/i.test(n)) ? "notice" : "no notice",
    );
    await en.locator("#cancel_sale_button").click();
    await settle(en, 600);
    await en.locator("select[name=mode]").selectOption("sale");
    await settle(en, 600);

    // Reprint S2 from Show sales.
    ctx.current = ar;
    await ar.goto(`${ctx.base}/sales/manage`, { waitUntil: "domcontentloaded" });
    await settle(ar, 1200);
    await run.screenshot(ar, "show-sales-ar");
    const receiptRow = ar.locator(`#table tr.show-sales-sale-row[data-sale-id="${ctx.ids.S2}"]`).first();
    if (await receiptRow.count()) {
        await receiptRow.click();
        await ar.waitForSelector(".show-sales-preview-content .daily-sales-preview", { timeout: 5000 });
        const preview = digits(await ar.locator(".show-sales-preview-content").innerText());
        run.check(
            "Opening S2 from Show sales previews its receipt without printing",
            "$14.23 and 1,274,000 LL",
            preview.includes("$14.23") && preview.includes("1,274,000 LL") ? "$14.23 and 1,274,000 LL" : preview.slice(0, 200),
        );
        const [popup] = await Promise.all([
            ar
                .context()
                .waitForEvent("page", { timeout: 5000 })
                .catch(() => null),
            ar.locator(".show-sales-preview-copy").click(),
        ]);
        const page = popup || ar;
        await settle(page, 800);
        const reprint = digits(await page.locator("body").innerText());
        await run.screenshot(page, "S2-reprint");
        run.check(
            "Reprint of S2 from Show sales shows the same total",
            "$14.23 and 1,274,000 LL",
            reprint.includes("$14.23") && reprint.includes("1,274,000 LL")
                ? "$14.23 and 1,274,000 LL"
                : reprint.slice(0, 200),
        );
        if (popup) await popup.close();
    } else {
        run.check("Reprint of S2 from Show sales", "a sales row for S2", "no row found", () => false);
    }
}
