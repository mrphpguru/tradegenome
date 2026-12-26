// Step 5 in a browser (tests/e2e/save_and_backtest.sh starts the app on MySQL): build the NIFTY 09:20 straddle, press
// Save and backtest twice, open the page again, then play the T40 runner (strategy:test-runs start / finish) and see
// the result. Draft and run counts come from the app itself (artisan tinker on the same database).
import { chromium } from "playwright-core";
import { existsSync } from "node:fs";
import { execFileSync } from "node:child_process";
import { writeFileSync } from "node:fs";

const base = process.env.TG_E2E_BASE, tmp = process.env.TG_E2E_TMP;
const php = (code) => execFileSync("php", ["artisan", "tinker", "--execute", code], { encoding: "utf8" }).trim();
const count = () => php("echo App\\Domain\\PublicLab\\Models\\LabRuleDraft::count().','.App\\Domain\\Strategy\\Models\\StrategyTestRun::count();");
const fails = [];
const check = (ok, what) => { console.log((ok ? "ok   " : "FAIL ") + what); if (!ok) fails.push(what); };

const chrome = [process.env.DESIGN_CHROME, "/opt/pw-browsers/chromium", "/usr/bin/google-chrome", "/usr/bin/chromium"].find((p) => p && existsSync(p));
const browser = await chromium.launch({ executablePath: chrome, args: ["--no-sandbox"] });
const page = await browser.newPage({ viewport: { width: 1366, height: 900 } });
page.setDefaultTimeout(12000);
const errs = [];
page.on("pageerror", (e) => errs.push(e.message));
await page.goto(`${base}/login`);
await page.fill("input[type=email]", "e2e@x.test");
await page.fill("input[type=password]", "password");
await Promise.all([page.waitForNavigation(), page.click("button[type=submit]")]);

async function build() {
  await page.goto(`${base}/admin/system/strategy-builder`);
  for (const sel of ['button:has-text("NSE")', 'button.tg-bpick:has-text("Options")', 'button:has-text("Start building")',
    'button.tg-bpick:has-text("Short straddle")', 'button:has-text("Next: when to open it")', '.tg-st-tile:has-text("At a time")',
    'button:has-text("Next: when to exit")', 'button:has-text("Next: your trade")']) {
    await page.click(sel);
    await page.waitForLoadState("networkidle");
  }
  await page.fill("#rv-name", "NIFTY 09:20 straddle");
  await page.locator("#rv-name").blur();
  await page.waitForLoadState("networkidle");
}

// waits (up to 12 s; case-blind, headings are upper-cased by CSS) until every phrase is on the page: Livewire answers after the network call, so a plain read races it
const sees = async (...words) => page.waitForFunction((w) => w.every((x) => (document.querySelector("main")?.innerText || "").toLowerCase().includes(x.toLowerCase())), words, { timeout: 12000 }).then(() => true, () => false);
await build();
check(await sees("Every part is ready."), "the rule is ready on Step 5");
await page.click('button:has-text("Save and backtest")');
await page.waitForLoadState("networkidle");
check(await sees("Saved ✓ Waiting for the T40", "It starts within a minute or two."), "after the click: saved, and the waiting screen");
check(count() === "1,1", `one draft and one test run after the first click (${count()})`);
await build();  // the page opened again: the same rule must be found, never saved twice
check(await sees("Saved ✓"), "opened again: the page knows it is saved");
const again = page.locator('button:has-text("Save and backtest")');
if (await again.count()) { await again.click(); await page.waitForLoadState("networkidle"); }
check(count() === "1,1", `still one draft and one run after the second visit (${count()})`);

const id = php("echo App\\Domain\\Strategy\\Models\\StrategyTestRun::value('id');");
execFileSync("php", ["artisan", "strategy:test-runs", "start", id]);
writeFileSync(`${tmp}/result.json`, JSON.stringify({ trades: 2, net_r: null, win_pct: 50, verdict: null, from_ms: 1765770000000, to_ms: 1765943000000,
  money: { trades: 2, wins: 1, net_inr: 720.5, charges_inr: 236, worst_drawdown_inr: -1120 },
  trade_list: [{ entry_ms: 1765770000000, conf_ms: 1765770000000, side: "long", status: "win", net_inr: 1840.5, position_exit: "profit_inr" },
    { entry_ms: 1765856400000, conf_ms: 1765856400000, side: "long", status: "loss", net_inr: -2141, position_exit: "loss_inr", check_gap_min: 5 }] }));
execFileSync("php", ["artisan", "strategy:test-runs", "finish", id, `${tmp}/result.json`]);
check(await sees("After the backtest", "+₹721"), "the result shows by itself (the page polls every 5 s)");
check(await sees("Short straddle · Loss reached", "about every 5 min here"), "trades say what was traded and why a loss passed its limit");
await page.click('button:has-text("Send to paper trading")');
check(await sees("On paper"), "sent to paper");

// MCX (22 Dec): pick the commodity and a mini size, same Save → Backtest → Paper journey; the mini is priced on the main chain
async function buildMcx() {
  await page.goto(`${base}/admin/system/strategy-builder`);
  for (const sel of ['button:has-text("MCX")', 'button.tg-bpick:has-text("Crude oil")', 'button.tg-bpick:has-text("Options")',
    'button.tg-bpick:has-text("Crude oil mini")', 'button:has-text("Start building")', 'button.tg-bpick:has-text("Short straddle")',
    'button:has-text("Next: when to open it")', '.tg-st-tile:has-text("At a time")', 'button:has-text("Next: when to exit")',
    'button:has-text("Next: your trade")']) {
    await page.click(sel);
    await page.waitForLoadState("networkidle");
  }
  await page.fill("#rv-name", "Crude mini 09:05 straddle");
  await page.locator("#rv-name").blur();
  await page.waitForLoadState("networkidle");
}
await buildMcx();
check(await sees("Every part is ready."), "MCX: the crude mini rule is ready on Step 5");
check(await sees("Crude oil mini"), "MCX: Step 5 names the mini size");
check(await sees("09:05"), "MCX: the clock start is 09:05 (MCX opens 09:00)");
if (fails.length) writeFileSync(`/tmp/mcx-step5.txt`, await page.locator("main").innerText());
await page.click('button:has-text("Save and backtest")');
await page.waitForLoadState("networkidle");
check(await sees("Saved ✓ Waiting for the T40", "It starts within a minute or two."), "MCX: saved, and the waiting screen");
check(count() === "2,2", `MCX: one more draft and one more run (${count()})`);
await buildMcx();
check(await sees("Saved ✓"), "MCX opened again: the page knows it is saved");
const againM = page.locator('button:has-text("Save and backtest")');
if (await againM.count()) { await againM.click(); await page.waitForLoadState("networkidle"); }
check(count() === "2,2", `MCX: still two drafts and two runs (${count()})`);
const mid = php("echo App\\Domain\\Strategy\\Models\\StrategyTestRun::orderByDesc('id')->value('id');");
check(php(`echo App\\Domain\\Strategy\\Models\\StrategyTestRun::find(${mid})->market;`) === "mcx_crude", "MCX: the run is for mcx_crude");
execFileSync("php", ["artisan", "strategy:test-runs", "start", mid]);
execFileSync("php", ["artisan", "strategy:test-runs", "finish", mid, `${tmp}/result.json`]);
check(await sees("After the backtest", "+₹721"), "MCX: the result shows by itself");
await page.click('button:has-text("Send to paper trading")');
check(await sees("On paper"), "MCX: sent to paper");

// Crypto (23 Dec, mockup 122 v2): six steps Market · Start · Which way · How much · Exit · Check, money from config/perp_rules.json
async function buildCrypto() {
  await page.goto(`${base}/admin/system/strategy-builder`);
  for (const sel of ['button:has-text("Crypto")', 'button:has-text("Start building")', '.tg-st-tile:has-text("Indicator")',
    'button:has-text("Next: which way")', '.tg-st-tile:has-text("With the signal")', 'button:has-text("Next: how much")',
    'button:has-text("Next: when to exit")', 'button:has-text("Next: check it")']) {
    await page.click(sel);
    await page.waitForLoadState("networkidle");
  }
  await page.fill("#rv-name", "Gold EMA cross 15M");
  await page.locator("#rv-name").blur();
  await page.waitForLoadState("networkidle");
}
await buildCrypto();
check(await sees("Step 6 of 6", "Check it, then test it", "Every part is ready."), "Crypto: Step 6 is ready before the test, no numbers");
check(await sees("INR wallet, ₹500 at risk a trade, 1× leverage"), "Crypto: the story says the money settings");
check(!(await page.locator("text=All the numbers").count()), "Crypto: no result numbers before the test");
if (fails.length) writeFileSync(`/tmp/crypto-step6.txt`, await page.locator("main").innerText());
await page.click('button:has-text("Save and backtest")');
await page.waitForLoadState("networkidle");
check(await sees("Testing your rule", "Saved ✓"), "Crypto: Saved ✓ and testing");
check(count() === "3,3", `Crypto: one more draft and one more run (${count()})`);
await buildCrypto();
check(await sees("Saved ✓"), "Crypto opened again: the page knows it is saved");
const againC = page.locator('button:has-text("Save and backtest")');
if (await againC.count()) { await againC.click(); await page.waitForLoadState("networkidle"); }
check(count() === "3,3", `Crypto: still three drafts and three runs (${count()})`);
const cid = php("echo App\\Domain\\Strategy\\Models\\StrategyTestRun::orderByDesc('id')->value('id');");
check(php(`echo App\\Domain\\Strategy\\Models\\StrategyTestRun::find(${cid})->market;`) === "xau", "Crypto: the run is for xau");
execFileSync("php", ["artisan", "strategy:test-runs", "start", cid]);
const tr = (d, side, r, ses) => ({ entry_ms: 1765770000000 + d * 86400000, conf_ms: 1765770000000 + d * 86400000, exit_ms: 1765770000000 + d * 86400000 + 3600000,
  side, entry: 4300, stop: side === "long" ? 4290 : 4310, exit: side === "long" ? 4300 + 10 * r : 4300 - 10 * r, r, net_pts: 10 * r, status: r > 0 ? "win" : "loss", exit_kind: r > 0 ? "target" : "stop", ses });
writeFileSync(`${tmp}/result-r.json`, JSON.stringify({ trades: 3, net_r: 1.0, win_pct: 33.3, random_beaten_pct: 93, verdict: null,
  sealed: { trades: 1, net_r: 2.0 }, from_ms: 1765770000000, to_ms: 1765770000000 + 30 * 86400000,
  trade_list: [tr(0, "long", -1.0, "London"), tr(1, "short", -1.0, "New York"), tr(2, "long", 3.0, "London")] }));
execFileSync("php", ["artisan", "strategy:test-runs", "finish", cid, `${tmp}/result-r.json`]);
check(await sees("Your backtest result", "Would it have made money?", "+₹500", "All the numbers", "₹50,000 → ₹50,500"), "Crypto: the result shows in rupees by itself");
if (fails.length) writeFileSync(`/tmp/crypto-result.txt`, await page.locator("main").innerText().catch(() => "") + "\n" + errs.join("\n"));
for (const w of ["Can you live with the bad days?", "Is it real or luck?", "of 1,000 random trades with the same risk", "From paper to automatic"]) check(await sees(w), `Crypto: shows "${w}"`);
await page.click('button:has-text("Send to paper trading")');
check(await sees("On paper"), "Crypto: sent to paper");

// Trend line start (24 Dec, TODO PA-4): crypto, the three ways, more settings, an Only if check, the stop at the line
const step = async (sel) => { await page.click(sel); await page.waitForLoadState("networkidle"); };
const pick = async (id, v) => { await page.selectOption(id, v); await page.waitForLoadState("networkidle"); };
const shot = async (name) => { if (process.env.TG_E2E_SHOTS) await page.screenshot({ path: `${process.env.TG_E2E_SHOTS}/${name}.png`, fullPage: true }); };
async function buildLine() {
  await page.goto(`${base}/admin/system/strategy-builder`);
  for (const sel of ['button:has-text("Crypto")', 'button:has-text("Start building")', '.tg-st-tile:has-text("Price action")']) await step(sel);
  check(await sees("closes across a trend line: above a falling line to buy"), "Trend line: the start reads as a sentence");
  await pick("#p-ir-setup-0-params-what", "bounce");
  check(await sees("closes away from it: up from a rising line to buy", "Buy: held"), "Trend line: bounce has its own sentence and picture");
  await step('button:has-text("+ More settings")');
  check(await page.locator("#p-ir-setup-0-params-swing").inputValue() === "5", "Trend line: swing size starts at 5");
  await pick("#p-ir-setup-0-params-slope", "sloping");
  check(await page.locator("#p-ir-setup-0-params-slope").isVisible(), "Trend line: More settings stays open after a change");
  await pick("#p-ir-setup-0-params-what", "break");
  await sees("sloping lines only", "closes across a trend line");  // the answer is on the page before the pop-up opens
  await step('button:has-text("+ Add a check")');
  await step('dialog .tg-st-tile:has(b:text-is("Trend"))');
  check(await sees("Trend line side"), "Trend line: the direction check is in the picker");
  await step('dialog button:visible:has-text("Add to Only if")');
  await shot("start");
  for (const sel of ['button:has-text("Next: which way")', '.tg-st-tile:has-text("With the signal")', 'button:has-text("Next: how much")',
    'button:has-text("Next: when to exit")']) await step(sel);
  await pick("#p-ir-stop-params-at", "line");
  check(await sees("points beyond it", "at least 1 ATR from entry"), "Trend line: the stop can sit at the line, at least 1 ATR away");
  check(await page.locator("#p-ir-stop-params-min_atr").count() + await page.locator("#p-ir-stop-params-min-atr").count() === 1, "Trend line: the smallest stop is a box to change");
  if (process.env.TG_E2E_SHOTS) await page.screenshot({ path: `${process.env.TG_E2E_SHOTS}/exit-min-stop.png`, fullPage: true });
  await shot("exit");
  await step('button:has-text("Next: check it")');
  await page.fill("#rv-name", "Gold trend line break");
  await page.locator("#rv-name").blur();
  await page.waitForLoadState("networkidle");
}
await buildLine();
check(await sees("Every part is ready."), "Trend line: Step 6 is ready");
await shot("check");
await step('button:has-text("Save and backtest")');
check(await sees("Saved ✓"), "Trend line: Saved ✓ and testing");
check(count() === "4,4", `Trend line: one more draft and run (${count()})`);
await buildLine();
check(await sees("Saved ✓"), "Trend line opened again: the page knows it is saved");
check(count() === "4,4", `Trend line: still four drafts and runs (${count()})`);
const lid = php("echo App\\Domain\\Strategy\\Models\\StrategyTestRun::orderByDesc('id')->value('id');");
execFileSync("php", ["artisan", "strategy:test-runs", "start", lid]);
execFileSync("php", ["artisan", "strategy:test-runs", "finish", lid, `${tmp}/result-r.json`]);
check(await sees("Your backtest result"), "Trend line: the result shows by itself");
await step('button:has-text("Send to paper trading")');
check(await sees("On paper"), "Trend line: sent to paper");
// Level start (24 Dec, TODO LV-2, LV-3): the four ways, tapping levels, + More, the stop at the level, save, open again
async function buildLevel() {
  await page.goto(`${base}/admin/system/strategy-builder`);
  for (const sel of ['button:has-text("Crypto")', 'button:has-text("Start building")', '.tg-st-tile:has-text("Price action")', 'button.tg-st-pill:text-is("Level")']) await step(sel);
  check(await sees("closes above a level, to buy; or closes below a level, to sell"), "Level: the start reads as a sentence");
  for (const [v, w] of [["retest", "Buy: came back, held"], ["bounce", "Sell: turned away"], ["sweep", "Sell: closed back below"]]) {
    await pick("#p-ir-setup-0-params-what", v);
    check(await sees(w), `Level: ${v} has its own picture`);
  }
  await step('.tg-st-levels button:has-text("Asian / Tokyo"):visible');
  check(await sees("today's Asian / Tokyo high and low"), "Level: a tapped session joins the sentence");
  const more = page.locator('.tg-st-levels', { hasText: "Earlier high and low" });
  await more.locator('button:has-text("+ More")').click();
  await more.locator('button:has-text("Previous New York"):visible').first().click();
  await page.waitForLoadState("networkidle");
  check(await sees("the previous New York's high and low"), "Level: one behind + More can be tapped");
  await more.locator('button:has-text("✓ Previous New York")').first().click();
  await page.waitForLoadState("networkidle");
  await page.waitForFunction(() => !document.body.innerText.includes("the previous New York's high and low"));
  await shot("level-start");
  for (const sel of ['button:has-text("Next: which way")', '.tg-st-tile:has-text("With the signal")', 'button:has-text("Next: how much")',
    'button:has-text("Next: when to exit")']) await step(sel);
  await pick("#p-ir-stop-params-at", "line");
  check(await sees("the level, at least 1 ATR from entry"), "Level: the stop can sit at the level, at least 1 ATR away");
  await shot("level-exit");
  await step('button:has-text("Next: check it")');
  await page.fill("#rv-name", "Gold false break of a level");
  await page.locator("#rv-name").blur();
  await page.waitForLoadState("networkidle");
}
await buildLevel();
check(await sees("Every part is ready."), "Level: Step 6 is ready");
await shot("level-check");
await step('button:has-text("Save and backtest")');
check(await sees("Saved ✓"), "Level: Saved ✓ and testing");
check(count() === "5,5", `Level: one more draft and run (${count()})`);
await buildLevel();
check(await sees("Saved ✓"), "Level opened again: the page knows it is saved");
check(count() === "5,5", `Level: still five drafts and runs (${count()})`);
// Market structure start (24 Dec, TODO ST-2, ST-3): the four ways, the swing size, the trend check, the stop at the broken price
async function buildStructure() {
  await page.goto(`${base}/admin/system/strategy-builder`);
  for (const sel of ['button:has-text("Crypto")', 'button:has-text("Start building")', '.tg-st-tile:has-text("Price action")', 'button.tg-st-pill:text-is("Structure")']) await step(sel);
  check(await sees("closes above the last high, to buy", "Buy: closed above the last high"), "Structure: the start reads as a sentence");
  for (const [v, w] of [["continue_back", "Buy: came back, held"], ["turn", "Sell: closed below the last low"], ["turn_back", "Sell: came back, turned away"]]) {
    await pick("#p-ir-setup-0-params-what", v);
    check(await sees(w), `Structure: ${v} has its own picture`);
  }
  await step('button:has-text("+ More settings")');
  check(await page.locator("#p-ir-setup-0-params-swing").inputValue() === "5", "Structure: swing size starts at 5");
  await step('button:has-text("+ Add a check")');
  await step('dialog .tg-st-tile:has(b:text-is("Trend"))');
  check(await sees("Market structure (trend)"), "Structure: the trend check is in the picker");
  await step('dialog button:visible:has-text("Add to Only if")');
  check(await sees("on 1-hour candles the market is in a trend on the trade's side") || await sees("a trend on the trade's side"), "Structure: the check reads in words");
  await shot("structure-start");
  for (const sel of ['button:has-text("Next: which way")', '.tg-st-tile:has-text("With the signal")', 'button:has-text("Next: how much")',
    'button:has-text("Next: when to exit")']) await step(sel);
  await pick("#p-ir-stop-params-at", "line");
  check(await sees("the broken high or low, at least 1 ATR from entry"), "Structure: the stop can sit at the broken price, at least 1 ATR away");
  await shot("structure-exit");
  await step('button:has-text("Next: check it")');
  await page.fill("#rv-name", "Gold turn and comeback");
  await page.locator("#rv-name").blur();
  await page.waitForLoadState("networkidle");
}
await buildStructure();
check(await sees("Every part is ready."), "Structure: Step 6 is ready");
await shot("structure-check");
await step('button:has-text("Save and backtest")');
check(await sees("Saved ✓"), "Structure: Saved ✓ and testing");
check(count() === "6,6", `Structure: one more draft and run (${count()})`);
await buildStructure();
check(await sees("Saved ✓"), "Structure opened again: the page knows it is saved");
check(count() === "6,6", `Structure: still six drafts and runs (${count()})`);
// Candle start (24 Dec, TODO CD-2, CD-3): the four shapes, the three places, the levels list, the check, the stop beyond the shape
async function buildCandle() {
  await page.goto(`${base}/admin/system/strategy-builder`);
  for (const sel of ['button:has-text("Crypto")', 'button:has-text("Start building")', '.tg-st-tile:has-text("Price action")', 'button.tg-st-pill:text-is("Candle")']) await step(sel);
  check(await sees("engulfing candle closes: green to buy", "Buy: green covers red"), "Candle: the start reads as a sentence");
  for (const [v, w] of [["strong", "Buy: strong green candle"], ["inside_break", "Buy: closed past the big candle"], ["rejection", "Buy: long tail down"]]) {
    await pick("#p-ir-setup-0-params-what", v);
    check(await sees(w), `Candle: ${v} has its own picture`);
  }
  await pick("#p-ir-setup-0-params-where", "swing");
  check(await sees("at the last high or low (buy at the low", "Last low"), "Candle: at the last high or low");
  await pick("#p-ir-setup-0-params-where", "level");
  check(await sees("Which levels count?", "Tap at least one level"), "Candle: at a level asks which levels");
  await step('.tg-st-levels button:visible:has-text("Previous day")');
  check(await sees("at one of your levels (buy at a low"), "Candle: the level is in the sentence");
  await step('button:has-text("+ Add a check")');
  await step('dialog .tg-st-tile:has(b:text-is("Candle"))');
  check(await sees("Last candle's shape"), "Candle: the check is in the picker");
  await step('dialog button:visible:has-text("Add to Only if")');
  await shot("candle-start");
  for (const sel of ['button:has-text("Next: which way")', '.tg-st-tile:has-text("With the signal")', 'button:has-text("Next: how much")',
    'button:has-text("Next: when to exit")']) await step(sel);
  await pick("#p-ir-stop-params-at", "swing");
  check(await sees("the far end of the candle shape, at least 1 ATR from entry"), "Candle: the stop can sit beyond the shape, at least 1 ATR away");
  await shot("candle-exit");
  await step('button:has-text("Next: check it")');
  await page.fill("#rv-name", "Gold rejection at a level");
  await page.locator("#rv-name").blur();
  await page.waitForLoadState("networkidle");
}
await buildCandle();
check(await sees("Every part is ready."), "Candle: Step 6 is ready");
await shot("candle-check");
await step('button:has-text("Save and backtest")');
check(await sees("Saved ✓"), "Candle: Saved ✓ and testing");
check(count() === "7,7", `Candle: one more draft and run (${count()})`);
await buildCandle();
check(await sees("Saved ✓"), "Candle opened again: the page knows it is saved");
check(count() === "7,7", `Candle: still seven drafts and runs (${count()})`);
// Zone start (24 Dec, TODO ZN-2, ZN-3): the three kinds of zone, the four ways, the check, the stop past the zone's far edge
async function buildZone() {
  await page.goto(`${base}/admin/system/strategy-builder`);
  for (const sel of ['button:has-text("Crypto")', 'button:has-text("Start building")', '.tg-st-tile:has-text("Price action")', 'button.tg-st-pill:text-is("Zone")']) await step(sel);
  check(await sees("price touches a support zone and a 15-minute candle closes back above", "Buy: turned away"), "Zone: the start reads as a sentence");
  for (const [v, w] of [["retest", "Buy: came back, held"], ["sweep", "Sell: closed back below"], ["break", "Buy: closed above"]]) {
    await pick("#p-ir-setup-0-params-what", v);
    check(await sees(w), `Zone: ${v} has its own picture`);
  }
  await pick("#p-ir-setup-0-params-what", "bounce");
  await pick("#p-ir-setup-0-params-zone", "equal_hl");
  check(await sees("touches equal highs and closes back below"), "Zone: equal highs or lows");
  await pick("#p-ir-setup-0-params-zone", "channel");
  check(await sees("price touches the lower line of a channel"), "Zone: a channel");
  await pick("#p-ir-setup-0-params-zone", "supply_demand");
  check(await sees("price touches a demand zone and a 15-minute candle"), "Zone: supply or demand");
  await pick("#p-ir-setup-0-params-zone", "order_block");
  check(await sees("price touches an order block under it"), "Zone: an order block");
  await pick("#p-ir-setup-0-params-zone", "fib");
  check(await sees("price gives back 50 to 61.8% of the last move up", "The pullback gives back"), "Zone: a Fibonacci pullback");
  await pick("#p-ir-setup-0-params-zone", "sr_zone");
  await step('button:has-text("+ Add a check")');
  await step('dialog .tg-st-tile:has(b:text-is("Price"))');
  await step('dialog button:visible:has-text("Price is at a zone")');
  await step('dialog button:visible:has-text("Add to Only if")');
  check(await sees("price is at a support or resistance zone on the trade's side"), "Zone: the check reads as a sentence");
  await shot("zone-start");
  for (const sel of ['button:has-text("Next: which way")', '.tg-st-tile:has-text("With the signal")', 'button:has-text("Next: how much")',
    'button:has-text("Next: when to exit")']) await step(sel);
  await pick("#p-ir-stop-params-at", "line");
  check(await sees("the far edge of the zone, at least 1 ATR from entry"), "Zone: the stop sits past the zone, at least 1 ATR away");
  await step('button:has-text("Next: check it")');
  await page.fill("#rv-name", "Gold support zone bounce");
  await page.locator("#rv-name").blur();
  await page.waitForLoadState("networkidle");
}
await buildZone();
check(await sees("Every part is ready."), "Zone: Step 6 is ready");
await shot("zone-check");
await step('button:has-text("Save and backtest")');
check(await sees("Saved ✓"), "Zone: Saved ✓ and testing");
check(count() === "8,8", `Zone: one more draft and run (${count()})`);
await buildZone();
check(await sees("Saved ✓"), "Zone opened again: the page knows it is saved");
check(count() === "8,8", `Zone: still eight drafts and runs (${count()})`);
// At a time (owner 25 Dec, "proper testing"): a time the market is shut says so and is fixed in one tap; the open itself is fine
for (const m of ["NSE", "MCX"]) {
  await page.goto(`${base}/admin/system/strategy-builder`);
  for (const sel of m === "NSE" ? ['button:has-text("NSE")', 'button.tg-bpick:has-text("Options")', 'button:has-text("Start building")', 'button.tg-bpick:has-text("Short straddle")']
    : ['button:has-text("MCX")', 'button.tg-bpick:has-text("Crude oil")', 'button.tg-bpick:has-text("Options")', 'button.tg-bpick:has-text("Crude oil mini")', 'button:has-text("Start building")', 'button.tg-bpick:has-text("Short straddle")']) await step(sel);
  await step('button:has-text("Next: when to open it")');
  await step('.tg-st-tile:has-text("At a time")');
  const type = async (v) => { await page.fill("#st-time", v); await page.locator("#st-time").blur(); await page.waitForLoadState("networkidle"); await page.waitForTimeout(300); };
  await type("08:30");
  check(await sees("The market is closed at 08:30 IST"), `${m}: a time before the open is said on the spot`);
  await shot(`${m.toLowerCase()}-shut`);
  await step('#st-time-says button');
  await page.locator("#st-time-says").waitFor({ state: "detached" }).catch(() => {});
  check((await page.inputValue("#st-time")) === (m === "NSE" ? "09:20" : "09:05") && (await page.locator("#st-time-says").count()) === 0, `${m}: one tap puts it right`);
  await type(m === "NSE" ? "09:15" : "09:00");
  check((await page.locator("#st-time-says").count()) === 0, `${m}: the open itself is a good time`);
  await type("");
  check(await sees("Pick the time the trade starts."), `${m}: an emptied time asks for one`);
  await type("15:20");
  await step('button:has-text("Next: when to exit")');
  await page.fill("#ex-time", "15:15"); await page.locator("#ex-time").blur(); await page.waitForLoadState("networkidle");
  check(await sees("at 15:15 IST, the next trading day"), `${m}: an exit time before the start is tomorrow's, and the story says it`);
}
// Indicator (owner 25 Dec): every indicator on every market; a wrong number is said under the line and fixed in one tap
for (const m of ["NSE", "MCX", "Crypto"]) {
  await page.goto(`${base}/admin/system/strategy-builder`);
  for (const sel of m === "NSE" ? ['button:has-text("NSE")', 'button.tg-bpick:has-text("Options")', 'button:has-text("Start building")', 'button.tg-bpick:has-text("Short straddle")', 'button:has-text("Next: when to open it")']
    : m === "MCX" ? ['button:has-text("MCX")', 'button.tg-bpick:has-text("Crude oil")', 'button.tg-bpick:has-text("Options")', 'button.tg-bpick:has-text("Crude oil mini")', 'button:has-text("Start building")', 'button.tg-bpick:has-text("Short straddle")', 'button:has-text("Next: when to open it")']
    : ['button:has-text("Crypto")', 'button:has-text("Start building")']) await step(sel);
  await step('.tg-st-tile:has-text("Indicator")');
  const alerts = () => page.locator('.tg-st-card [role="alert"]').count();
  const pick = async (sel, v) => { await page.selectOption(sel, v); await page.waitForLoadState("networkidle"); await page.waitForTimeout(400); };
  for (const [kind, field, bad] of [["rsi", "level", "0"], ["ema_cross", "fast", "30"], ["macd_cross", "fast", "40"], ["supertrend_flip", "mult", "0"], ["bands_break", "std", "9"], ["ema", "period", "1"]]) {
    await pick("#st-ind", kind);
    const box = `#p-ir-setup-0-params-${field}`;
    check((await alerts()) === 0, `${m} ${kind}: the starting numbers are fine`);
    await page.fill(box, bad); await page.locator(box).blur(); await page.waitForLoadState("networkidle");
    await page.locator('.tg-st-card [role="alert"]').first().waitFor({ timeout: 8000 }).catch(() => {});
    check((await alerts()) === 1, `${m} ${kind}: ${bad} is said on the spot`);
    if (kind === "macd_cross") await shot(`${m.toLowerCase()}-indicator-wrong`);
    await step('.tg-st-card [role="alert"] button');
    await page.locator('.tg-st-card [role="alert"]').first().waitFor({ state: "detached" }).catch(() => {});
    check((await alerts()) === 0, `${m} ${kind}: one tap puts it right`);
  }
  await pick("#p-ir-setup-0-params-tf", "1d");
  check(await sees(m === "Crypto" ? "so its trade starts at 00:00 London" : `at the next open, ${m === "NSE" ? "09:15" : "09:00"} IST`), `${m}: a daily start says when its trade begins`);
  await shot(`${m.toLowerCase()}-indicator-daily`);
}
// Session starts (owner 25 Dec, "start a trade at Tokyo after IB"): by name, each way, and back to a clock time
{
  await page.goto(`${base}/admin/system/strategy-builder`);
  for (const sel of ['button:has-text("Crypto")', 'button:has-text("Start building")', '.tg-st-tile:has-text("At a time")']) await step(sel);
  const choose = async (sel, v) => { await page.selectOption(sel, v); await page.waitForLoadState("networkidle"); };
  await step('.tg-bseg button:text-is("Session")');
  check(await sees("at 10:00 Tokyo (06:30 IST)", "the same IST time all year"), "Session: Tokyo after its first hour, in Tokyo time and IST");
  await shot("session-after");
  check((await page.locator("[data-session]").count()) === 9, "Session: every session of the global list is a button");
  await step('[data-session="london"]');
  check(await sees("at 09:00 London (14:30 IST in winter, 13:30 IST in summer)"), "Session: London says both IST times");
  await choose("#st-session-when", "open");
  check(await sees("when the London session opens, at 08:00 London"), "Session: at the open");
  await step('[data-session="asia"]');
  await choose("#st-session-when", "over");
  check(await sees("when the Asian / Tokyo session is over, at 18:00 Tokyo (14:30 IST)"), "Session: when it is over");
  await choose("#st-session-when", "range");
  check(await sees("is over, at 18:00 Tokyo (14:30 IST), and a 15-minute candle closes above its high"), "Session: over, then a break of its range");
  await shot("session-range");
  await step('[data-session="newyork"]');
  check(await sees("closes above the high of the first hour (IB) of the New York session"), "Session: New York ends with the market, so its first hour is offered");
  await step('[data-session="asia"]');
  await choose("#st-session-when", "break");
  check(await sees("closes above the high of the first hour (IB) of the Asian / Tokyo session, to buy"), "Session: a break of the first hour");
  await choose("#p-ir-setup-0-params-tf", "5m");
  check(await sees("when a 5-minute candle closes above the high of the first hour (IB) of the Asian / Tokyo"), "Session: the candle can be changed");
  await shot("session-break");
  await step('button:has-text("Next: which way")');
  check(!(await page.locator("main").innerText()).includes("A clock time has no up or down"), "Session: the break itself picks buy or sell");
  await page.goto(`${base}/admin/system/strategy-builder`);
  for (const sel of ['button:has-text("Crypto")', 'button:has-text("Start building")', '.tg-st-tile:has-text("At a time")']) await step(sel);
  await step('.tg-bseg button:text-is("Session")');
  await step('.tg-bseg button:text-is("Clock time")');
  check((await page.inputValue("#st-time")) === "08:00", "Session: back to a clock time in one tap");
}
// Session starts on NSE and MCX: their opening hour, over or broken
for (const [m, end] of [["NSE", "10:15"], ["MCX", "10:00"]]) {
  await page.goto(`${base}/admin/system/strategy-builder`);
  for (const sel of m === "NSE" ? ['button:has-text("NSE")', 'button.tg-bpick:has-text("Options")', 'button:has-text("Start building")', 'button.tg-bpick:has-text("Short straddle")', 'button:has-text("Next: when to open it")']
    : ['button:has-text("MCX")', 'button.tg-bpick:has-text("Crude oil")', 'button.tg-bpick:has-text("Options")', 'button.tg-bpick:has-text("Crude oil mini")', 'button:has-text("Start building")', 'button.tg-bpick:has-text("Short straddle")', 'button:has-text("Next: when to open it")']) await step(sel);
  await step('.tg-st-tile:has-text("At a time")');
  await step('.tg-bseg button:text-is("Session")');
  check(await sees(`the first hour (IB) of the ${m} trading day is over, at ${end} IST`), `${m} Session: after its opening hour`);
  await page.selectOption("#st-session-when", "break"); await page.waitForLoadState("networkidle");
  check(await sees(`from ${end} IST until the market closes`), `${m} Session: a break of its opening hour`);
  await shot(`${m.toLowerCase()}-session-break`);
}
// Price action (owner 25 Dec): every kind's wrong number is said and fixed in one tap; a daily start that can never happen says so
for (const m of ["NSE", "MCX", "Crypto"]) {
  await page.goto(`${base}/admin/system/strategy-builder`);
  for (const sel of m === "NSE" ? ['button:has-text("NSE")', 'button.tg-bpick:has-text("Options")', 'button:has-text("Start building")', 'button.tg-bpick:has-text("Short straddle")', 'button:has-text("Next: when to open it")']
    : m === "MCX" ? ['button:has-text("MCX")', 'button.tg-bpick:has-text("Crude oil")', 'button.tg-bpick:has-text("Options")', 'button.tg-bpick:has-text("Crude oil mini")', 'button:has-text("Start building")', 'button.tg-bpick:has-text("Short straddle")', 'button:has-text("Next: when to open it")']
    : ['button:has-text("Crypto")', 'button:has-text("Start building")']) await step(sel);
  await step('.tg-st-tile:has-text("Price action")');
  const said = page.locator('.tg-st-card [role="alert"]');
  for (const [kind, field, bad] of [["Trend line", "touches", "9"], ["Structure", "swing", "1"], ["Candle", "min_atr", "20"], ["Zone", "touches", "1"]]) {
    await step(`button.tg-st-pill:text-is("${kind}")`);
    const box = `#p-ir-setup-0-params-${field.replace("_", "-")}`;
    await page.locator(`button[aria-pressed="true"]:text-is("${kind}")`).waitFor();  // the new kind's card is on the page
    if (!(await page.locator(box).isVisible())) await step('button:has-text("+ More settings")');
    check((await said.count()) === 0, `${m} ${kind}: the starting numbers are fine`);
    await page.fill(box, bad); await page.locator(box).blur(); await page.waitForLoadState("networkidle");
    await said.first().waitFor({ timeout: 8000 }).catch(() => {});
    check((await said.count()) === 1, `${m} ${kind}: ${bad} is said on the spot`);
    if (kind === "Zone") await shot(`${m.toLowerCase()}-price-wrong`);
    await step('.tg-st-card [role="alert"] button');
    await said.first().waitFor({ state: "detached" }).catch(() => {});
    check((await said.count()) === 0, `${m} ${kind}: one tap puts it right`);
  }
  await step('button.tg-st-pill:text-is("Level")');
  await page.locator('button[aria-pressed="true"]:text-is("Level")').waitFor();
  await pick("#p-ir-setup-0-params-tf", "1d");
  check(await sees(m === "Crypto" ? "so its trade starts at 00:00 London" : `at the next open, ${m === "NSE" ? "09:15" : "09:00"} IST`), `${m}: a daily level start says when its trade begins`);
  await pick("#p-ir-setup-0-params-what", "bounce");
  check(await sees("This start can never happen"), `${m}: a daily bounce at yesterday's level says it can never happen`);
  await shot(`${m.toLowerCase()}-price-daily`);
}
// Fibonacci pullback (25 Dec, TODO FB-1 to FB-3): its zone, a target measured from its move, and a target that lost its move
async function buildPullback() {
  await page.goto(`${base}/admin/system/strategy-builder`);
  for (const sel of ['button:has-text("Crypto")', 'button:has-text("Start building")', '.tg-st-tile:has-text("Price action")', 'button.tg-st-pill:text-is("Zone")']) await step(sel);
  await pick("#p-ir-setup-0-params-zone", "fib");
  await pick("#p-ir-setup-0-params-part", "62_79");
  check(await sees("price gives back 61.8 to 78.6% of the last move up"), "Pullback: how much of the move is a setting");
  await shot("pullback-start");
  for (const sel of ['button:has-text("Next: which way")', '.tg-st-tile:has-text("With the signal")', 'button:has-text("Next: how much")',
    'button:has-text("Next: when to exit")']) await step(sel);
  await pick("#p-ir-target-params-kind", "move_127");
  check(await sees("the target is reached (127.2% of the last move)"), "Pullback: the target is 127.2% of the move");
  await shot("pullback-exit");
  await step('button:has-text("Next: check it")');
  await page.fill("#rv-name", "Gold pullback of the last move");
  await page.locator("#rv-name").blur();
  await page.waitForLoadState("networkidle");
}
await buildPullback();
check(await sees("Every part is ready."), "Pullback: Step 6 is ready");
await shot("pullback-check");
await step('button:has-text("Save and backtest")');
check(await sees("Saved ✓"), "Pullback: Saved ✓ and testing");
check(count() === "9,9", `Pullback: one more draft and run (${count()})`);
await buildPullback();
check(await sees("Saved ✓"), "Pullback opened again: the page knows it is saved");
check(count() === "9,9", `Pullback: still nine drafts and runs (${count()})`);
for (const m of ["NSE", "MCX"]) {  // the same card on the India builders
  await page.goto(`${base}/admin/system/strategy-builder`);
  for (const sel of m === "NSE" ? ['button:has-text("NSE")', 'button.tg-bpick:has-text("Options")', 'button:has-text("Start building")', 'button.tg-bpick:has-text("Short straddle")']
    : ['button:has-text("MCX")', 'button.tg-bpick:has-text("Crude oil")', 'button.tg-bpick:has-text("Options")', 'button.tg-bpick:has-text("Crude oil mini")', 'button:has-text("Start building")', 'button.tg-bpick:has-text("Short straddle")']) await step(sel);
  await step('button:has-text("Next: when to open it")');
  await step('.tg-st-tile:has-text("Price action")');
  check(await sees("closes across a trend line"), `${m}: the trend line start works here too`);
  await step('button.tg-st-pill:text-is("Structure")');
  check(await sees("When the market", "closes above the last high, to buy"), `${m}: the market structure start works here too`);
  await step('button.tg-st-pill:text-is("Candle")');
  check(await sees("engulfing candle closes: green to buy"), `${m}: the candle start works here too`);
  await step('button.tg-st-pill:text-is("Zone")');
  check(await sees("When price", "touches a resistance zone and closes back below, to sell"), `${m}: the zone start works here too`);
  await step('button.tg-st-pill:text-is("Level")');
  check(await sees("Which levels count?", "closes above a level, to buy"), `${m}: the level start works here too`);
  await shot(m.toLowerCase());
  for (const sel of ['button:has-text("Next: when to exit")', 'button:has-text("Next: your trade")']) await step(sel);
  check(await sees("Every part is ready."), `${m}: a level rule is ready to test`);
}

const oh = await page.goto(`${base}/admin/option-history`);
check(oh.status() === 200, `option history page opens (${oh.status()})`);
check(errs.length === 0, `no page errors ${errs.join(" | ")}`);
await browser.close();
if (fails.length) { console.log(`${fails.length} check(s) failed`); process.exit(1); }
console.log("all checks passed");
