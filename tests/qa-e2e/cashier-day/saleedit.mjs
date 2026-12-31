// The English admin edits sales taken by the Arabic cashier (issue #425).
import { settle } from "./lib.mjs";

const ARABIC_WORDS = "'نقدي','نقدى','تعديل الصندوق'";

/** Opens a sale's edit window from Daily Sales, changes only the comment and saves. */
async function editComment(ctx, label, comment) {
    const { run, admin } = ctx;
    const id = ctx.ids[label];
    await admin.goto(`${ctx.base}/sales/manage`, { waitUntil: "domcontentloaded" });
    await settle(admin, 1200);
    const edit = admin.locator(`a.modal-dlg[href*='sales/edit/${id}'], a[data-href*='sales/edit/${id}']`).first();
    if (!(await edit.count())) {
        run.check(`Edit ${label} from Daily Sales`, `an edit button for ${label}`, "none found", () => false);
        return false;
    }
    await edit.click();
    const form = admin.locator(".modal-dialog form");
    await form.waitFor({ timeout: 10000 });
    await form.locator("textarea[name=comment]").fill(comment);
    await admin.locator(".modal-dialog #submit, .modal-dialog button:has-text('Submit')").first().click();
    await settle(admin, 1500);
    await run.screenshot(admin, `${label}-edited-by-admin`);
    return true;
}

/** Payment rows of a sale as "type amount refund", in id order. */
function payments(ctx, label) {
    return ctx
        .sql(`SELECT payment_type, payment_amount, cash_refund FROM ospos_sales_payments WHERE sale_id=${ctx.ids[label]} ORDER BY payment_id`)
        .map((row) => row.join(" "))
        .join(" | ");
}

/** Old and new payments of the newest audit "edit" line of a sale. */
function auditPayments(ctx, label) {
    const row = ctx.sql(
        `SELECT old_values, new_values FROM ospos_audit_log WHERE action='edit' AND record_type='sale' AND record_id=${ctx.ids[label]} ORDER BY audit_id DESC LIMIT 1`,
    )[0];
    if (!row) return null;
    const [oldValues, newValues] = row.map((value) => JSON.parse(value || "{}"));
    return { old: JSON.stringify(oldValues.payments ?? null), new: JSON.stringify(newValues.payments ?? null) };
}

export async function saleEdit(ctx) {
    const { run } = ctx;

    // Every payment saved today, by either cashier, uses the fixed English word.
    const arabicRows = ctx.one(`SELECT COUNT(*) FROM ospos_sales_payments WHERE payment_type IN (${ARABIC_WORDS})`);
    run.check("No payment saved today uses an Arabic word", "0", arabicRows);

    // S2 is an Arabic cashier's sale. First edit it as it was saved by this version.
    const s2Before = payments(ctx, "S2");
    if (await editComment(ctx, "S2", "Checked by the owner")) {
        run.check("S2 (Arabic cashier, saved as Cash): payments unchanged after the admin edits the comment", s2Before, payments(ctx, "S2"));
        const audit = auditPayments(ctx, "S2");
        run.check("S2: the audit edit line has no payment change", audit?.old ?? "no edit line", audit?.new ?? "no edit line");
    }

    // A sale saved before this fix holds نقدي. Make S2 look like one, then edit it again.
    ctx.sql(`UPDATE ospos_sales_payments SET payment_type='نقدي' WHERE sale_id=${ctx.ids.S2} AND payment_type='Cash'`);
    const oldBefore = payments(ctx, "S2");
    const auditCount = ctx.one(`SELECT COUNT(*) FROM ospos_audit_log WHERE action='edit' AND record_id=${ctx.ids.S2}`);
    if (await editComment(ctx, "S2", "Checked again by the owner")) {
        run.check("S2 saved as نقدي (old sale): payments unchanged after the admin edits the comment", oldBefore, payments(ctx, "S2"));
        const audit = auditPayments(ctx, "S2");
        run.check("S2 saved as نقدي: the audit edit line has no payment change", audit?.old ?? "no edit line", audit?.new ?? "no edit line");
        run.check(
            "S2 saved as نقدي: the comment edit wrote one audit line",
            Number(auditCount) + 1,
            Number(ctx.one(`SELECT COUNT(*) FROM ospos_audit_log WHERE action='edit' AND record_id=${ctx.ids.S2}`)),
        );
    }
    // Put S2 back so the reports read the same rows as before.
    ctx.sql(`UPDATE ospos_sales_payments SET payment_type='Cash' WHERE sale_id=${ctx.ids.S2} AND payment_type='نقدي'`);
}
