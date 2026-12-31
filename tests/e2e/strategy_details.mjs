// The strategy's own screen (mockup 125, owner 26 Dec 2026): the rule folded on a phone, the counts open the trades, every
// number under the result, the capital typed and kept. Run: TG_E2E_JOURNEY=strategy_details TG_E2E_STRADDLE=1 … tests/e2e/save_and_backtest.sh
import { chromium } from "playwright-core";
import { existsSync } from "node:fs";
import { execFileSync } from "node:child_process";

const base = process.env.TG_E2E_BASE, shots = process.env.TG_E2E_SHOTS;
const php = (code) => execFileSync("php", ["artisan", "tinker", "--execute", code], { encoding: "utf8" }).trim();
let bad = 0;
const check = (ok, what) => { console.log(ok ? "ok  " : "FAIL", what); if (!ok) bad++; };
php("require base_path('tests/e2e/rule_drafts_seed.php');");
const id = php("echo App\\Domain\\PublicLab\\Models\\LabRuleDraft::where('model','builder')->latest('id')->value('id');");
const chrome = [process.env.DESIGN_CHROME, "/opt/pw-browsers/chromium", "/usr/bin/google-chrome", "/usr/bin/chromium"].find((p) => p && existsSync(p));
const browser = await chromium.launch({ executablePath: chrome, args: ["--no-sandbox"] });
const ctx = await browser.newContext({ viewport: { width: 390, height: 844 } });
const page = await ctx.newPage();
page.setDefaultTimeout(8000);
page.on("pageerror", (e) => check(false, `page error: ${e.message}`));
await page.goto(`${base}/login`);
await page.fill("input[type=email]", "e2e@x.test");
await page.fill("input[type=password]", "password");
await Promise.all([page.waitForNavigation(), page.click("button[type=submit]")]);
const url = `${base}/admin/system/lab-requests?draft=${id}`;
await page.goto(url);
const rule = page.locator("details", { has: page.locator("#draft-h") });
const folded = async () => rule.evaluate((d) => !d.open);
check(await folded(), "phone: the rule is folded");
await page.click("#draft-h");
check(!(await folded()), "one tap opens the rule");
const rows = page.locator("tbody tr:first-child:visible");
const total = 77, won = Number(await page.locator('button[aria-label*="winning trades"]').innerText());
await page.click('button[aria-label="See all 77 trades"]');
await rows.first().waitFor();
check(await rows.count() === total, "the trade count opens every trade");
const first = await page.locator(".tg-legs:visible").first().innerText();
check(/Sold 25,000 call: entry 148\.6, exit [\d.]+, [+−]₹[\d,]+/.test(first) && /From strike: price 25,012\.4, 12\.4 past\. At close 25,061\.75, 61\.75 past/.test(first), `every trade lists its legs: strike, entry, exit, money, distance: ${first}`);
check(await page.locator(".tg-legs:visible").first().evaluate((e) => { const b = e.closest(".overflow-auto"); return b.scrollWidth <= b.clientWidth; }), "phone: the trades fit without scrolling sideways");
if (shots) await page.waitForTimeout(400);
if (shots) await page.screenshot({ path: `${shots}/trades-390.png` });
await page.locator('button[aria-label="Close"]:visible').click();
await rows.first().waitFor({ state: "hidden" });
await page.click('button[aria-label*="losing trades"]');
await rows.first().waitFor();
check(await rows.count() === total - won, "Lost opens only the losing trades");
await page.locator('button[aria-pressed]:visible:has-text("Won ")').click();
await page.waitForFunction((n) => [...document.querySelectorAll("tbody tr:first-child")].filter((r) => r.offsetParent).length === n, won).catch(() => {});
check(await rows.count() === won, "Won in the same window");
await page.keyboard.press("Escape");
await rows.first().waitFor({ state: "hidden" });
await page.fill('input[inputmode="numeric"]', "3,00,000");
const cell = (t) => page.locator(`dl > div:has(dt:text-is("${t}")) dd`);
await page.waitForFunction(() => [...document.querySelectorAll("dt")].find((d) => d.textContent === "Starting capital")?.nextElementSibling.textContent === "₹3,00,000");
check(true, "a typed capital is used");
await page.reload();
check(await cell("Starting capital").innerText() === "₹3,00,000", "page reopened: the capital is kept");
await page.click('button:text-is("Use the margin")');
await page.waitForFunction(() => [...document.querySelectorAll("dt")].find((d) => d.textContent === "Starting capital")?.nextElementSibling.textContent === "₹2,20,840");
check(true, "back to the margin");
// Backtest, Paper, Live: the same table from each one's own trades (owner 31 Dec 2026), pressed twice, reopened
const stage = (t) => page.locator(`ol[aria-label="Stage"] button:text-is("${t}")`), result = (t) => page.locator(`section[aria-label="${t} result"]`), back = await cell("Average per trade").innerText();
await stage("Paper").click(); await result("Paper").waitFor();
check((await result("Paper").innerText()).includes("has not been on paper yet"), "Paper before any paper: says so");
const vid = php("echo App\\Domain\\PublicLab\\Models\\LabRuleDraft::find(" + id + ")->strategy_version_id;");
php(`$t = 1798431000000; $leg = ['side' => 'sell', 'kind' => 'CE', 'strike' => 25250.0, 'qty' => 65, 'entry' => 73.55, 'exit' => 92.35, 'stopped' => 'leg_stop'];
    Illuminate\\Support\\Facades\\File::ensureDirectoryExists(storage_path('bot-sentinel/strategy-paper'));
    file_put_contents(storage_path('bot-sentinel/strategy-paper/v${vid}__nifty.json'), json_encode(['unit' => 'inr', 'since' => '2026-12-27T14:57:38+00:00', 'updated_at' => '2026-12-30T08:46:14+00:00',
        'trades' => array_map(fn ($i, $n) => ['entry_ms' => $t + $i * 86400000, 'conf_ms' => $t + $i * 86400000, 'side' => 'long', 'net_inr' => $n, 'charges_inr' => 161.4, 'position_exit' => $n > 0 ? 'time' : 'leg_stops', 'legs' => [$leg]], [0, 1, 2], [-2143.04, -1701.96, 1908.02]),
        'open' => [['conf_ms' => $t + 3 * 86400000, 'entry_ms' => $t + 3 * 86400000, 'side' => 'long', 'at_ms' => $t + 4 * 86400000, 'net_inr' => 1068.76, 'legs' => [$leg]]]]));`);
await stage("Backtest").click(); await result("Backtest").waitFor(); await stage("Paper").click(); await result("Paper").waitFor();
await page.waitForFunction(() => [...document.querySelectorAll("dt")].some((d) => d.textContent === "On paper"));
const paper = await result("Paper").innerText();
check(paper.includes("−₹1,937") && paper.includes("33%") && paper.includes("3 of 30 trades") && /Open now, day 2:?\s*\+₹1,069/.test(paper) && await cell("Starting capital").innerText() === "₹2,20,840", "Paper: its own result, on the backtest's capital, the open trade beside it");
check(await cell("Average per trade").innerText() === "−₹646" && await cell("Lost").innerText() === "2", "Paper: every number is the paper trades'");
await page.click('button[aria-label*="losing trades"]'); await rows.first().waitFor();
check(await rows.count() === 2 && (await page.locator("h3:visible").first().innerText()).includes("on paper"), "Lost opens the two paper losers"); await page.keyboard.press("Escape"); await rows.first().waitFor({ state: "hidden" });
check(page.url().includes("stage=paper"), "the address keeps Paper"); await page.reload();
check(await result("Paper").isVisible(), "reopened: still Paper"); if (shots) await page.screenshot({ path: `${shots}/stage-paper-390.png`, fullPage: true });
await stage("Live").click(); await result("Live").waitFor();
check((await result("Live").innerText()).includes("No live trade yet"), "Live before any live trade: says so"); if (shots) await page.screenshot({ path: `${shots}/stage-live-390.png` });
await stage("Backtest").click(); await result("Backtest").waitFor(); await page.waitForFunction((v) => [...document.querySelectorAll("dt")].find((d) => d.textContent === "Average per trade")?.nextElementSibling.textContent === v, back);
check(true, "back to the backtest's own numbers");
for (const theme of ["light", "dark"]) for (const width of [360, 768, 1024, 1366]) { await page.evaluate((t) => localStorage.setItem("tg.theme", t), theme); await ctx.addCookies([{ name: "tg_theme", value: theme, url: base }]); await page.setViewportSize({ width, height: 800 }); await page.goto(url + "&stage=paper");
  check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `Paper at ${width} ${theme}: nothing sideways`); if (shots) await page.screenshot({ path: `${shots}/stage-paper-${width}-${theme}.png` }); }
// the On paper list: paper beside the backtest, both trade counts open their trades, the open trade opens its Story
php(`app(App\\Domain\\Strategy\\Actions\\ChangeStrategyStage::class)(App\\Domain\\Strategy\\Models\\StrategyVersion::find(${vid}), 'nifty', App\\Domain\\Strategy\\Enums\\StrategyStage::Paper, App\\Models\\User::first());`);
for (const theme of ["dark", "light"]) for (const width of [1366, 1024, 768, 360]) { await page.evaluate((t) => localStorage.setItem("tg.theme", t), theme); await ctx.addCookies([{ name: "tg_theme", value: theme, url: base }]); await page.setViewportSize({ width, height: 800 }); await page.goto(`${base}/admin/system/lab-requests?status=paper`);
  check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth && [...document.querySelectorAll("li table td")].every((d) => d.scrollWidth <= d.clientWidth + 1 && (() => { const g = document.createRange(); g.selectNodeContents(d); const p = d.previousElementSibling, t = g.getBoundingClientRect(); if (!t.width || !p) return true; g.selectNodeContents(p); return t.left - g.getBoundingClientRect().right >= 6; })())), `On paper list at ${width} ${theme}: every number fits`); if (shots) await page.screenshot({ path: `${shots}/onpaper-${width}-${theme}.png`, fullPage: true }); }
const li = page.locator("li", { hasText: "NIFTY short straddle at 09:20" });
check(/Average a trade\s+−₹646\s+−₹\d+/.test(await li.innerText()), `paper beside the backtest: ${(await li.innerText()).match(/Average a trade.*/)?.[0]}`);
const trow = page.locator('[x-data*="focusables"] tbody tr:first-child:visible');
for (let k = 0; k < 2; k++) { await li.locator('button[aria-label="See the 3 paper trades"]').click(); await trow.first().waitFor(); check(await trow.count() === 3, "the paper count opens its 3 trades"); await page.keyboard.press("Escape"); await trow.first().waitFor({ state: "hidden" }); }
await li.locator('button[aria-label="See the 77 backtest trades"]').click(); await trow.first().waitFor(); check(await trow.count() === 77, "the backtest count opens its 77"); await page.keyboard.press("Escape"); await trow.first().waitFor({ state: "hidden" });
await li.locator('a:has-text("1 trade open now")').click(); await page.waitForURL(/\/story\//); check(true, "the open trade opens its Story");
await page.setViewportSize({ width: 390, height: 844 }); await page.goto(url);
for (const theme of ["light", "dark"]) for (const width of [360, 390, 768, 1024, 1366, 2560, 3840]) {
  await ctx.addCookies([{ name: "tg_theme", value: theme, url: base }]);
  await page.evaluate((t) => localStorage.setItem("tg.theme", t), theme);
  await page.setViewportSize({ width, height: width < 500 ? 844 : 900 });
  await page.goto(url);
  const over = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
  if (over > 0) check(false, `${width} ${theme}: sideways scroll ${over}px`);
  if (width >= 1366 && await folded()) check(false, `${width}: the rule should be open`);
  if (shots) await page.screenshot({ path: `${shots}/details-${width}-${theme}.png`, fullPage: true });
}
check(true, "360 to 3840 px, light and dark");
await browser.close();
console.log(bad ? `${bad} FAILED` : "all checks passed");
process.exit(bad ? 1 : 0);
