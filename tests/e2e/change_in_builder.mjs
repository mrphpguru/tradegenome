// "Change in builder" on a saved strategy shows everything the version has (owner 27 Dec 2026: "every data is not filed in of
// previous version"): the owner's natural gas ₹4 call and put (held_rule.json), each step's own fields, then nothing
// changes in the rule by only walking through it. Run: TG_E2E_JOURNEY=change_in_builder … tests/e2e/save_and_backtest.sh
import { chromium } from "playwright-core";
import { existsSync } from "node:fs";
import { execFileSync } from "node:child_process";

const base = process.env.TG_E2E_BASE, shots = process.env.TG_E2E_SHOTS;
const fails = [];
const check = (ok, what) => { console.log((ok ? "ok   " : "FAIL ") + what); if (!ok) fails.push(what); };
const php = (code) => execFileSync("php", ["artisan", "tinker", "--execute", code], { encoding: "utf8" }).trim();
const id = php(`$ir = json_decode(file_get_contents(base_path('tests/e2e/held_rule.json')), true); $d = app(App\\Domain\\PublicLab\\Actions\\SaveBuiltRule::class)($ir); app(App\\Domain\\PublicLab\\Actions\\DecideRuleDraft::class)->approve($d, App\\Models\\User::first()); echo $d->id;`).split("\n").pop();
const chrome = [process.env.DESIGN_CHROME, "/opt/pw-browsers/chromium", "/usr/bin/google-chrome", "/usr/bin/chromium"].find((p) => p && existsSync(p));
const browser = await chromium.launch({ executablePath: chrome, args: ["--no-sandbox"] });
const page = await browser.newPage({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 1 });
page.setDefaultTimeout(9000);
const val = (s) => page.locator(s).first().inputValue();
const seen = async (s, v) => check((await page.locator(s).first().isVisible()) && (await val(s)) === v, `${s} shows ${v}`);
const step = async (n) => { await page.locator("button.tg-rv-edit").nth(n).click(); await page.waitForTimeout(700); };
const shot = async (n) => shots && page.screenshot({ path: `${shots}/change-${n}.png`, fullPage: true });
await page.goto(`${base}/login`);
await page.fill("input[type=email]", "e2e@x.test"); await page.fill("input[type=password]", "password");
await Promise.all([page.waitForNavigation(), page.click("button[type=submit]")]);
const builder = `${base}/admin/system/strategy-builder?draft=${id}`;
await page.goto(`${base}/admin/system/lab-requests?draft=${id}`);
await page.locator('a:has-text("Change")').first().click(); await page.waitForURL(/strategy-builder/);
check((await val("#rv-name")).startsWith("Natural gas mini"), "the name is filled in");
await step(0);
for (const i of [0, 1]) { await seen(`#tk-${i}`, i ? "PE" : "CE"); await seen(`#ts-${i}`, "premium"); await seen(`#tp-${i}`, "4"); }
// Sentinel's answer for these legs on 25 Dec 23:55 (the stored front future, 319.7, is December's; the options are January's)
await page.waitForTimeout(1500);  // its own ask first gets "Sentinel can't be reached"
await page.evaluate(() => { const leg = (kind, strike, entry, iv, n) => ({ n, side: "sell", kind, strike, entry, iv, qty: 500, days: 27, expiry: "2027-01-21", entry_fill: "bid", charges_inr: 25 });
  window.Livewire.dispatch("builder-legs", { legs: { ok: true, at_ms: 1798223100000, up: [leg("CE", 430, 3.35, 0.95, 1), leg("PE", 240, 3.5, 0.85, 2)], future: 319.7, spot: 291.6, spot_from: "forward", atm: 290, atm_iv: 0.788, step: 5, chain_expiry: "2027-01-21", chain_expiry_rule: { rule: "month", n: 0 }, chain: [], chains: [], lot: 250, size_name: "Natural gas mini", lot_words: "250 MMBtu", underlying: "Natural gas", margin: {} } }); });
await page.waitForTimeout(500);
const trade = await page.locator("main").innerText();
check(trade.includes("291.60") && !trade.includes("319.7"), "the future these options settle on, not the front month's");
check(trade.includes("233.15 – 436.85"), "both breakevens"); await shot("trade");
await page.goto(builder); await step(2);
for (const w of [360, 390, 1366]) {
  await page.setViewportSize({ width: w, height: 844 });
  for (const i of [1, 2]) { await seen(`#lg-${i}-stop`, "150"); await seen(`#lg-${i}-target`, "80"); }
  check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `no sideways scroll at ${w}`);
  check(await page.evaluate(() => [...document.querySelectorAll(".tg-st-money .tg-bseg")].every((e) => e.scrollWidth <= e.clientWidth + 1)), `"Count money on" is not cut at ${w}`);
  await shot(`exit-${w}`);
}
await page.setViewportSize({ width: 390, height: 844 });
await seen("#ex-lock", "2000"); await seen("#ex-keep", "1000"); await seen("#ex-days", "2");
await page.locator(".tg-lg-head").first().click(); await page.waitForTimeout(600);
check(!(await page.locator("#lg-1-stop").isVisible()) && (await page.locator("#lg-2-stop").isVisible()), "a tap closes leg 1, leg 2 stays");
await page.goto(builder); await page.locator('button:has-text("The full rule page")').click(); await page.waitForTimeout(700);
await seen("#px-1", "2000"); await seen("#pk-1", "1000"); await shot("full");
await browser.close();
console.log(fails.length ? `${fails.length} failed` : "all ok"); process.exit(fails.length ? 1 : 0);
