// One strategy, all its versions (mockup 128, owner 26 Dec 2026), pressed the way he presses it: the list row, each version,
// the measured changes, the table, change a version, archive one. Run: TG_E2E_JOURNEY=strategy_versions TG_E2E_VERSIONS=1 … tests/e2e/save_and_backtest.sh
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
const ctx = await browser.newContext({ viewport: { width: 390, height: 844 } });
const page = await ctx.newPage();
page.setDefaultTimeout(8000);
page.on("pageerror", (e) => check(false, `page error: ${e.message}`));
await page.goto(`${base}/login`);
await page.fill("input[type=email]", "e2e@x.test");
await page.fill("input[type=password]", "password");
await Promise.all([page.waitForNavigation(), page.click("button[type=submit]")]);

const list = `${base}/admin/system/lab-requests`;
await page.goto(`${list}?q=straddle`);
const row = page.locator("li", { hasText: "NIFTY 50 straddle, intraday" });
check(await row.count() === 1, "the four tests are one row");
check(/4 versions, newest tested today/.test(await row.innerText()) && /version \d (loses least|makes most)/.test(await row.innerText()), "the row names the versions and the one that did best");
if (shots) await page.screenshot({ path: `${shots}/versions-list-390.png` });
await row.locator("a").click();
await page.waitForSelector("section[aria-label='All versions']");
check(page.url().includes(`draft=${ids[3]}`), "the row opens the newest version");
const versions = page.locator("[role=group][aria-label=Versions] button");
const pressed = () => page.locator("[role=group][aria-label=Versions] button[aria-pressed=true]").innerText();
check(await versions.count() === 4 && /Version 4/.test(await pressed()), "four versions, the newest is open");
const text = () => page.locator("section[aria-label='All versions']").innerText();
check(/What you changed from version 3/.test(await text()) && /Start time\s*09:20\s*10:00/.test(await text()) && /Put stop\s*50%\s*34%/.test(await text()), "what changed from version 3");
check(/Against version 3: worse by/.test(await text()), "the difference to version 3");
await page.dblclick("button:text-is('Measure each change')");
await page.waitForFunction(() => /of 4 done/.test(document.querySelector("section[aria-label='All versions']").innerText));
check(/0 of 4 done/.test(await text()), "each change is being tested on its own");
php(`foreach (App\\Domain\\Strategy\\Models\\StrategyTestRun::withChanges()->where('kind', 'change')->where('strategy_version_id', App\\Domain\\PublicLab\\Models\\LabRuleDraft::find(${ids[3]})->strategy_version_id)->get() as $i => $r) { $b = App\\Domain\\Strategy\\Models\\StrategyTestRun::where('strategy_version_id', $r->change['base'])->first()->result; $b['trade_list'] = array_map(fn ($t) => ['net_inr' => $t['net_inr'] - 90 * $i + 60] + $t, $b['trade_list']); app(App\\Domain\\Strategy\\Actions\\RecordTestRun::class)->finish($r, $b); }`);
await page.waitForFunction(() => /Start time 10:00\s*\+₹/.test(document.querySelector("section[aria-label='All versions']").innerText));
check(/They don’t add up/.test(await text()), "the numbers of each change appear by themselves");
for (const n of [1, 2, 3]) {
  await page.click(`[role=group][aria-label=Versions] button:has-text("Version ${n}")`);
  await page.waitForFunction((k) => document.querySelector("[role=group][aria-label=Versions] [aria-pressed=true]").innerText.includes(`Version ${k}`), n);
  const t = await text();
  check(n === 1 ? /What it does/.test(t) && /Month by month/.test(t) : new RegExp(`Against version ${n - 1}: (better|worse) by`).test(t), `version ${n} opens in place`);
}
check(page.url().includes(`draft=${ids[2]}`) && await page.locator("h2:text-is('Version 3 in detail')").count() === 1, "the address and the details follow the version");
await page.reload();
check(/Version 3/.test(await pressed()), "page reopened: the same version");
await page.click("summary:has-text('All four side by side')");
check(/Big-move days \(\d+\)/.test(await text()), "the table opens, with calm and big-move days");
await page.click("a:text-is('Change version 3')");
await page.waitForURL(/strategy-builder/);
check(page.url().includes(`draft=${ids[2]}`), "Change version 3 opens that version in the builder");

for (const theme of ["light", "dark"]) for (const width of [360, 390, 768, 1024, 1366, 2560]) {
  await ctx.addCookies([{ name: "tg_theme", value: theme, url: base }]);
  await page.evaluate((t) => localStorage.setItem("tg.theme", t), theme);
  await page.setViewportSize({ width, height: width < 500 ? 844 : 900 });
  await page.goto(`${list}?draft=${ids[3]}`);
  await page.waitForSelector("section[aria-label='All versions']");
  await page.click("summary:has-text('All four side by side')");
  const over = await page.evaluate(() => [document.documentElement.scrollWidth - innerWidth, [...document.querySelectorAll("[role=group][aria-label=Versions] button, section[aria-label='All versions'] td")].filter((b) => b.scrollWidth > b.clientWidth + 1).length]);
  check(over[0] <= 0 && over[1] === 0, `${theme} ${width}: nothing cut off (${over})`);
  if (shots) await page.screenshot({ path: `${shots}/versions-${theme}-${width}.png`, fullPage: true });
}

await page.setViewportSize({ width: 390, height: 844 });
await page.goto(`${list}?draft=${ids[3]}`);
await page.click("button[aria-label='Archive or delete this strategy']");
await page.click("[role=menuitem]:has-text('Archive version 4')");
await page.waitForSelector("text=Archived.");
check(/3 versions/.test(await page.locator("li", { hasText: "NIFTY 50 straddle, intraday" }).innerText()), "one version archived, three stay together");
await page.click("[role=status] button:has-text('Undo')");
await page.waitForFunction(() => /4 versions/.test(document.body.innerText));
await page.click("button:text-is('Select')");
await page.fill("input[type=search]", "straddle, intraday");
await page.waitForFunction(() => document.querySelectorAll("[role=checkbox]").length === 1);
await page.click("[role=checkbox]");
await page.click("button:text-is('Delete…')");
await page.waitForSelector("dialog[open]");
check(/Delete 4 versions of/.test(await page.locator("dialog[open]").innerText()), "the whole strategy is asked about as one");
await page.click("dialog[open] button:text-is('Cancel')");
await browser.close();
process.exit(bad ? 1 : 0);
