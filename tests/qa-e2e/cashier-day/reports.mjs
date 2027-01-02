// End of day: Show sales, the sales, tax, payment, receiving and inventory reports, and the receiving audit lines.
import { settle, money } from "./lib.mjs";

const digits = (text) =>
    String(text)
        .replace(/[٠-٩]/g, (d) => String("٠١٢٣٤٥٦٧٨٩".indexOf(d)))
        .replace(/٬/g, ",")
        .replace(/٫/g, ".");

/** Returns the payment lines under Show sales, such as "Cash: $36.73". */
async function showSalesFooter(page) {
    return (await page.locator("#payment_summary .summary_row").allInnerTexts()).map(digits);
}

/** Splits report text into non-empty lines. */
function tableLines(text) {
    return text
        .split("\n")
        .map((line) => line.trim())
        .filter(Boolean);
}

/** Reads ids, one-page row batches, and totals from the shared paged report parts. */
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
            const summaryRoot = document.createElement("div");
            summaryRoot.innerHTML = totals.html;
            return {
                summary: [...summaryRoot.querySelectorAll(".summary_row")].map((row) => row.innerText),
                table: rows.map((row) => Object.entries(row).filter(([key]) => !["edit", "key"].includes(key)).map(([, value]) => value).join(" ")).join("\n"),
                rows,
            };
        }
        throw new Error("Paged report changed repeatedly while reading its parts");
    });
}

/**
 * Checks that cash shows as one line in the viewer's language, whatever language each cashier used (#371).
 * With a total, the cash line must hold the whole day's cash.
 */
async function checkCashLines(ctx, page, where, lines, label, otherLabel, total = null) {
    const own = lines.filter((line) => line.includes(label) && !/adjust|تعديل/i.test(line));
    const other = lines.filter((line) => line.includes(otherLabel));
    ctx.run.check(
        `${where}: cash is one line labelled ${label}, none labelled ${otherLabel}`,
        `1 ${label} line, 0 ${otherLabel}`,
        `${own.length} ${label} line, ${other.length} ${otherLabel} (${lines.join(" | ").slice(0, 200)})`,
        (e, a) => a.startsWith(e),
    );
    if (total !== null) {
        const amounts = own.length === 1 ? [...own[0].matchAll(/\$\s?(-?[\d,]+\.\d{2})/g)].map((m) => money(m[1])) : [];
        ctx.run.check(
            `${where}: the cash line holds the whole day's cash`,
            total,
            amounts.find((v) => Math.abs(v - Number(total)) <= 0.011) ?? amounts.join(" / "),
            (e, a) => Math.abs(Number(e) - Number(a)) <= 0.011,
        );
    }
}

/** Opens a report the way a person does: the report's input page, today's default range, Submit. */
export async function openReport(ctx, page, slug, { type, supplier } = {}) {
    ctx.current = page;
    await page.goto(`${ctx.base}/reports/${slug}`, { waitUntil: "domcontentloaded" });
    await settle(page, 400);
    if (type !== undefined && (await page.locator("#input_type").count()))
        await page.locator("#input_type").selectOption(type);
    if (supplier !== undefined && (await page.locator("#supplier_id").count()))
        await page.locator("#supplier_id").selectOption({ label: supplier });
    if (await page.locator("#generate_report").count()) {
        await Promise.all([
            page.waitForURL((url) => url.pathname.split("/").length > 4, { timeout: 20000 }),
            page.locator("#generate_report").click(),
        ]);
    }
    await settle(page, 1200);
    let summary;
    let table;
    if (await page.locator(".reports-paged-details").count()) {
        await page.waitForFunction(() => document.querySelector("#table_holder")?.dataset.reportLoaded === "true", undefined, { timeout: 20000 });
        const parts = await readPagedReportParts(page);
        summary = parts.summary.map(digits);
        table = digits(parts.table);
    } else {
        summary = (await page.locator("#report_summary .summary_row").allInnerTexts()).map(digits);
        table = digits(await page.locator("#table_holder").innerText().catch(() => ""));
    }
    const shot = await ctx.run.screenshot(
        page,
        `report-${slug}${supplier ? "-" + supplier.replace(/[^A-Za-z]+/g, "") : ""}`,
    );
    return { summary, table, shot, url: page.url() };
}

/** Finds a summary row by any of its labels and returns its number. */
function summaryValue(summary, labels) {
    const row = summary.find((r) => labels.some((label) => r.toLowerCase().startsWith(label.toLowerCase())));
    return row ? money(row.split(":").slice(1).join(":")) : null;
}

export async function reports(ctx) {
    const { run, en, ar } = ctx;
    const D = ctx.expected.DAY;
    const near = (tolerance) => (e, a) =>
        a !== null && Math.abs(Number(e) - Number(a)) <= Number(tolerance || 0) + 0.0001;

    // Show sales, as the English cashier.
    ctx.current = en;
    await en.goto(`${ctx.base}/sales/manage`, { waitUntil: "domcontentloaded" });
    await settle(en, 1500);
    const daily = digits(await en.locator("body").innerText());
    await run.screenshot(en, "show-sales-en");
    ctx.showSalesText = daily;
    const dailyRows = await en.locator("#table tbody tr").count();
    run.check(
        "Show sales lists every completed sale and the return",
        D.count,
        dailyRows,
        (e, a) => Number(a) >= Number(e),
    );

    await checkCashLines(ctx, en, "Show sales (English)", await showSalesFooter(en), "Cash", "نقدي");
    ctx.current = ar;
    await ar.goto(`${ctx.base}/sales/manage`, { waitUntil: "domcontentloaded" });
    await settle(ar, 1500);
    await run.screenshot(ar, "show-sales-ar");
    await checkCashLines(ctx, ar, "Show sales (Arabic)", await showSalesFooter(ar), "نقدي", "Cash");
    ctx.current = en;

    // Summary Sales (Transactions).
    let r = await openReport(ctx, en, "summary_sales");
    run.note("report", `Summary Sales: ${r.summary.join(" | ")}`);
    run.check("Summary Sales: subtotal", D.subtotal, summaryValue(r.summary, ["Subtotal"]), near(D.usdTolerance));
    run.check("Summary Sales: VAT", D.tax, summaryValue(r.summary, ["Tax", "VAT"]), near(0));
    run.check("Summary Sales: total", D.total, summaryValue(r.summary, ["Total:", "Total"]), near(D.usdTolerance));
    const llRow = r.summary.find((row) => / LL/.test(row));
    run.check(
        "Summary Sales: LL total",
        D.ll,
        llRow ? money(llRow.split(":").slice(1).join(":")) : "no LL row",
        (e, a) => Number(e) === Number(a),
    );

    // Taxes report.
    r = await openReport(ctx, en, "summary_taxes");
    run.note("report", `Taxes: ${r.summary.join(" | ")} || ${r.table.replace(/\s+/g, " ").slice(0, 300)}`);
    run.check("Taxes report: VAT total", D.tax, summaryValue(r.summary, ["Tax", "VAT"]), near(0));
    run.check("Taxes report: total", D.total, summaryValue(r.summary, ["Total"]), near(D.usdTolerance));

    // Payments report: the cash in the drawer.
    r = await openReport(ctx, en, "summary_payments");
    run.note("report", `Payments: ${r.summary.join(" | ")} || ${r.table.replace(/\s+/g, " ").slice(0, 300)}`);
    const cashMatch = r.table.match(/Cash[^\n$]*\$\s?([\d,]+\.\d{2})/);
    run.check(
        "Payments report: one cash row holds the whole day's cash",
        D.total,
        cashMatch ? money(cashMatch[1]) : null,
        near(D.usdTolerance),
    );
    await checkCashLines(ctx, en, "Payments report (English)", tableLines(r.table), "Cash", "نقدي", D.total);
    r = await openReport(ctx, ar, "summary_payments");
    await checkCashLines(ctx, ar, "Payments report (Arabic)", tableLines(r.table), "نقدي", "Cash", D.total);

    // Same Summary Sales in Arabic, to check the Arabic screen shows the same numbers.
    r = await openReport(ctx, ar, "summary_sales");
    run.note("report", `Summary Sales (Arabic): ${r.summary.join(" | ")}`);
    const arTotal = r.summary.map((row) => money(row.split(":").slice(1).join(":"))).filter((v) => v !== null);
    run.check(
        "Summary Sales in Arabic shows the same total",
        D.total,
        arTotal.find((v) => Math.abs(v - Number(D.total)) <= 0.011) ?? arTotal.join(" / "),
        near(D.usdTolerance),
    );

    await receivingReports(ctx, "shop pass");
}

/** Detailed Receivings for all merchants and per merchant, and the audit lines. */
export async function receivingReports(ctx, pass) {
    const { run, en } = ctx;
    const R = ctx.expected.RECEIVINGS;
    const labels = pass === "shop pass" ? ["R1", "R2", "R3", "RR"] : ["R1", "R2", "R3", "RR", "R4"];
    const sum = (key) => labels.reduce((t, l) => t + Number(R[l][key]), 0);
    const total = sum("total").toFixed(2);
    const vat = sum("vat").toFixed(2);
    const ll = sum("ll");
    let r = await openReport(ctx, en, "detailed_receivings", { type: "all" });
    run.note("report", `Detailed Receivings (${pass}): ${r.summary.join(" | ")}`);
    run.check(
        `Detailed Receivings, all merchants (${pass}): total`,
        total,
        summaryValue(r.summary, ["Total"]),
        (e, a) => Number(e) === Number(a),
    );
    run.check(
        `Detailed Receivings, all merchants (${pass}): VAT`,
        vat,
        summaryValue(r.summary, ["VAT", "Tax"]),
        (e, a) => Number(e) === Number(a),
    );
    const llRow = r.summary.find((row) => / LL/.test(row));
    run.check(
        `Detailed Receivings, all merchants (${pass}): LL total`,
        ll,
        llRow ? money(llRow.split(":").slice(1).join(":")) : "no LL row",
        (e, a) => Number(e) === Number(a),
    );
    for (const [index, merchant] of ctx.expected.MERCHANTS.entries()) {
        const mine = labels.filter((l) => R[l].merchant === index);
        const mt = mine.reduce((t, l) => t + Number(R[l].total), 0).toFixed(2);
        const ml = mine.reduce((t, l) => t + R[l].ll, 0);
        r = await openReport(ctx, en, "detailed_receivings", { type: "all", supplier: merchant });
        run.check(
            `Detailed Receivings for ${merchant} (${pass}): total`,
            mt,
            summaryValue(r.summary, ["Total"]),
            (e, a) => Number(e) === Number(a),
        );
        const row = r.summary.find((s) => / LL/.test(s));
        run.check(
            `Detailed Receivings for ${merchant} (${pass}): LL total`,
            ml,
            row ? money(row.split(":").slice(1).join(":")) : "no LL row",
            (e, a) => Number(e) === Number(a),
        );
    }
    const audit = ctx.sql(
        "SELECT action, record_type, record_id, employee_name FROM ospos_audit_log ORDER BY audit_id",
    );
    const finished = audit.filter((a) => a[0] === "finish").map((a) => Number(a[2]));
    run.check(
        `Audit log (${pass}): one "finish" line per receiving`,
        labels.map((l) => ctx.ids[l]).join(","),
        labels.map((l) => (finished.includes(ctx.ids[l]) ? ctx.ids[l] : "missing")).join(","),
    );
}

/** Edits R1's merchant comment from the report, as a person would, and checks the audit "edit" line. */
export async function receivingEdit(ctx) {
    const { run, admin } = ctx;
    const before = Number(ctx.one("SELECT COUNT(*) FROM ospos_audit_log WHERE action='edit'"));
    await openReport(ctx, admin, "detailed_receivings", { type: "all" });
    const edit = admin
        .locator(
            `a.modal-dlg[href*='receivings/edit/${ctx.ids.R1}'], a[data-href*='receivings/edit/${ctx.ids.R1}'], button[data-href*='receivings/edit/${ctx.ids.R1}']`,
        )
        .first();
    if (!(await edit.count())) {
        run.check("Edit R1 from Detailed Receivings", "an edit button for R1", "none found", () => false);
        return;
    }
    await edit.click();
    const form = admin.locator(".modal-dialog form");
    await form.waitFor({ timeout: 10000 });
    await form.locator("textarea[name=comment]").fill("Invoice checked by the owner");
    await admin.locator(".modal-dialog #submit, .modal-dialog button:has-text('Submit')").first().click();
    await settle(admin, 1200);
    await run.screenshot(admin, "R1-edited");
    const after = Number(ctx.one("SELECT COUNT(*) FROM ospos_audit_log WHERE action='edit'"));
    run.check("Editing R1's comment writes one audit edit line", before + 1, after);
    const comment = ctx.one(`SELECT comment FROM ospos_receivings WHERE receiving_id=${ctx.ids.R1}`);
    run.check("R1's comment is saved", "Invoice checked by the owner", comment);
}

/** Inventory Summary report and the stock table agree with the expected stock. */
export async function inventory(ctx, step) {
    const { run, en } = ctx;
    const want = {};
    for (const [name, values] of ctx.expected.STOCK_STEPS) {
        Object.assign(want, values);
        if (name === step) break;
    }
    await openReport(ctx, en, "inventory_summary");
    // Read the Quantity column by its header, not any number on the row.
    const rows = await en.locator("#table").evaluate((table) => {
        const headers = [...table.querySelectorAll("thead th")].map((th) => th.innerText.trim());
        const column = headers.findIndex((h) => /^(Quantity|الكمية)$/.test(h));
        return [...table.querySelectorAll("tbody tr")].map((tr) => {
            const cells = [...tr.querySelectorAll("td")].map((td) => td.innerText.trim());
            return { text: cells.join(" "), quantity: column >= 0 ? cells[column] : null };
        });
    });
    for (const [key, quantity] of Object.entries(want)) {
        const name = ctx.expected.ITEMS[key].name;
        const row = rows.find((r) => r.text.includes(name));
        run.check(
            `Inventory Summary report: ${key} quantity (${step})`,
            quantity,
            row ? (row.quantity ?? "no Quantity column") : "not listed",
            (e, a) => Number(e) === Number(a),
        );
    }
}
