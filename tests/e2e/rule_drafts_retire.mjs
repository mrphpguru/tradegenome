// Archive, restore and delete on the rule drafts list (mockup 124) pressed the way the owner does, on MySQL:
//   TG_E2E_JOURNEY=rule_drafts_retire TG_E2E_DB=tg_test … tests/e2e/save_and_backtest.sh     (TG_E2E_SHOTS=<dir> keeps pictures)
import { chromium } from "playwright-core";
import { existsSync } from "node:fs";
import { execFileSync } from "node:child_process";

const base = process.env.TG_E2E_BASE, shots = process.env.TG_E2E_SHOTS;
const php = (code) => execFileSync("php", ["artisan", "tinker", "--execute", code], { encoding: "utf8" }).trim();
const fails = [];
const check = (ok, what) => { console.log((ok ? "ok   " : "FAIL ") + what); if (!ok) fails.push(what); };
check(php("require base_path('tests/e2e/rule_drafts_seed.php');") === "20", "20 drafts seeded");
const version = "App\\Domain\\Strategy\\Models\\StrategyVersion::whereHas('strategy', fn ($q) => $q->where('name', 'Order block bounce'))->value('id')";
php(`DB::table('strategy_executions')->insert(['user_id' => 1, 'strategy_version_id' => ${version}, 'symbol' => 'XAUUSDT', 'market' => 'crypto', 'direction' => 'long', 'status' => 'closed', 'planned_at' => now(), 'realized_pnl' => 250]);`);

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
const dots = (name) => page.click(`button[aria-label="Archive or delete ${name}"]`);
const item = (t) => page.click(`[role=menuitem]:text-is("${t}")`);
const answer = (t) => page.click(`dialog button:text-is("${t}")`);
const shot = async (n) => { if (shots) await page.screenshot({ path: `${shots}/${n}.png` }); };
const find = (t) => page.fill("input[type=search]", t);

await page.goto(`${url}?q=%234+macd`);
await dots("MACD cross");
await shot("menu-1366-light");
await page.keyboard.press("Escape");
check(await page.locator("[popover]:popover-open").count() === 0, "Escape closes the menu");
await dots("MACD cross");
await item("Archive");
check(await see("Archived.") && await see("Nothing matches."), "Archive in one tap: gone from the list");
await page.click('button:text-is("Undo")');
check(await see("Restored.") && await see("Showing 1 of 1"), "Undo brings it back");
await dots("MACD cross");
await item("Archive");
await see("Nothing matches.");
await page.reload();
await page.click('button[aria-label="Filter and sort"]');
await page.click('button[aria-pressed]:has-text("Archived")');
check(await see("Showing 1 of 1"), "page reopened: it is under Archived");
await page.click('button[aria-label="Restore: MACD cross"]');
check(await see("Nothing matches."), "Restore from the Archived tab");

await page.goto(`${url}?q=silver`);
await dots("Silver on paper");
await item("Archive");
check(await see("Archive “Silver on paper”?") && await see("Paper trading stops"), "a strategy on paper is asked about first");
await answer("Cancel");
await page.waitForSelector("dialog", { state: "detached" });
await dots("Silver on paper");
await item("Archive");
await page.waitForSelector("dialog[open]");
await page.keyboard.press("Escape");
await page.waitForSelector("dialog", { state: "detached" });
check(await see("On paper, 0 of 30 trades"), "Cancel and Escape change nothing");
await dots("Silver on paper");
await item("Delete…");
await see("Gone for good");
await shot("delete-1366-light");
await answer("Archive instead");
check(await see("Archived. Paper trading stopped."), "Archive instead of delete");
check(php("Artisan::call('strategy:stages'); echo trim(Artisan::output());") === "[]", "Sentinel is told: nothing on paper");

await page.goto(`${url}?q=order+block`);
await page.click('a:has-text("Order block bounce")');
await see("Backtest, after costs");
await dots("this strategy");
await item("Delete…");
check(await see("Your real trades stay") && await see("1 trade in your journal"), "delete from its own screen says the real trade stays");
await page.dblclick('dialog button:text-is("Delete")');
check(await see("Deleted.") || await see("already deleted"), "Delete pressed twice");
await page.goto(url);
check(await see("of 18") || (console.log((await page.locator("main").innerText()).slice(-400)), false), "page reopened: 18 left in the list");
check(php(`echo DB::table('strategy_executions')->count().DB::table('strategy_executions')->join('strategy_versions', 'strategy_versions.id', 'strategy_version_id')->join('strategies', 'strategies.id', 'strategy_id')->value('name');`) === "1Order block bounce", "the real trade and its strategy name are still there");
await page.click('details summary:has-text("need")');
await dots("Two answers missing");
await item("Delete…");
await answer("Delete");
check(await see("of 17"), "a draft that was never approved is deleted too");
check(php("echo App\\Domain\\PublicLab\\Models\\LabRuleDraftDeletion::count();") === "2", "one line kept for each");

for (const theme of ["light", "dark"]) for (const width of [360, 400, 1366, 2560]) {
  await ctx.addCookies([{ name: "tg_theme", value: theme, url: base }]);
  await page.evaluate((t) => localStorage.setItem("tg.theme", t), theme);
  await page.setViewportSize({ width, height: width < 500 ? 780 : 900 });
  await page.goto(url);
  const over = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
  if (over > 0) check(false, `list ${width} ${theme}: sideways scroll ${over}px`);
  await shot(`list-${width}-${theme}`);
  if (width < 900) continue; // a narrow list has Select, and the strategy's own screen has the menu
  await page.locator('button[aria-label^="Archive or delete"]').nth(3).click();
  const m = await page.locator("[popover]").boundingBox();
  check(m && m.x >= 0 && m.x + m.width <= width && m.y >= 0, `menu inside the screen at ${width} ${theme}`);
  await shot(`menu-${width}-${theme}`);
  await item("Delete…");
  await page.waitForSelector("dialog[open]");
  await shot(`delete-${width}-${theme}`);
  await answer("Cancel");
  await page.waitForSelector("dialog", { state: "detached" });
}
check(errs.length === 0, `no page errors ${errs.join(" | ")}`);
await browser.close();
if (fails.length) { console.error(`${fails.length} failed`); process.exit(1); }
