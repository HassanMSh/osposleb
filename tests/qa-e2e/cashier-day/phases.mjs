// The steps of the cashier day. Each phase uses the browser like a person would and records checks.
import { settle, beirutDate } from "./lib.mjs";
import { receivings } from "./receivings.mjs";
import { sales, returns } from "./sales.mjs";
import { reports, receivingEdit, inventory } from "./reports.mjs";
import { saleEdit } from "./saleedit.mjs";
import { restaurant } from "./restaurant.mjs";

const q = (value) => `'${String(value).replaceAll("'", "''")}'`;

/** Shop settings and the two cashiers with every permission (SQL, before any browser step). */
export function setup(ctx) {
    ctx.sql(`
REPLACE INTO ospos_app_config(\`key\`,value) VALUES
 ('default_tax_1_name','VAT'),('default_tax_1_rate','11'),('tax_included','0'),('lbp_exchange_rate','89500'),
 ('timezone','Asia/Beirut'),('currency_symbol','$'),('currency_code','USD'),('currency_decimals','2'),
 ('language','english'),('language_code','en'),('barcode_generate_if_empty','1'),('company','Cashier Day 369'),
 ('till_layout','shop'),('receiving_calculate_average_price','1'),('receiving_cost_includes_vat','0');
INSERT INTO ospos_people(first_name,last_name,email,phone_number,address_1,address_2,city,state,zip,country,comments)
 VALUES ('كاشير','عربي','','','','','','','','',''),('Cashier','English','','','','','','','','','');
SET @a=(SELECT person_id FROM ospos_people WHERE last_name='عربي');
SET @e=(SELECT person_id FROM ospos_people WHERE last_name='English');
INSERT INTO ospos_employees(username,password,person_id,hash_version,language,language_code)
 SELECT 'cashier_ar',password,@a,hash_version,'arabic','ar-LB' FROM ospos_employees WHERE person_id=1;
INSERT INTO ospos_employees(username,password,person_id,hash_version,language,language_code)
 SELECT 'cashier_en',password,@e,hash_version,'english','en' FROM ospos_employees WHERE person_id=1;
INSERT INTO ospos_grants(permission_id,person_id,menu_group) SELECT permission_id,@a,menu_group FROM ospos_grants WHERE person_id=1;
INSERT INTO ospos_grants(permission_id,person_id,menu_group) SELECT permission_id,@e,menu_group FROM ospos_grants WHERE person_id=1;
`);
    ctx.clearCache();
}

/** Adds the three merchants through the Merchant page, one of them in Arabic. */
async function merchants(ctx) {
    const { run } = ctx;
    for (const [index, name] of ctx.expected.MERCHANTS.entries()) {
        const page = index === 2 ? ctx.ar : ctx.en;
        ctx.current = page;
        await page.goto(`${ctx.base}/suppliers`, { waitUntil: "domcontentloaded" });
        await page
            .locator(
                "button.modal-dlg[data-href*='suppliers/view'], button:has-text('New merchant'), button:has-text('تاجر جديد')",
            )
            .first()
            .click();
        const form = page.locator("#supplier_form");
        await form.waitFor({ timeout: 10000 });
        await form.locator("#company_name_input").fill(name);
        await form.locator("select[name=category]").selectOption({ index: 0 });
        await form.locator("#first_name").fill(index === 2 ? "أحمد" : "Contact");
        await form.locator("#last_name").fill(index === 2 ? "التاجر" : `Person ${index + 1}`);
        await form.locator("#phone_number").fill(`0312345${index}`);
        const saved = page.waitForResponse((r) => r.url().includes("/suppliers/save"), { timeout: 15000 });
        await page.locator(".modal-dialog #submit").click();
        const response = await saved;
        const body = await response.json().catch(() => ({}));
        ctx.ids[`merchant${index}`] = body.id;
        await settle(page);
        run.check(
            `Add merchant "${name}" (${index === 2 ? "Arabic" : "English"})`,
            "saved",
            body.success ? "saved" : `refused: ${body.message}`,
        );
    }
    await run.screenshot(ctx.ar, "merchants-ar");
}

/** Fills the item form for one item, with its dates and offers, and saves it. */
async function itemForm(ctx, page, key, { expiry, reminder, offers = [] }) {
    const item = ctx.expected.ITEMS[key];
    await page.goto(`${ctx.base}/items`, { waitUntil: "domcontentloaded" });
    await page.locator("button.modal-dlg[data-href*='items/view']").first().click();
    const form = page.locator("#item_form");
    await form.waitFor({ timeout: 10000 });
    if (item.barcode) await form.locator("#item_number").fill(item.barcode);
    await form.locator("#name").fill(item.name);
    await form.locator("#category").fill(key === "milk" ? "ألبان" : "Grocery");
    if (expiry) {
        await form.locator("#expiry_date").fill(expiry);
        await form.locator("#expiry_date").press("Tab");
    }
    if (reminder) {
        await form.locator("#reminder_date").fill(reminder);
        await form.locator("#reminder_date").press("Tab");
    }
    await form.locator("#cost_price").fill("0");
    await form.locator("#unit_price").fill(String(item.retailLL));
    await form.locator("#tax_mode").selectOption(item.tax);
    if (item.tax === "own") {
        await form.locator("#tax_name_1").fill("VAT");
        await form.locator("#tax_percent_name_1").fill("11");
    }
    await form.locator("#quantity_1").fill("0");
    await form.locator("#receiving_quantity").fill(String(item.pack || 1));
    for (const offer of offers) {
        await form.locator("#add_offer_row").click();
        const row = form.locator("[data-offer-row]").last();
        await row.locator("input[id^=offer_quantity_]").fill(String(offer.pieces));
        await row.locator("input[id^=offer_price_]").fill(String(offer.priceLL));
        if (offer.barcode) await row.locator("input[id^=offer_barcode_]").fill(offer.barcode);
    }
    const saved = page.waitForResponse((r) => r.url().includes("/items/save"), { timeout: 15000 });
    await page.locator(".modal-dialog #submit").click();
    const response = await saved;
    const body = await response
        .json()
        .catch(async () => ({ success: false, message: (await response.text()).slice(0, 200) }));
    await settle(page);
    return body;
}

async function items(ctx) {
    const { run } = ctx;
    const today = beirutDate(0);
    const plan = [
        ["milk", ctx.ar, { expiry: beirutDate(5).mdy, reminder: today.mdy }],
        ["cola", ctx.en, { offers: [ctx.expected.OFFERS.cola6] }],
        ["chips", ctx.ar, { expiry: beirutDate(-1).mdy, offers: [ctx.expected.OFFERS.chips3] }],
        ["rice", ctx.en, {}],
        ["detergent", ctx.en, {}],
    ];
    for (const [key, page, extra] of plan) {
        ctx.current = page;
        const body = await itemForm(ctx, page, key, extra);
        ctx.ids[key] = body.id;
        run.check(
            `Add item ${key} (${page === ctx.ar ? "Arabic" : "English"})`,
            "saved",
            body.success ? "saved" : `refused: ${body.message}`,
        );
    }
    await run.screenshot(ctx.en, "items-list-en");
    const item = ctx.expected.ITEMS;
    for (const key of Object.keys(item)) {
        const row =
            ctx.sql(`SELECT i.unit_price, i.item_number, IFNULL(GROUP_CONCAT(t.percent),''), i.taxable, IFNULL(i.expiry_date,''), IFNULL(i.reminder_date,''), i.receiving_quantity
            FROM ospos_items i LEFT JOIN ospos_items_taxes t ON t.item_id=i.item_id WHERE i.name=${q(item[key].name)} GROUP BY i.item_id`)[0];
        if (!row) {
            run.check(`Item ${key} saved`, "row", "missing", () => false);
            continue;
        }
        run.check(
            `Item ${key}: retail ${item[key].retailLL.toLocaleString("en")} LL kept as`,
            `$${item[key].usd}`,
            `$${row[0]}`,
            (e, a) => e === a,
        );
        if (!item[key].barcode)
            run.check(`Item ${key}: blank barcode generated`, "starts with 20", row[1], (e, a) => /^20\d+/.test(a));
        ctx.ids[`${key}Barcode`] = row[1];
        const taxText = item[key].tax === "none" ? "exempt" : "11%";
        const actualTax = row[3] === "0" ? "exempt" : row[2] ? `${Number(row[2])}%` : "default 11%";
        run.check(`Item ${key}: VAT`, taxText, actualTax, (e, a) => (e === "11%" ? /11%/.test(a) : e === a));
        if (key === "rice") run.check("Item rice: pack size", "10", Number(row[6]));
    }
    const offers = ctx.sql(
        `SELECT i.name, o.quantity, o.price, o.offer_number FROM ospos_item_offers o JOIN ospos_items i USING(item_id) WHERE o.deleted=0 ORDER BY o.offer_id`,
    );
    for (const [key, offer] of Object.entries(ctx.expected.OFFERS)) {
        const row = offers.find((r) => r[0] === item[offer.item].name);
        run.check(
            `Offer ${key}: ${offer.pieces} for ${offer.priceLL.toLocaleString("en")} LL kept as`,
            `$${offer.usd}`,
            row ? `$${row[2]}` : "missing",
        );
        if (row) ctx.ids[`${key}Barcode`] = row[3];
        if (row && !offer.barcode)
            run.check(`Offer ${key}: blank barcode generated`, "a barcode", row[3], (e, a) => a.length >= 8);
    }
    const dates = ctx.sql(
        `SELECT name, IFNULL(expiry_date,''), IFNULL(reminder_date,'') FROM ospos_items WHERE name IN (${q(item.milk.name)},${q(item.chips.name)})`,
    );
    for (const [name, expiry, reminder] of dates) {
        const key = name === item.milk.name ? "milk" : "chips";
        const wantExpiry = key === "milk" ? beirutDate(5).ymd : beirutDate(-1).ymd;
        run.check(`Item ${key}: expiry date saved`, wantExpiry, expiry.slice(0, 10));
        if (key === "milk") run.check("Item milk: reminder date saved", today.ymd, reminder.slice(0, 10));
    }
}

export const ORDER = {
    merchants,
    items,
    receivings,
    sales,
    returns,
    reports,
    inventory: (ctx) => inventory(ctx, "S7"),
    receivingEdit,
    saleEdit,
    restaurant,
};
