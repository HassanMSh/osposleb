// Short restaurant pass over the shared parts: Settings switch, Merchant page, one delivery, the reports.
import { settle } from "./lib.mjs";
import { receive, checkReceiving, checkStock, cost } from "./receivings.mjs";
import { receivingReports, inventory, openReport } from "./reports.mjs";

async function setLayout(ctx, layout) {
    const { admin, run } = ctx;
    ctx.current = admin;
    await admin.goto(`${ctx.base}/config`, { waitUntil: "domcontentloaded" });
    await settle(admin, 600);
    await admin.locator('a[data-toggle=tab]:has-text("General"), a[href*=general]').first().click();
    await settle(admin, 800);
    await admin.locator("#till_layout").selectOption(layout);
    const saved = admin.waitForResponse((r) => r.url().includes("/config/saveGeneral"), { timeout: 15000 });
    await admin.locator("#submit_general").click();
    const body = await (await saved).json().catch(() => ({}));
    await settle(admin, 600);
    run.check(
        `Settings: switch the till to the ${layout} version`,
        "saved",
        body.success ? "saved" : `refused: ${body.message || "no answer"}`,
    );
}

export async function restaurant(ctx) {
    const { run, en } = ctx;
    await setLayout(ctx, "restaurant");
    ctx.current = en;
    await en.goto(`${ctx.base}/sales`, { waitUntil: "domcontentloaded" });
    await settle(en, 800);
    const restaurantTill = await en.locator(".till-restaurant, .restaurant-till-layout").count();
    await run.screenshot(en, "restaurant-till");
    run.check(
        "Restaurant version: the till opens in the restaurant layout",
        "restaurant layout",
        restaurantTill ? "restaurant layout" : "shop layout",
    );

    const milkMenuItem = en.locator(".restaurant-menu-item").filter({ hasText: ctx.expected.ITEMS.milk.name }).first();
    if (await milkMenuItem.count()) {
        const categoryId = await milkMenuItem.evaluate((item) => item.closest(".restaurant-menu-category")?.id || "");
        const categoryIndex = categoryId.replace("restaurant-menu-category-", "");
        if (categoryIndex) await en.locator(`#restaurant-menu-tab-${categoryIndex}`).click();
        await milkMenuItem.click();
        await settle(en, 700);
    }
    const tender = en.locator("#complete_sale_form #amount_tendered");
    const tenderType = await tender.getAttribute("type").catch(() => null);
    const tenderVisible = await tender.isVisible().catch(() => false);
    const tenderLabel = await en.locator("#amount_tendered_label").count();
    const changeHelper = await en.locator("#change_helper").count();
    const restaurantTenderReady =
        (await milkMenuItem.count()) > 0 && tenderVisible && tenderType !== "hidden" && tenderLabel === 1 && changeHelper === 0;
    await run.screenshot(en, "restaurant-tender-box");
    run.check(
        "Restaurant version: Amount Tendered remains a visible box",
        "visible tender box, no shop change helper",
        restaurantTenderReady ? "visible tender box, no shop change helper" : "restaurant tender box did not render",
    );
    if (await en.locator("#cart_contents input[name=quantity]").count()) {
        await en.locator("#cancel_sale_button").click();
        await settle(en, 600);
    }

    await en.goto(`${ctx.base}/suppliers`, { waitUntil: "domcontentloaded" });
    await settle(en, 1000);
    const rows = await en.locator("#table tbody tr").count();
    await run.screenshot(en, "restaurant-merchants");
    run.check("Restaurant version: the Merchant page lists the three merchants", 3, rows);

    const r = await receive(ctx, en, "R4", {
        merchant: 2,
        currency: "USD",
        reference: "REST-404",
        lines: [{ item: "milk", qty: 6, price: "1.10" }],
    });
    await checkReceiving(ctx, "R4", r);
    checkStock(ctx, "R4");
    run.check(
        "Wholesale price of milk after R4 (average, rounded to 1,000 LL)",
        ctx.expected.COST.milk.afterR4,
        cost(ctx, "milk"),
    );

    await receivingReports(ctx, "restaurant pass");
    const sales = await openReport(ctx, en, "summary_sales");
    run.note("report", `Summary Sales (restaurant version): ${sales.summary.join(" | ")}`);
    await inventory(ctx, "R4");
    await setLayout(ctx, "shop");
}
