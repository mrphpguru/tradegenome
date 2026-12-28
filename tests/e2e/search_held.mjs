// "Find a better version" on a trade that stays open for weeks (owner 28 Dec 2026: "I am doing manual optimization why not algo do it").
// Run: TG_E2E_JOURNEY=search_held TG_E2E_VERSIONS=1 TG_E2E_HELD=1 … tests/e2e/save_and_backtest.sh   (needs python3)
import { chromium } from "playwright-core";
import { existsSync } from "node:fs";
import { execFileSync } from "node:child_process";

const base = process.env.TG_E2E_BASE, shots = process.env.TG_E2E_SHOTS;
const php = (code) => execFileSync("php", ["artisan", "tinker", "--execute", code], { encoding: "utf8" }).trim();
let bad = 0;
const check = (ok, what) => { console.log(ok ? "ok  " : "FAIL", what); if (!ok) bad++; };
php("require base_path('tests/e2e/rule_drafts_seed.php');");
const ids = JSON.parse(php("echo json_encode(App\\Domain\\PublicLab\\Models\\LabRuleDraft::where('model','builder')->orderBy('id')->pluck('id'));"));
const chrome = [process.env.DESIGN_CHROME, "/opt/pw-browsers/chromium", "/usr/bin/google-chrome", "/usr/bin/chromium"].find((p) => p && existsSync(p));
const browser = await chromium.launch({ executablePath: chrome, args: ["--no-sandbox"] });
const page = await (await browser.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 2 })).newPage();
page.setDefaultTimeout(9000);
page.on("pageerror", (e) => check(false, `page error: ${e.message}`));
await page.goto(`${base}/login`);
await page.fill("input[type=email]", "e2e@x.test");
await page.fill("input[type=password]", "password");
await Promise.all([page.waitForNavigation(), page.click("button[type=submit]")]);
const text = () => page.locator(".tg-find").innerText();
const look = async (name) => {
  for (const w of [360, 390, 1366]) {
    await page.setViewportSize({ width: w, height: w > 1000 ? 900 : 844 });
    await page.waitForTimeout(250);
    const over = await page.evaluate(() => [document.documentElement.scrollWidth - innerWidth, [...document.querySelectorAll(".tg-find-tiles b, .tg-find-btn, .tg-find-win span")].filter((e) => e.scrollWidth > e.clientWidth + 1 && e.clientWidth).map((e) => e.textContent.trim())]);
    check(over[0] <= 0 && over[1].length === 0, `${name} at ${w}: nothing cut or sideways ${JSON.stringify(over)}`);
    if (shots && w !== 360) await page.screenshot({ path: `${shots}/held-${name}-${w}.png`, fullPage: true });
  }
  await page.setViewportSize({ width: 390, height: 844 });
};
await page.goto(`${base}/admin/system/lab-requests?draft=${ids[3]}`);
await page.click("a:has-text('Find a better version')");
await page.waitForSelector(".tg-find-tiles button");
const tiles = await page.locator(".tg-find-tiles").innerText();
check(["Option price", "Out before expiry", "Leg target", "Profit lock", "Hedge"].every((t) => tiles.includes(t)), "it offers what he changes by hand");
check(/\d+ trading days to begin a trade on/.test(await text()) && /begins a trade on every day/.test(await text()), "the days are the days to begin on");
await look("before");
await page.click(".tg-find-btn.main");
await page.waitForSelector(".tg-find-tiles.live");
const [id, plan] = JSON.parse(php("$s = App\\Domain\\Strategy\\Models\\StrategySearch::latest('id')->first(); echo json_encode([$s->id, $s->planFile()]);"));
console.log(execFileSync("python3", ["tests/e2e/search_stand_in.py", String(id), plan, "win"], { encoding: "utf8" }).slice(-400));
await page.waitForFunction(() => /survived/.test(document.querySelector(".tg-find h1").innerText), null, { timeout: 15000 });
check(/the average of \d+ runs/.test(await text()) && /to begin a trade on, \d+ expiries/.test(await text()), "the result says how it was measured and how little proof it is");
check(/Option price/.test(await page.locator(".tg-find").innerText()), "what to change is named");
await look("won");
await page.click(".tg-find-btn.main");
await page.waitForSelector("text=/Open version/", { timeout: 9000 }).catch(() => {});
check(JSON.parse(php("echo json_encode(App\\Domain\\Strategy\\Models\\StrategySearch::latest('id')->first()->saved_version_id !== null);")), "saved as the next version");
console.log(bad ? `${bad} failed` : "all checks passed");
await browser.close();
process.exit(bad ? 1 : 0);
