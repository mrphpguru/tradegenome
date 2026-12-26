// The backtest waiting screen (mockup 127) on MySQL: queued, reading, trades as they are priced, checking, then the profit line.
//   TG_E2E_JOURNEY=test_wait TG_E2E_DB=tg_test … tests/e2e/save_and_backtest.sh     (TG_E2E_SHOTS=<dir> keeps pictures)
import { chromium } from "playwright-core";
import { existsSync, mkdirSync, writeFileSync } from "node:fs";
import { execFileSync } from "node:child_process";

const base = process.env.TG_E2E_BASE, shots = process.env.TG_E2E_SHOTS, dir = `${process.env.TG_E2E_TMP}/storage/bot-sentinel/strategy-test-runs`;
const php = (code) => execFileSync("php", ["artisan", "tinker", "--execute", code], { encoding: "utf8" }).trim();
const fails = [];
const check = (ok, what) => { console.log((ok ? "ok   " : "FAIL ") + what); if (!ok) fails.push(what); };
const chrome = [process.env.DESIGN_CHROME, "/opt/pw-browsers/chromium", "/usr/bin/google-chrome", "/usr/bin/chromium"].find((p) => p && existsSync(p));
const browser = await chromium.launch({ executablePath: chrome, args: ["--no-sandbox"] });
const ctx = await browser.newContext({ viewport: { width: 390, height: 860 }, deviceScaleFactor: 2 });
await ctx.route(/fonts\.|bunny/, (r) => r.abort());
const page = await ctx.newPage();
page.setDefaultTimeout(12000);
const errs = [];
page.on("pageerror", (e) => errs.push(e.message));
await page.goto(`${base}/login`);
await page.fill("input[type=email]", "e2e@x.test");
await page.fill("input[type=password]", "password");
await Promise.all([page.waitForNavigation(), page.click("button[type=submit]")]);

const see = (t) => page.getByText(t, { exact: false }).locator("visible=true").first().waitFor().then(() => true, () => false);
const step = async (sel) => { await page.locator(sel).first().click(); await page.waitForTimeout(700); };
const shot = async (n) => { if (shots) await page.locator(".tg-rv-card, [data-test-wait]").first().screenshot({ path: `${shots}/wait-${n}.png` }); };
const lit = () => page.evaluate(() => { // coloured pixels on the canvas: it really draws
  const c = document.querySelector("[data-tw=canvas]"), d = c.getContext("2d").getImageData(0, 0, c.width, c.height).data;
  let n = 0; for (let i = 3; i < d.length; i += 40) n += d[i] > 40; return n; });

await page.goto(`${base}/admin/system/strategy-builder`);
for (const sel of ['button:has-text("NSE")', 'button.tg-bpick:has-text("Options")', 'button:has-text("Start building")', 'button.tg-bpick:has-text("Short straddle")', 'button:has-text("Next: when to open it")', '.tg-st-tile:has-text("At a time")']) await step(sel);
await step('button:has-text("Next: when to exit")');
await step('button:has-text("Next: ")');
await page.fill("#rv-name", "Waiting straddle");
await page.locator("#rv-name").blur();
await page.waitForTimeout(700);
await page.click('button:has-text("Save and backtest")');
check(await see("Saved ✓ Waiting for the T40"), "queued: the eye waits");
await page.waitForTimeout(600);
check(await lit() > 200, "the eye is drawn");
await shot("queued");
const id = php("echo App\\Domain\\Strategy\\Models\\StrategyTestRun::max('id');");
const run = "App\\Domain\\Strategy\\Models\\StrategyTestRun::find(" + id + ")";
php(`app(App\\Domain\\Strategy\\Actions\\RecordTestRun::class)->start(${run});`);
check(await see("Reading NIFTY 50 prices"), "running: it reads prices, by itself");
mkdirSync(dir, { recursive: true });
const day = 86400000, t0 = Date.UTC(2026, 6, 6, 3, 50), nets = Array.from({ length: 60 }, (_, i) => ((i * 7919) % 11 > 4 ? 900 + (i % 7) * 150 : -1200 - (i % 5) * 200));
const trades = nets.map((v, i) => [t0 + i * day, v]);
writeFileSync(`${dir}/progress-${id}.json`, JSON.stringify({ phase: "trades", day_ms: trades[24][0], share: null, trades: trades.slice(0, 25) }));
check(await see("Taking each trade by your rule") && await see("trades so far"), "trades appear as they are priced");
await page.waitForTimeout(2500);
await shot("trades");
const n = Number(await page.locator("[data-tw=count]").innerText());
check(n > 5 && n <= 25, `it counts only priced trades (${n} of 25 reported)`);
const over = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
check(over <= 0, "no sideways scroll");
const net = nets.reduce((a, b) => a + b, 0), wins = nets.filter((v) => v > 0).length;
const res = { trades: 60, net_r: null, win_pct: 100 * wins / 60, from_ms: t0, to_ms: t0 + 61 * day, money: { trades: 60, wins, net_inr: net, charges_inr: 7000, worst_drawdown_inr: -5000 },
  trade_list: trades.map(([ms, v]) => ({ entry_ms: ms, exit_ms: ms + 3600000, side: "long", entry: "1", exit: "1", exit_kind: "time", net_inr: v })) };
writeFileSync(`${dir}/run-${id}.json`, JSON.stringify(res));
php(`app(App\\Domain\\Strategy\\Actions\\RecordTestRun::class)->finish(${run}, json_decode(file_get_contents('${dir}/run-${id}.json'), true));`);
check(await see("Your result is ready") && await see("After the backtest"), "done: the result comes by itself");
await page.waitForTimeout(3500);
check(await page.locator("[data-tw=count]").innerText() === "60", "every trade counted");
await shot("done");
await page.reload();
await page.waitForTimeout(1200);
check(await page.locator("[data-test-wait]").count() === 0, "opened again later: the result, not the waiting screen");
check(errs.length === 0, `no page errors ${errs.join(" | ")}`);
await browser.close();
if (fails.length) { console.error(`${fails.length} failed`); process.exit(1); }
