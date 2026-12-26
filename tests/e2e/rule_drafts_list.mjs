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
const names = () => page.locator('section[aria-label="Strategies"] li a.block').allInnerTexts();
await page.goto(url);
check(await see("Showing 15 of 20"), "the list opens first, 15 of 20");
check((await names())[0] === "Opening range break", "what needs the owner comes first");
await page.click('button:has-text("Show more")');
check(await see("Showing 20 of 20"), "Show more shows every draft");
await page.selectOption('select[aria-label="Sort"]', "best");
await page.waitForFunction(() => document.querySelector('section[aria-label="Strategies"] li a.block')?.innerText === "EMA 20 cross with MACD");
check(true, "Best result first");
await page.click('button:has-text("Tested")');
check(await see("Showing 14 of 14"), "Tested tab");
await page.fill('input[type=search]', "macd");
check(await see("Showing 3 of 3"), "search");
await page.click('a:has-text("MACD cross")');
check(await see("Result after costs") && await see("+₹8,854"), "a row opens on its own screen with its numbers");
await page.click('a:has-text("All strategies") >> visible=true >> nth=-1');
check(await see("Showing 3 of 3") && (await page.inputValue('input[type=search]')) === "macd", "back to the same list, filters kept");
await page.fill('input[type=search]', "zzz");
await page.click('button:has-text("Clear the search")');
check(await see("of 20") && (await page.inputValue('input[type=search]')) === "", "clear");
await page.selectOption('select[aria-label="Sort"]', "need");
await page.dblclick('button:has-text("Run backtest")');
check(await see("Backtest queued: VWAP return") || await see("has already run"), "Run backtest pressed twice");
check(php("echo App\\Domain\\Strategy\\Models\\StrategyTestRun::where('status','queued')->count();") === "2", "one run queued, not two");
await page.goto(url);
check(await page.locator('li:has-text("VWAP return") >> text=Backtest waiting').count() === 1, "page reopened: the row waits for its backtest");
await page.click('a[aria-label="Review: Opening range break"]');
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
check(await see("Where the video is vague"), "a request opens its draft");

const open = `${url}?draft=${php("echo App\\Domain\\PublicLab\\Models\\LabRuleDraft::where('status','needs_person')->value('id');")}`;
const tested = `${url}?draft=1`;
for (const theme of ["light", "dark"]) for (const width of [360, 400, 1366, 2560, 3840]) {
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
