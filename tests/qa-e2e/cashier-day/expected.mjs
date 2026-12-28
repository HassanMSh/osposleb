// Expected numbers for the cashier day, worked out by hand before the run (issue #369).
// Rate 89,500 LL per dollar. Item prices are typed in LL and kept in dollars with two decimals.
// TVA 11% is added on top and rounded once per sale. The LL total rounds each unit to 1,000 LL.

export const RATE = 89500;

// Retail prices as typed in the item form (LL) and the dollars they are kept as.
export const ITEMS = {
    milk: {
        name: "حليب طازج 1L",
        barcode: "6291000000011",
        retailLL: 135000,
        usd: "1.51",
        tax: "none",
        unitLL: 135000,
    },
    cola: { name: "Cola 330ml", barcode: "6291000000028", retailLL: 89500, usd: "1.00", tax: "inherit", unitLL: 99000 },
    chips: { name: "شيبس Chips 50g", barcode: "", retailLL: 67125, usd: "0.75", tax: "inherit", unitLL: 75000 },
    rice: {
        name: "Rice 5kg",
        barcode: "6291000000035",
        retailLL: 447500,
        usd: "5.00",
        tax: "none",
        unitLL: 448000,
        pack: 10,
    },
    detergent: {
        name: "Detergent 3L",
        barcode: "6291000000042",
        retailLL: 1200000,
        usd: "13.41",
        tax: "own",
        unitLL: 1332000,
    },
};

// Offers: price typed in LL, kept as dollars before TVA; the customer pays TVA on top.
export const OFFERS = {
    cola6: { item: "cola", pieces: 6, priceLL: 450000, barcode: "6291000000660", usd: "5.03", unitLL: 500000 },
    chips3: { item: "chips", pieces: 3, priceLL: 180000, barcode: "", usd: "2.01", unitLL: 200000 },
};

export const MERCHANTS = ["Dairy Co", "Beverages SARL", "سوق الجملة Wholesale Market"];

// Deliveries. total is what the merchant is paid in dollars; ll is the saved LL total.
export const RECEIVINGS = {
    R1: {
        merchant: 0,
        currency: "USD",
        lines: "milk 24 x $1.00, exempt",
        subtotal: "24.00",
        vat: "0.00",
        total: "24.00",
        ll: 2148000,
    },
    R2: {
        merchant: 1,
        currency: "LBP",
        lines: "cola 48 (6 free) x 60,000 LL, 11%; chips 30 x 30,000 LL, 11%",
        subtotal: "38.34",
        vat: "4.22",
        total: "42.56",
        ll: 3796200,
    },
    R3: {
        merchant: 2,
        currency: "USD",
        lines: "rice 2 packs of 10 x $3.50, exempt; detergent 12 x $8.00 less 5%, 11%",
        subtotal: "161.20",
        vat: "10.03",
        total: "171.23",
        ll: 15325000,
    },
    RR: {
        merchant: 2,
        currency: "USD",
        lines: "return detergent 2 x $8.00, 11%",
        subtotal: "-16.00",
        vat: "-1.76",
        total: "-17.76",
        ll: -1590000,
    },
    R4: {
        merchant: 2,
        currency: "USD",
        lines: "restaurant pass: milk 6 x $1.10, exempt",
        subtotal: "6.60",
        vat: "0.00",
        total: "6.60",
        ll: 591000,
    },
};

// Sales. subtotal is before TVA and after discounts. The tender fixture is entered in the change helper only; the shop saves the exact total due and the receipt has no change. changeUsd and changeLL are helper figures based on the LL total (#449), with changeLL rounded to the nearest 1,000 LL (#374).
export const SALES = {
    S1: {
        who: "ar",
        what: "milk x2, cola x1",
        subtotal: "4.02",
        tax: "0.11",
        total: "4.13",
        ll: 369000,
        tender: { currency: "usd", amount: 5, changeUsd: "0.88", changeLL: 79000 },
    },
    S2: {
        who: "ar",
        what: "chips x1 (expired), detergent x1 less 10%",
        subtotal: "12.82",
        tax: "1.41",
        total: "14.23",
        ll: 1274000,
        tender: { currency: "lbp", amount: 1300000, changeUsd: "0.29", changeLL: 26000 },
    },
    S3: {
        who: "ar",
        what: "cola 6-pack offer + cola x2, whole-sale 10%",
        subtotal: "6.33",
        tax: "0.70",
        total: "7.03",
        ll: 628000,
        tender: { currency: "usd", amount: 10, changeUsd: "2.98", changeLL: 267000 },
    },
    S4: {
        who: "ar",
        what: "held: rice x1, milk x1, picked up after S5",
        subtotal: "6.51",
        tax: "0.00",
        total: "6.51",
        ll: 583000,
        tender: { currency: "usd", amount: 7, changeUsd: "0.49", changeLL: 44000 },
    },
    S5: {
        who: "en",
        what: "cola 6-pack offer x2, chips 3-pack offer, rice x2 less 10%",
        subtotal: "21.07",
        tax: "1.33",
        total: "22.40",
        ll: 2006000,
        tender: { currency: "usd", amount: 25, changeUsd: "2.59", changeLL: 232000 },
    },
    // 10% of the $14.92 pre-tax subtotal is $1.49 after line-share rounding. VAT is $1.33, so the total is
    // $14.76. The line totals before the whole-sale discount are 1,467,000 LL; 10% rounds to 147,000 LL,
    // leaving 1,320,000 LL due.
    S6: {
        who: "en",
        what: "detergent x1, milk x1, whole-sale 10%",
        subtotal: "13.43",
        tax: "1.33",
        total: "14.76",
        ll: 1320000,
        tender: { currency: "lbp", amount: 1500000, changeUsd: "2.01", changeLL: 180000 },
    },
    S7: {
        who: "en",
        what: "linked return of S1: milk x1",
        subtotal: "-1.51",
        tax: "0.00",
        total: "-1.51",
        ll: -135000,
    },
};

// Day totals of the shop pass (S1 to S7).
export const DAY = { count: 7, subtotal: "62.67", tax: "4.88", total: "67.55", ll: 6045000 };

// Stock after each step. Order: R1, R2, R3, RR, S1, S2, S3, S4 held, S5, S4 completed, S6, S7, R4.
export const STOCK_STEPS = [
    ["start", { milk: 0, cola: 0, chips: 0, rice: 0, detergent: 0 }],
    ["R1", { milk: 24 }],
    ["R2", { cola: 48, chips: 30 }],
    ["R3", { rice: 20, detergent: 12 }],
    ["RR", { detergent: 10 }],
    ["S1", { milk: 22, cola: 47 }],
    ["S2", { chips: 29, detergent: 9 }],
    ["S3", { cola: 39 }],
    ["S5", { cola: 27, chips: 26, rice: 18 }],
    ["S4", { rice: 17, milk: 21 }],
    ["S6", { detergent: 8, milk: 20 }],
    ["S7", { milk: 21 }],
    ["R4", { milk: 27 }],
];

// Wholesale price after the deliveries, with "Deliveries update the wholesale price (average)" ticked.
// First delivery: price paid for the line (free units spread). Later: average rounded to 1,000 LL.
export const COST = {
    milk: { afterR1: "1.00", afterR4: "1.02" },
    cola: { afterR2: "0.59", note: "28.14 / 48 = 0.586; 0.58 if rounded through 1,000 LL" },
    chips: { afterR2: "0.34" },
    rice: { afterR3: "3.50" },
    detergent: { afterR3: "7.60", afterRR: "7.52" },
};

export const MERCHANT_TOTALS = {
    "Dairy Co": { total: "24.00", ll: 2148000 },
    "Beverages SARL": { total: "42.56", ll: 3796200 },
    "سوق الجملة Wholesale Market": { total: "160.07", ll: 14326000 },
};
// Shop pass R1+R2+R3+RR: $220.03, VAT $12.49, 19,679,200 LL. With the restaurant delivery R4:
export const RECEIVING_DAY = { total: "226.63", vat: "12.49", ll: 20270200 };
