// Works out the expected amounts from the owner's rules alone. It never reads the app or its code's results.
// Rules: prices are dollars with two decimals; the pound unit price is rounded to the nearest 1,000 (500 goes up), then
// multiplied (#137); an offer or box rounds once per pack; a whole-sale percent is taken from the pound total and rounded
// to 1,000 (#270); VAT is worked out once per sale and rate, in cents (#355); with tax included it is inside the price.
export const RATE = 90000;
/** Rounds away from zero at the half, on whole numbers scaled up to avoid binary fractions. */
export function round(n, step = 1) { const v = Number((Math.abs(n) / step).toFixed(6)); return Math.sign(n) * Math.floor(v + 0.5) * step || 0; }
export const cents = (v) => round(v * 100) / 100;
export const thousand = (v) => round(v, 1000);
export const usd = (v) => (Math.abs(v) < 0.005 ? 0 : v).toFixed(2);

export const ITEMS = {
    pepsi: { id: 101, code: "5280000000101", name: "Pepsi", price: 0.5, cost: 0.3, vat: 11 },
    milk: { id: 102, code: "5280000000102", name: "حليب", price: 1.5, cost: 1, vat: 0 },
    rice: { id: 103, code: "5280000000103", name: "Rice", price: 5, cost: 3.5, vat: 11 },
    gum: { id: 104, code: "5280000000104", name: "Gum", price: 0.11, cost: 0.05, vat: 11 },
    chips: { id: 105, code: "5280000000105", name: "Chips", price: 0.72, cost: 0.4, vat: 11 },
    whisky: { id: 106, code: "5280000000106", name: "Whisky", price: 50, cost: 30, vat: 11 },
    reduced: { id: 109, code: "5280000000109", name: "Reduced", price: 1, cost: 0.6, vat: 5 },
    machine: { id: 116, code: "5280000000116", name: "Machine", price: 1000, cost: 800, vat: 11 },
    olba: { id: 101, code: "5280000000606", name: "Pepsi", price: 2.83, cost: 0.3, vat: 11, pieces: 6, word: "علبة" },
    box: { id: 101, code: "5280000000624", name: "Pepsi", price: 12, cost: 0.3, vat: 11, pieces: 24, word: "صندوق" },
    ricebox: { id: 103, code: "5280000000634", name: "Rice", price: 18.89, cost: 3.5, vat: 11, pieces: 4, word: "صندوق" },
    offer: { id: 101, code: "2200000000033", name: "Pepsi", price: 1.33, cost: 0.3, vat: 11, pieces: 3, word: "عرض", offer: true },
};

/** One sold line: [item key, quantity, discount percent]. */
export function line([key, qty = 1, disc = 0], included = true) {
    const it = ITEMS[key]; const paid = it.price * (1 - disc / 100); const net = cents(paid * qty);
    const add = included ? 1 : 1 + it.vat / 100;
    return { it, key, qty, disc, unitLL: thousand(paid * add * RATE), ll: thousand(paid * add * RATE) * qty, usd: net, pieces: qty * (it.pieces ?? 1) };
}

/** Totals of a sale. Returned sales use negative quantities. */
export function sale(lines, saleDisc = 0, included = true) {
    const rows = lines.map((l) => line(l, included)); const gross = cents(rows.reduce((s, r) => s + r.usd, 0));
    const off = cents(gross * saleDisc / 100); const net = cents(gross - off); const groups = {};
    for (const r of rows) groups[r.it.vat] = (groups[r.it.vat] ?? 0) + r.usd;
    // The whole-sale discount is shared in cents by value; the last line takes the remainder.
    let left = off; rows.forEach((r, i) => { r.share = i === rows.length - 1 ? cents(left) : cents(off * r.usd / (gross || 1)); left -= r.share; });
    let vat = 0;
    for (const rate of Object.keys(groups).map(Number)) { const base = cents(rows.filter((r) => r.it.vat === rate).reduce((s, r) => s + r.usd - r.share, 0)); vat += cents(included ? base * rate / (100 + rate) : base * rate / 100); }
    vat = cents(vat); const sumLL = rows.reduce((s, r) => s + r.ll, 0); const ll = sumLL - thousand(sumLL * saleDisc / 100);
    const total = included ? net : cents(net + vat); const cost = cents(rows.reduce((s, r) => s + r.it.cost * r.pieces, 0));
    return { rows, total, ll, vat, beforeVat: cents(total - vat), cost, pieces: rows.reduce((m, r) => ({ ...m, [r.it.id]: (m[r.it.id] ?? 0) + r.pieces }), {}) };
}

/** Change from the pound total only: pounds rounded to 1,000, dollars to the cent (#449, #374). */
export function change(ll, currency, given) { const left = (currency === "usd" ? given * RATE : given) - ll; return `${usd(cents(left / RATE))} / ${thousand(left)}`; }

/** One received line. A fixed amount comes off the whole line; free units are not paid; the typed price and the discount have the VAT inside (owner 2026-12-29, #523), rounded to the step of the currency. */
export function received({ cost, qty, free = 0, disc = 0, fixed = 0, vat, step = 0.01 }) {
    const total = cost * (qty - free) * (1 - disc / 100) - fixed; const v = round(total * vat / (100 + vat), step); return { net: total - v, vat: v, total };
}
