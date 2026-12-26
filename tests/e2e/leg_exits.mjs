// "Each leg on its own" (mockup 126) in a browser on MySQL (TG_E2E_JOURNEY=leg_exits tests/e2e/save_and_backtest.sh): the
// owner's example on a NIFTY straddle by tapping, six legs in short rows, MCX, then Save and backtest and the page again.
// TG_E2E_SHOTS=<folder> keeps pictures.
import { chromium } from "playwright-core";
import { existsSync } from "node:fs";
import { execFileSync } from "node:child_process";

const base = process.env.TG_E2E_BASE, shots = process.env.TG_E2E_SHOTS;
const php = (code) => execFileSync("php", ["artisan", "tinker", "--execute", code], { encoding: "utf8" }).trim();
const fails = [];
const check = (ok, what) => { console.log((ok ? "ok   " : "FAIL ") + what); if (!ok) fails.push(what); };
const chrome = [process.env.DESIGN_CHROME, "/opt/pw-browsers/chromium", "/usr/bin/google-chrome", "/usr/bin/chromium"].find((p) => p && existsSync(p));
const browser = await chromium.launch({ executablePath: chrome, args: ["--no-sandbox"] });
const page = await browser.newPage({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 1 });
page.setDefaultTimeout(12000);
const errs = [];
page.on("pageerror", (e) => errs.push(e.message));
const open = new Set();  // Livewire answers after its own call: wait until none has been open for a moment
page.on("request", (r) => r.url().includes("/livewire") && r.method() === "POST" && open.add(r));
for (const e of ["requestfinished", "requestfailed"]) page.on(e, (r) => open.delete(r));
page.on("framenavigated", () => open.clear());
const idle = async () => { for (let calm = 0; calm < 3;) { await page.waitForTimeout(40); calm = open.size > 0 ? 0 : calm + 1; } };
const tap = async (...sels) => { for (const s of sels) { await page.locator(s).first().click(); await idle(); } };
const story = () => page.locator("[data-story]").innerText();
const says = async (t) => page.waitForFunction((x) => document.querySelector("[data-story]")?.innerText.includes(x), t).then(() => true, () => false);
const card = "[data-legs-exit] ";
const look = async (name) => {
  for (const w of [360, 390, 1366]) {
    await page.setViewportSize({ width: w, height: shots ? 2600 : 844 });
    const wide = await page.evaluate(() => [document.documentElement.scrollWidth - innerWidth, ...[...document.querySelectorAll("[data-legs-exit] *")]
      .filter((e) => e.scrollWidth > e.clientWidth + 2 && getComputedStyle(e).overflowX !== "visible" && e.clientWidth > 1).map((e) => e.className + ":" + e.textContent.trim().slice(0, 30))]);
    check(wide.length === 1 && wide[0] <= 0, `${name} at ${w} px: nothing cut, no sideways scroll ${wide.length > 1 ? JSON.stringify(wide) : ""}`);
    if (shots) for (const t of ["light", "dark"]) {
      await page.evaluate((x) => { document.documentElement.dataset.theme = x; document.documentElement.classList.toggle("dark", x === "dark"); }, t);
      await page.waitForTimeout(200);
      await page.locator("[data-legs-exit]").screenshot({ path: `${shots}/${name}-${w}-${t}.png` });
    }
  }
  await page.setViewportSize({ width: 390, height: 844 });
};
const build = async (pack, template) => {
  await page.goto(`${base}/admin/system/strategy-builder`);
  await tap(`button:has-text("${pack}")`, 'button.tg-bpick:has-text("Options")', 'button:has-text("Start building")', `button.tg-bpick:has-text("${template}")`,
    'button:has-text("Next: when to open it")', '.tg-st-tile:has-text("At a time")', 'button:has-text("Next: when to exit")');
};

await page.goto(`${base}/login`);
await page.fill("input[type=email]", "e2e@x.test");
await page.fill("input[type=password]", "password");
await Promise.all([page.waitForNavigation(), page.click("button[type=submit]")]);

await build("NSE", "Short straddle");
await tap(card + 'button:has-text("Different")');
check(await says("Leg 1 (sell call): stop at 50% against it, then the others stay open."), "his example: each leg stops at 50%, the other continues");
check(await page.locator(".tg-lg-warn").first().isVisible(), "the ₹2,000 limit warns that it can close both legs first");
if (shots) await page.locator(".tg-lg-warn").first().screenshot({ path: `${shots}/limit.png` });
await tap(card + 'button[aria-label="Enter it again after a stop"]');
await page.selectOption("#lg-1-how", "new_strike"); await idle();
await page.fill("#lg-1-min", "10"); await page.locator("#lg-1-min").blur(); await idle();
check(await says("enter again after 10 minutes at a new strike"), "enter again after a stop, at a new strike");
await page.selectOption("#lg-1-how", "first_price"); await idle();
await tap(card + 'button:has-text("Leg 2")');
await page.fill("#lg-2-stop", "30"); await page.locator("#lg-2-stop").blur(); await idle();
await tap(card + '.tg-lg:not(.shut) button:has-text("Call to cost")', 'button:has-text("Switch this limit off")');
check(await says("Leg 2 (sell put): stop at 30% against it, then the others move to cost."), "the put has its own number");
check((await page.locator(".tg-lg-warn").count()) === 0 && !(await story()).includes("₹2,000"), "the limit is off and the warning is gone");
await look("straddle");

await tap('button:has-text("Next: your trade")');
await page.fill("#rv-name", "Leg by leg straddle"); await page.locator("#rv-name").blur(); await idle();
await tap('button:has-text("Save and backtest")');
check(await page.waitForFunction(() => document.querySelector("main").innerText.includes("Saved ✓")).then(() => true, () => false), "Save and backtest: saved");
const saved = JSON.parse(php("echo json_encode(App\\Domain\\PublicLab\\Models\\LabRuleDraft::latest('id')->first()->ir['position']);"));
check(saved.legs[0].exit?.again?.how === "first_price" && saved.legs[1].exit?.stop?.value === 30, "both legs' rules are in the saved strategy");
check(php("echo App\\Domain\\Strategy\\Models\\StrategyTestRun::count();") === "1", "one backtest is queued");
await page.goto(`${base}/admin/system/strategy-builder?draft=${php("echo App\\Domain\\PublicLab\\Models\\LabRuleDraft::max('id');")}`); await idle();
check((await page.locator("main").innerText()).length > 200 && errs.length === 0, `the saved strategy opens again (${errs.join("; ")})`);

await build("NSE", "Iron condor");
await tap(card + 'button:has-text("By leg")');
check((await page.locator(card + ".tg-lg:not(.group)").count()) === 4 && (await page.locator(card + ".tg-lg-body").count()) === 0, "four legs are four short rows");
await look("rows");
const sold = page.locator(card + '.tg-lg:not(.group) button:has-text("Sell")').first();
await sold.click(); await idle();
await page.locator(card + ".tg-lg-body input[id$=-stop]").fill("35"); await page.locator(card + ".tg-lg-body input[id$=-stop]").blur(); await idle();
check((await page.locator(card + ".tg-lg-body").count()) === 1 && (await sold.innerText()).includes("its own setting"), "one opens at a time, and says it has its own setting");
await page.locator(card + '.tg-lg:not(.group) button:has-text("Buy")').first().click(); await idle();
await tap(card + '.tg-lg-body button[aria-label^="Stop"]');
check(await page.locator(card + ".tg-lg-warn").isVisible(), "a bought leg with a stop warns that it protects a sold one");
await look("hedge");
await tap(card + 'button:has-text("Keep it open")');
check((await page.locator(card + ".tg-lg-warn").count()) === 0, "Keep it open clears the warning");
await tap(card + 'button:has-text("Same for all")');
check(await says("Each leg: stop at 35%"), "back to the same for all: the sold leg's own number carries over");
await look("all");

await build("MCX", "Short straddle");
await tap(card + 'button:has-text("Different")', card + 'button[aria-label="Enter it again after a stop"]');
check((await page.inputValue("#lg-1-until")) > "20:00", `MCX: the last time for a new entry follows its own hours (${await page.inputValue("#lg-1-until")})`);
check(errs.length === 0, `no page errors ${errs.join("; ")}`);
await browser.close();
if (fails.length) { console.error(`${fails.length} failed`); process.exit(1); }
