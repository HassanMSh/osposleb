import { after, before, test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { launch } from "./lib/shop.mjs";
import { ACTIONS, READERS, parseAcceptedColours } from "./lib/actions.mjs";

let browser; let page;
before(async () => { browser = await launch(); page = await browser.newPage({ viewport: { width: 800, height: 600 } }); });
after(async () => { await browser?.close(); });
const faint = async (html) => { await page.setContent(html); return READERS.faint({ page }); };

test("accepted colours match only the listed place, theme and text", async () => {
    // WCAG: #b4bcc2 has relative luminance ≈ .497, so white gives 1.05 / (.497 + .05) = 1.92:1; #c0c7cc has L≈.564, giving 1.71:1. White on #95a5a6 (L≈.360) gives 1.05 / (.360 + .05) = 2.56:1.
    const amount = '<div class="shop-till-layout"><div id="cart_contents"><small class="text-muted" style="color:#b4bcc2;background:#fff">$1.33</small></div></div>';
    assert.equal(await faint(amount), "ok");
    for (const theme of ["dark", "tech", "earthy"]) { await page.setContent(`<html data-ospos-theme="${theme}">${amount}</html>`); assert.match(await READERS.faint({ page }), /too faint/); }
    assert.match(await faint('<small class="text-muted" style="color:#b4bcc2;background:#fff">$1.33</small>'), /too faint/);
    assert.match(await faint('<div class="shop-till-layout"><div id="cart_contents"><small class="text-muted" style="color:#b4bcc2;background:#fff">Out of stock</small></div></div>'), /too faint/);
    assert.equal(await faint(amount.replace("#b4bcc2", "#c0c7cc")), "too faint (1.71, accepted at 1.92): $1.33");
    // Half see-through: the text becomes #dadee1 on white (L≈.723), so 1.05 / (.723 + .05) = 1.36:1. The same when a box around it is half see-through.
    assert.match(await faint(amount.replace("color:", "opacity:.5;color:")), /too faint \(1\.3\d, accepted at 1\.92\)/); assert.match(await faint(`<div style="opacity:.5">${amount}</div>`), /too faint \(1\.3\d, accepted at 1\.92\)/);
    // The same markup outside the shop till: Receivings and the restaurant till.
    assert.equal(await faint('<table id="cart_contents"><tr><td><small class="text-muted" style="color:#b4bcc2;background:#fff">$1.33</small></td></tr></table>'), "too faint (1.9): $1.33");
});

test("a pale e-mail link is accepted on the Employees page only", async () => {
    // #18bc9c has L≈.386 and #f9f9f9 L≈.947: .997 / .436 = 2.29:1.
    const list = (page) => `<div id="title_bar"><button data-href="${page}/view">New</button></div><table id="table"><tr><td style="background:#f9f9f9"><a href="mailto:a@b.co" style="color:#18bc9c">a@b.co</a></td></tr></table>`;
    assert.equal(await faint(list("employees")), "ok"); assert.equal(await faint(list("suppliers")), "too faint (2.3): a@b.co");
});

test("an accepted word does not accept another button or hide repeated pale text", async () => {
    const cancel = '<button id="remove_line_cancel" style="color:#fff;background:#95a5a6">Cancel</button>';
    // White on #aab7b8 (L≈.459) gives 1.05 / .509 = 2.06:1, so the message shows which of the two was caught.
    const newButton = '<button style="color:#fff;background:#aab7b8">Cancel</button>';
    assert.equal(await faint(cancel + newButton), "too faint (2.1): Cancel"); assert.equal(await faint(cancel), "ok");
    assert.match(await faint('<span style="color:#000;background:#fff">Same words</span><span style="color:#b4bcc2;background:#fff">Same words</span>'), /too faint/);
});

test("receipt text is never accepted by the cart rule", async () => {
    assert.match(await faint('<div id="receipt_wrapper"><small class="text-muted" style="color:#b4bcc2;background:#fff">$1.33</small></div>'), /too faint/);
});

test("accepted colour file is complete and broken rows name their line", () => {
    const source = readFileSync(new URL("./accepted-colours.tsv", import.meta.url), "utf8"); const rows = parseAcceptedColours(source);
    assert.equal(rows.length, 22);
    assert.ok(rows.every((row) => row.theme && row.selector && row.value && row.source === "owner 2027-01-01, #517: change nothing"));
    assert.equal(new Set(rows.map((row) => `${row.theme}\t${row.selector}\t${row.value}`)).size, rows.length);
    assert.throws(() => parseAcceptedColours("# columns\ndefault\t#cart\t$1.33\t1.92"), /accepted-colours\.tsv:2: expected five columns/);
    assert.throws(() => parseAcceptedColours("default\t#cart\t/(/\t1.92\towner"), /:1: the expression cannot be read/); assert.throws(() => parseAcceptedColours("blue\t#cart\tx\t1.92\towner"), /:1: unknown theme/); assert.throws(() => parseAcceptedColours("default\t#cart\tx\t1.9\towner"), /:1: contrast/);
});

test("layout keeps skipping repeated wording", async () => {
    await page.setContent('<span>Repeated</span><span style="position:absolute;left:-30px">Repeated</span>');
    assert.equal(await READERS.layout({ page }), "ok");
});

test("faint reads color-mix sRGB channels on the 0 to 1 scale", async () => {
    assert.equal(await faint('<span style="color:#2c3e50;background:color-mix(in srgb,#f0ad4e 18%,#fff)">dark</span>'), "ok");
    assert.match(await faint('<span style="color:#ddd;background:color-mix(in srgb,#f0ad4e 18%,#fff)">pale</span>'), /too faint/);
    // By hand, the mix is about #fff3e0 (L≈.89), #eee has L≈.85, so contrast is about 1.05:1 and fails 3:1. Reading .99/.93/.83 as bytes makes the background L≈.003 and contrast about 16:1, which falsely clears it.
    assert.match(await faint('<span style="color:#eee;background:color-mix(in srgb,#f0ad4e 18%,#fff)">reverse</span>'), /too faint/);
});

test("faint mixes a half transparent background with the colour behind it", async () => {
    assert.match(await faint('<div style="background:#000"><span style="color:#777;background:color-mix(in srgb,#f0ad4e 9%,#fff 41%)">half</span></div>'), /too faint/);
});

test("faint fades a see-through box with its text", async () => {
    // White on black at 40 % over white: the box becomes #999 (L = .319), so 1.05 / .369 = 2.85:1. At 60 % it becomes #666 (L = .133): 1.05 / .183 = 5.74:1.
    const box = (opacity, colour = "#fff") => `<div style="background:#fff"><div style="background:#000;opacity:${opacity}"><span style="color:${colour}">box</span></div></div>`;
    assert.equal(await faint(box(0.4)), "too faint (2.8): box"); assert.equal(await faint(box(0.6)), "ok");
    assert.equal(await faint(box(0)), "ok"); assert.equal(await faint(box(0, "oklch(20% 0 0)")), "ok");
});

test("faint reports an unsupported colour instead of guessing", async () => {
    assert.match(await faint('<span style="color:oklch(20% 0 0);background:#fff">unknown</span>'), /colour not read \(oklch/);
    assert.match(await faint('<span style="color:oklch(95% 0 0);background:linear-gradient(#fff,#fff)">on a picture</span>'), /colour not read \(oklch/);
    assert.match(await faint('<span style="color:#000;background:oklch(95% 0 0)">background</span>'), /colour not read \(oklch/);
    assert.equal(await faint('<button disabled style="color:#000;background:oklch(95% 0 0)">off</button>'), "ok");
});

test("faint treats parts outside 0 to 1 as the screen does", async () => {
    // Shown as black (L = 0). #222 has L = .016, so (.016 + .05) / .05 = 1.3.
    assert.equal(await faint('<span style="color:#222;background:color(srgb -0.5 -0.5 -0.5)">dark on black</span>'), "too faint (1.3): dark on black");
});

test("faint counts results before truncating its list", async () => {
    const fifteen = Array.from({ length: 15 }, (_, i) => `<span style="color:#ddd;background:#fff">faint${i}</span>`).join("");
    const twelve = Array.from({ length: 12 }, (_, i) => `<span style="color:#ddd;background:#fff">faint${i}</span>`).join("");
    const many = await faint(fifteen); assert.match(many, /^15 found, the first 12: /); assert.equal(many.split(" | ").length, 12);
    const few = await faint(twelve); assert.doesNotMatch(few, /^12 found/); assert.equal(few.split(" | ").length, 12);
});

test("size waits for a delayed redraw and returns after its three second limit", async () => {
    await page.setContent('<div id="out">start</div>'); await page.evaluate(() => addEventListener("resize", () => setTimeout(() => { document.querySelector("#out").textContent = "redrawn"; }, 150), { once: true })); await page.waitForLoadState("networkidle"); await page.waitForTimeout(600);
    const quick = Date.now(); await ACTIONS.size({ page }, 700, 500); assert.ok(Date.now() - quick < 2500, "waits longer than the page needs"); assert.equal(await page.locator("#out").innerText(), "redrawn");
    await page.setContent('<div id="out">start</div>'); await page.evaluate(() => { const out = document.querySelector("#out"); setInterval(() => { out.textContent = String(Date.now()); }, 100); });
    const start = Date.now(); await ACTIONS.size({ page }, 710, 510); assert.ok(Date.now() - start >= 2900 && Date.now() - start < 4000);
});

test("tryPassword waits for the page that answers and not for a change of the address", async () => {
    const form = (script = "") => `<form method="post" action="/login"><input name="username"><input name="password"><button>Sign in</button></form><script>${script}</script>`; let login = form(); let answered = false;
    await page.route("**/login*", async (route) => { const post = route.request().method() === "POST"; if (post) await new Promise((resolve) => setTimeout(resolve, 1200)); await route.fulfill({ status: 200, contentType: "text/html", body: post ? "<body>answer</body>" : login }); answered = post; });
    const c = { page, shop: { base: "http://qa.test" } }; const shown = () => page.locator("body").innerText();
    await ACTIONS.tryPassword(c, "person", "secret"); assert.ok(answered, "returned before the answer"); assert.equal(await shown(), "answer");
    login = form('document.forms[0].addEventListener("submit", () => { location.hash = "pending"; })'); await ACTIONS.tryPassword(c, "person", "secret"); assert.ok(answered, "returned before the answer"); assert.equal(await shown(), "answer");
    login = form('document.forms[0].addEventListener("submit", (e) => e.preventDefault())'); await ACTIONS.tryPassword(c, "person", "secret", 300); assert.match(await shown(), /Sign in/);
    await page.unroute("**/login*");
});

test("shotParts covers a tall dialog and ends at the bottom", async () => {
    await page.setContent('<div class="modal show"><div class="modal-body" style="height:200px;overflow:auto"><div style="height:600px">full content</div></div></div>');
    const positions = []; const c = { page, shoot: async (name) => positions.push([name, await page.locator(".modal-body").evaluate((e) => e.scrollTop)]) };
    await ACTIONS.shotParts(c, "dialog");
    assert.deepEqual(positions.map((p) => p[0]), ["dialog-1", "dialog-2", "dialog-3", "dialog-4"]);
    assert.deepEqual(positions.map((p) => p[1]), [0, 140, 280, 400]); assert.equal(positions.at(-1)[1] + 200, 600);
    await page.setContent("<p>closed</p>"); await assert.rejects(ACTIONS.shotParts(c, "dialog"), /no open dialog/);
    await page.setContent('<div class="modal show"><div class="modal-body" style="height:200px;overflow:clip"><div style="height:600px">hidden end</div></div></div>'); await assert.rejects(ACTIONS.shotParts(c, "dialog"), /cannot be scrolled/);
    await page.setContent('<div class="modal show" style="position:fixed;top:0;height:400px;overflow:auto"><div class="modal-body"><div style="height:680px">long</div></div></div>'); await assert.rejects(ACTIONS.shotParts(c, "dialog"), /below the screen/);
});
