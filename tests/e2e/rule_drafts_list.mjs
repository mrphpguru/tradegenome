// Ideas and rule drafts (mockup 123) pressed the way the owner does, on MySQL:
//   TG_E2E_JOURNEY=rule_drafts_list TG_E2E_DB=tg_test … tests/e2e/save_and_backtest.sh     (TG_E2E_SHOTS=<dir> keeps pictures)
import { chromium } from "playwright-core";
import { existsSync } from "node:fs";
import { execFileSync } from "node:child_process";

const base = process.env.TG_E2E_BASE, shots = process.env.TG_E2E_SHOTS;
const php = (code) => execFileSync("php", ["artisan", "tinker", "--execute", code], { encoding: "utf8" }).trim();
const fails = [];
const check = (ok, what) => { console.log((ok ? "ok   " : "FAIL ") + what); if (!ok) fails.push(what); };
check(php("require base_path('tests/e2e/rule_drafts_seed.php');") === "20", "20 drafts seeded, one or more in every state");

const chrome = [process.env.DESIGN_CHROME, "/opt/pw-browsers/chromium", "/usr/bin/google-chrome", "/usr/bin/chromium"].find((p) => p && existsSync(p));
const browser = await chromium.launch({ executablePath: chrome, args: ["--no-sandbox"] });
const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } });
const page = await ctx.newPage();
page.setDefaultTimeout(12000);
const errs = [];
page.on("pageerror", (e) => errs.push(e.message));
await page.goto(`${base}/login`);
await page.fill("input[type=email]", "e2e@x.test");
await page.fill("input[type=password]", "password");
await Promise.all([page.waitForNavigation(), page.click("button[type=submit]")]);

const url = `${base}/admin/system/lab-requests`;
const see = (t) => page.getByText(t, { exact: false }).locator("visible=true").first().waitFor().then(() => true, () => false);
const names = () => page.locator('section[aria-label="Strategies"] li a').allInnerTexts();
await page.goto(url);
check(await see("need you") && await page.locator("details[wire\\:key=needs]:not([open])").count() === 1, "the latest work comes first, what needs the owner is folded with its count");
await page.click('button[aria-label="Filter and sort"]');
await page.selectOption('#draft-filter label:has-text("Order") select', "need");
check(await see("Showing 15 of 20"), "15 of 20");
check((await names())[0] === "Opening range break", "Needs you first");
await page.click('button:has-text("Show more")');
check(await see("Showing 20 of 20"), "Show more shows every draft");
await page.selectOption('#draft-filter label:has-text("Order") select', "best");
await page.waitForFunction(() => document.querySelector('section[aria-label="Strategies"] li a')?.innerText === "EMA 20 cross with MACD");
check(true, "Best result first");
await page.click('button[aria-pressed]:has-text("Tested")');
check(await see("Showing 14 of 14"), "Tested tab");
await page.fill('input[type=search]', "macd");
check(await see("Showing 3 of 3"), "search");
await page.click('a:has-text("MACD cross")');
check(await see("Backtest, after costs") && await see("+₹8,854"), "a row opens on its own screen with its numbers");
await page.click('a:has-text("← Ideas and rule drafts")');
check(await see("Showing 3 of 3") && (await page.inputValue('input[type=search]')) === "macd", "back to the same list, filters kept");
await page.fill('input[type=search]', "zzz");
await page.click('button:has-text("Clear the search")');
check(await see("of 20") && (await page.inputValue('input[type=search]')) === "", "clear");
await page.click('button[aria-label="Filter and sort"]');
await page.selectOption('#draft-filter label:has-text("Order") select', "need");
await page.dblclick('button:has-text("Run backtest")');
check(await see("Backtest queued: VWAP return"), "Run backtest pressed twice");
check(php("echo App\\Domain\\Strategy\\Models\\StrategyTestRun::where('status','queued')->count();") === "2", "one run queued, not two");
await page.goto(url);
check(await page.locator('li:has-text("VWAP return") >> text=Backtest waiting').locator('visible=true').count() === 1, "page reopened: the row waits for its backtest");
await page.click('details summary:has-text("need you")');
await page.click('a:has-text("Opening range break")');
await page.click('button[aria-pressed]:has-text("1.5")');
await page.waitForSelector('button[aria-pressed=true]:has-text("1.5")');
await page.click('button:has-text("✓ Approve")');
check(await see("approved. Test it now below"), "approve on the draft's screen");
await page.goBack();
await page.goto(url);
await page.click('[role=tab]:has-text("Video requests")');
await page.click('button:has-text("Change status")');
await page.click('button:has-text("Being tested")');
check(await see("Request #1: Being tested."), "a request's status changes");
await page.click('a:has-text("Open the draft")');
check(await see("Watch the video"), "a request opens its draft");

await page.setViewportSize({ width: 390, height: 860 });
await page.goto(url);
await page.click('button:text-is("Select")');
for (const n of ["Fibonacci pullback", "Night test in R"]) await page.click(`[role=checkbox][aria-label="Select ${n}"]`);
if (shots) await page.screenshot({ path: `${shots}/select-390.png` });
await page.click('button:text-is("Archive")');
check(await see("Archived 2.") && await page.locator('[role=checkbox]:visible').count() === 0, "Select on a phone: two archived at once, back to the plain list");
await page.click('button:text-is("Select")');
await page.click('[role=checkbox][aria-label="Select VWAP return"]');
await page.click('button:has-text("Delete…"):visible');
check(await see("Delete 1 strategy?"), "deleting several is asked about first");
if (shots) await page.screenshot({ path: `${shots}/delete-many-390.png` });
await page.dblclick('dialog button:text-is("Delete 1")');
check(await see("Deleted 1."), "Delete pressed twice");
await page.reload();
check(await see("of 17") && await page.locator('main a:has-text("VWAP return")').count() === 0, "page reopened: 17 left");

const open = `${url}?draft=${php("echo App\\Domain\\PublicLab\\Models\\LabRuleDraft::where('status','needs_person')->value('id');")}`;
const tested = `${url}?draft=1`;
for (const theme of ["light", "dark"]) for (const width of [360, 400, 768, 1024, 1366, 2560, 3840]) {
  await ctx.addCookies([{ name: "tg_theme", value: theme, url: base }]);
  await page.evaluate((t) => localStorage.setItem("tg.theme", t), theme);
  await page.setViewportSize({ width, height: width < 500 ? 860 : 900 });
  for (const [name, to] of [["list", url], ["requests", `${url}?view=requests`], ["open", open], ["tested", tested]]) {
    await page.goto(to);
    const over = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
    if (over > 0) check(false, `${name} ${width} ${theme}: sideways scroll ${over}px`);
    if (shots) await page.screenshot({ path: `${shots}/${name}-${width}-${theme}.png` });
  }
}
check(true, "pages opened at 360 to 3840 px, light and dark");
check(errs.length === 0, `no page errors ${errs.join(" | ")}`);
await browser.close();
if (fails.length) { console.error(`${fails.length} failed`); process.exit(1); }
