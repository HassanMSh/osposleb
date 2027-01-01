import { after, before, test } from "node:test";
import assert from "node:assert/strict";
import { launch } from "./lib/shop.mjs";
import { ACTIONS, READERS } from "./lib/actions.mjs";

let browser; let page;
before(async () => { browser = await launch(); page = await browser.newPage({ viewport: { width: 800, height: 600 } }); });
after(async () => { await browser?.close(); });
const faint = async (html) => { await page.setContent(html); return READERS.faint({ page }); };

test("faint reads color-mix sRGB channels on the 0 to 1 scale", async () => {
    assert.equal(await faint('<span style="color:#2c3e50;background:color-mix(in srgb,#f0ad4e 18%,#fff)">dark</span>'), "ok");
    assert.match(await faint('<span style="color:#ddd;background:color-mix(in srgb,#f0ad4e 18%,#fff)">pale</span>'), /too faint/);
    // By hand, the mix is about #fff3e0 (L≈.89), #eee has L≈.85, so contrast is about 1.05:1 and fails 3:1. Reading .99/.93/.83 as bytes makes the background L≈.003 and contrast about 16:1, which falsely clears it.
    assert.match(await faint('<span style="color:#eee;background:color-mix(in srgb,#f0ad4e 18%,#fff)">reverse</span>'), /too faint/);
});

test("faint mixes a half transparent background with the colour behind it", async () => {
    assert.match(await faint('<div style="background:#000"><span style="color:#777;background:color-mix(in srgb,#f0ad4e 9%,#fff 41%)">half</span></div>'), /too faint/);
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
