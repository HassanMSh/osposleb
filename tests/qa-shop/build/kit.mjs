// Collects checks and turns their steps into plain English for the person reading the checklist.
import { ITEMS, usd } from "./oracle.mjs";
export const checks = []; const used = new Set();
/**
 * Adds one check. steps: ["action", ...] or ["expect", reader, args, op, value, "what it proves"].
 * look: what a person must see in the screenshot, as a yes/no question.
 */
export function check(id, area, title, issues, source, steps, more = {}) {
    if (used.has(id)) throw new Error(`Two checks are called ${id}`); used.add(id);
    if (!source) throw new Error(`${id} has no source`);
    if (!steps.some((s) => s[0] === "expect") && !more.look) throw new Error(`${id} checks nothing`);
    const user = steps.find((s) => s[0] === "as")?.[1] ?? "nobody";
    checks.push({ id, area, title, issues, source, user, permission: PEOPLE[user], part: more.part ?? "client", priority: more.priority ?? 2, needs: more.needs ?? [], settings: more.settings ?? {}, start: more.start ?? "the start data in fixture.sql", how: more.look ? (steps.some((s) => s[0] === "expect") ? "script and screenshot" : "screenshot") : "script", look: more.look ?? null, steps, words: steps.map(words) });
}
export const is = (reader, args, value, why = "") => ["expect", reader, args, "is", String(value), why];
export const has = (reader, args, value, why = "") => ["expect", reader, args, "has", String(value), why];
export const hasnt = (reader, args, value, why = "") => ["expect", reader, args, "hasnt", String(value), why];
export const near = (reader, args, value, room, why = "") => ["expect", reader, args, "near", [String(value), room], why];
export const match = (reader, args, value, why = "") => ["expect", reader, args, "match", String(value), why];
export const db = (label, query, value) => ["expect", "db", [label, query], "is", String(value), label];

export const PEOPLE = {
    admin: "administrator, English", owner: "everything except Settings, Taxes and Attributes, Arabic", cashier1: "till with discount and returns, Items, Sales reports, Arabic",
    cashier2: "same as cashier1", limited: "till only, no discount, no returns, Arabic", keeper: "Receivings, Items, Merchants, Arabic", english1: "same as cashier1, English", nobody: "not signed in",
};
const ITEM = Object.fromEntries(Object.values(ITEMS).map((i) => [i.code, i.pieces ? `${i.name} ${i.offer ? "offer" : "box"} of ${i.pieces}` : i.name]));
const code = (c) => (ITEM[c] ? `${c} (${ITEM[c]})` : c);
const T = {
    as: (u) => `Use the browser of ${u}`, till: () => "Open the till", scan: (...c) => `Scan ${c.map(code).join(", then ")}`, qty: (n, v) => `Set the quantity of ${n} to ${v}`, discount: (n, v) => `Type ${v}% discount on ${n}`,
    price: (n, v) => `Type the price ${v} LL on ${n}`, saleDiscount: (v) => `Type ${v}% for the whole sale and press Apply`, helper: (c, v) => `In the change box choose ${c === "usd" ? "dollars" : "pounds"} and type ${v}`,
    complete: () => "Press Complete", removeLine: (n) => `Press the trash button of ${n} and confirm`, trash: (n) => `Press the trash button of ${n}`, mode: (m) => `Change the till mode to ${m}`, returnMode: () => "Open the till in Return mode",
    scanReceipt: () => "Scan the receipt of the sale", suspend: () => "Press Suspend", resume: () => "Open Suspended sales and take the sale back", cancelSale: () => "Press Cancel sale and confirm", search: (p, n) => `Type "${p}" in the search box and choose ${n}`,
    quickOpen: () => "Open the quick categories window", quickAdd: (n, g) => `Tap ${n}${g ? ` in the ${g} group` : ""}`, quickClose: () => "Close the window", sell: (...c) => `Sell ${c.map(code).join(", ")}`, open: (u) => `Go to the address ${u}`,
    receivings: () => "Open Receivings", recvScan: (...c) => `Scan ${c.map(code).join(", then ")} in Receivings`, recvSet: (n, f, v) => `On the line of ${n}, set ${f} to ${v}`, recvPercent: (n) => `Switch the discount of ${n} between percent and amount`, recvMode: (m) => `Change Receivings to ${m}`,
    merchant: (t, n) => `Type "${t}" in the merchant box and choose ${n}`, currency: (c) => `Choose ${c} as the currency`, payWith: (v) => `Choose ${v} as the payment`, finishReceiving: () => "Press Finish", recvReceiptReturn: () => "In Return mode scan the number of that receiving", recvRemove: (n) => `Remove the line of ${n}`,
    itemNew: () => "Open a new item form", itemOpen: (i) => `Open item ${i}`, item: (v) => `Fill in ${Object.entries(v).map(([k, x]) => `${k} = ${x}`).join(", ")}`, itemSave: () => "Save the item", itemSaveNew: () => "Press New (save and start another)", extraBarcode: (...c) => `Add the extra barcodes ${c.join(", ")}`,
    stockChange: (i, b, w) => `Change the stock of item ${i} by ${b} with the note "${w}"`, expense: (v) => `Record an expense: ${Object.entries(v).map(([k, x]) => `${k} = ${x}`).join(", ")}`, report: (s, t) => `Open the report ${s}${t ? ` (${t})` : ""} for today`, showSales: () => "Open Show sales", receipt: () => "Open the sale's receipt again",
    send: (m, u) => `Send ${m} ${u} straight to the shop, without the page's button`, theme: (t) => `Choose the ${t} theme`, size: (w, h) => `Use a screen of ${w} × ${h}`, press: (k) => `Press ${k}`, typeText: (t) => `Type ${t}`, click: (s) => `Click ${s}`, fill: (s, v) => `Type ${v || "nothing"} in ${s}`, tick: (s, on) => `${on === false ? "Untick" : "Tick"} ${s}`,
    choose: (s, v) => `Choose ${v} in ${s}`, set: (v) => `Settings: ${Object.entries(v).map(([k, x]) => `${k} = ${x || "empty"}`).join(", ")}`, sql: (l) => `Start data: ${l}`, offline: (on) => (on === false ? "Connect the network again" : "Cut the network"), expireSession: () => "End every sign-in on the server", reload: () => "Reload the page", back: () => "Press the browser's Back button", signOut: () => "Sign out",
    signInAs: (u) => `Sign in as ${u}`, tryPassword: (u) => `Try to sign in as ${u} with this password`, slowAnswer: (p, ms) => `Hold the shop's next answer to ${p} back for ${ms / 1000} s`, loseAnswer: (p, ms) => `Lose the shop's next answer to ${p}${ms ? ` after ${ms / 1000} s` : ""}`, dropRequest: (p) => `Break the network for the next request to ${p}`, waitFor: (s) => `Wait until ${s} is on the page`, itemSaveAndClose: () => "Press Save and close the window at once", slow: (p, ms) => `Make ${p} answer ${ms / 1000} s late`, remember: (k) => `Write down ${k}`, listSearch: (v) => `Search the list for ${v}`, selectRow: (n) => `Tick the row of ${n}`, employeeOpen: (i) => `Open employee ${i}`, employeeNew: () => "Open a new employee form", dialogTab: (t) => `Open the tab ${t.replace(/[#_]/g, " ").trim()}`, dialogSave: () => "Save", dialogClose: () => "Close the window", wait: (ms) => `Wait ${ms / 1000} s`, recvEditItem: (n) => `Press the item button on the line of ${n}`, heldList: () => "Open Suspended sales", shot: (n) => `Take the screenshot "${n}"`, shotParts: (n) => `Take pictures of every part of the open window, named "${n}-1", "${n}-2", and so on`, both: (a) => `At the same moment: ${a.map((x) => `${x[0]} does ${x[1]}`).join(" and ")}`, tapDish: (id) => `Press dish ${id}, opening its category first`, setYesterday: () => "Change the date to yesterday", typeDiscount: (n, v) => `Type ${v}% discount on ${n} and stay in the box`, openWindow: (x) => `Click ${x} and go to the new window`, labelCopies: (x, n) => `Press Print label (${x}) and ask for ${n} copies`, doubleClick: (s) => `Click ${s} twice quickly`,
};
const OP = { is: "is", has: "contains", hasnt: "does not contain", match: "fits the pattern", near: "is" };
function words(s) {
    if (s[0] !== "expect") return T[s[0]] ? T[s[0]](...s.slice(1)) : s.map(String).join(" ");
    const [, reader, args, op, value, why] = s; const v = op === "near" ? `${value[0]} (± ${value[1]})` : `"${value}"`;
    return `→ ${why || READ[reader]?.(...args) || `${reader} ${args.join(" ")}`} ${why && reader === "db" ? "=" : OP[op]} ${v}`;
}
const READ = {
    due: () => "Amount due in dollars", dueLL: () => "Amount due in pounds", vatShown: () => "VAT on the till", change: () => "Change (dollars / pounds)", receiptTotal: () => "Total on the receipt", receiptLL: () => "Pounds on the receipt", saleVat: () => "Saved VAT", salePaid: () => "Saved payment", saleLL: () => "Saved pound total",
    stock: (i) => `Stock of item ${i}`, stockLog: (i) => `Stock history of item ${i} adds up to its stock, which`, saved: () => "Saved", lines: () => "Lines in the cart", notice: () => "Till message", note: () => "Message", path: () => "Page address", page: () => "The page", layout: (r) => `Text cut off, off the screen or too faint (${r ?? "whole page"})`, access: () => "The shop's answer", figure: (i) => `Show sales, ${i.replaceAll("-", " ")}`, overview: (i) => `Reports page, ${i.replaceAll("-", " ")}`,
    summary: (l) => `Report total "${l}"`, row: (n) => `Report row of ${n}`, table: () => "The table", receiptText: () => "The receipt", recvTotal: (p) => `Receivings ${p.replaceAll("-", " ")}`, recvAmount: (n, p) => `${n} line, ${p.replaceAll("-", " ")}`, recvField: (n, f) => `${n} line, ${f}`, recvLines: () => "Lines in Receivings", itemField: (c, f) => `Item ${c}, ${f}`, itemByName: (n, f) => `Item ${n}, ${f}`, lineTotalLL: (n) => `${n} line total in pounds`, lineQty: (n) => `${n} quantity`, linePrice: (n) => `${n} unit price in pounds`, lineDiscount: (n) => `${n} discount`, helper: () => "Change box holds", held: () => "Suspended sales", salesSaved: () => "Saved sales", audit: () => "Audit log", printed: () => "Print jobs started", times: (t) => `How often "${t}" is on the page`,
};
/** Expected till, receipt and saved amounts of a sale, used by every selling check. */
export function saleExpect(o, { receipt = true } = {}) {
    const src = "worked out from the price rules"; void src;
    return { before: [is("due", [], usd(o.total)), is("dueLL", [], o.ll), is("vatShown", [], usd(o.vat))], after: [is("saved", [], "yes"), ...(receipt ? [is("receiptTotal", [], usd(o.total)), is("receiptLL", [], o.ll)] : []), is("saleVat", [], usd(o.vat)), is("salePaid", [], usd(o.total)), is("saleLL", [], o.ll)] };
}
