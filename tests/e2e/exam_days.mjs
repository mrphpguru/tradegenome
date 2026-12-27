// "Exam days" on a version's page (owner 27 Dec 2026), pressed the way he presses it: ask for the trades twice, wait, read the answer,
// open both trade lists, filter, open a Story, and the backtest numbers stay as they were.
// Run: TG_E2E_JOURNEY=exam_days TG_E2E_VERSIONS=1 … tests/e2e/save_and_backtest.sh
import { chromium } from "playwright-core";
import { existsSync } from "node:fs";
import { execFileSync } from "node:child_process";

const base = process.env.TG_E2E_BASE, shots = process.env.TG_E2E_SHOTS;
const php = (code) => execFileSync("php", ["artisan", "tinker", "--execute", code], { encoding: "utf8" }).trim();
let bad = 0;
const check = (ok, what) => { console.log(ok ? "ok  " : "FAIL", what); if (!ok) bad++; };
php("require base_path('tests/e2e/rule_drafts_seed.php'); require base_path('tests/e2e/exam_days_seed.php');");
const ids = JSON.parse(php("echo json_encode(App\\Domain\\PublicLab\\Models\\LabRuleDraft::where('model','builder')->orderBy('id')->pluck('id'));"));
const chrome = [process.env.DESIGN_CHROME, "/opt/pw-browsers/chromium", "/usr/bin/google-chrome", "/usr/bin/chromium"].find((p) => p && existsSync(p));
const browser = await chromium.launch({ executablePath: chrome, args: ["--no-sandbox"] });
const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 2 });
const page = await ctx.newPage();
page.setDefaultTimeout(9000);
page.on("pageerror", (e) => check(false, `page error: ${e.message}`));
await page.goto(`${base}/login`);
await page.fill("input[type=email]", "e2e@x.test");
await page.fill("input[type=password]", "password");
await Promise.all([page.waitForNavigation(), page.click("button[type=submit]")]);

const box = page.locator("section[aria-labelledby=exam-h]");
const open = (id) => page.goto(`${base}/admin/system/lab-requests?draft=${id}`);
await open(ids[0]);
check(await box.count() === 0, "version 1 sat no exam: nothing about it");
await open(ids[4]);
const numbers = () => page.locator("section[aria-label='Backtest result'], section[aria-label='All versions']").first().innerText();
const was = await numbers();
check(/26 Oct to 24 Dec 2026/.test(await box.innerText()) && /Version 3 made/.test(await box.innerText()), "the dates and both results before any trade is priced");
await page.dblclick("button:text-is('Show every exam trade')");
await page.waitForSelector("text=Pricing each exam trade");
check(php("echo App\\Domain\\Strategy\\Models\\StrategyTestRun::withChanges()->where('kind','exam')->count();") === "2", "pressed twice: one run for each of the two versions");
php("require base_path('tests/e2e/exam_days_seed.php');");
await box.locator("[data-exam] svg .hid").waitFor();
check(/Version 5 (held up|earned|lost)/.test(await box.innerText()) && /Next:/.test(await box.innerText()), "the answer comes by itself: " + (await box.innerText()).split("\n")[2]);
check(was.length > 40 && await numbers() === was, "the backtest numbers did not move");
for (const w of [360, 390, 1366, 2560]) {
    await page.setViewportSize({ width: w, height: w > 1000 ? 900 : 844 });
    await page.waitForTimeout(300);
    const cut = await box.evaluate((b) => [document.documentElement.scrollWidth - innerWidth, [...b.querySelectorAll("td,dd,button,th,p")].filter((e) => e.scrollWidth > e.clientWidth + 1 && !e.querySelector(".sr-only")).map((e) => e.textContent.trim())]);
    check(cut[0] <= 0 && !cut[1].length, `at ${w}: nothing cut or sideways ${JSON.stringify(cut)}`);
    if (shots) await box.screenshot({ path: `${shots}/exam-${w}.png` });
}
await page.setViewportSize({ width: 390, height: 844 });
const [mine, theirs] = [box.locator("button >> nth=0"), box.locator("button >> nth=1")];
await mine.click();
const list = page.locator("[x-show]:visible h3:has-text('exam days')").first();
await list.waitFor();
check(/version 5, exam days/.test(await list.innerText()), "its trades open: " + await list.innerText());
await page.waitForTimeout(400);
if (shots) await page.screenshot({ path: `${shots}/exam-trades.png` });
const story = await page.locator("tr:visible a[target=_blank]").first().getAttribute("href");
await page.locator("button[aria-label=Close]:visible").click();
await page.waitForTimeout(400);
await theirs.click();
await page.waitForFunction(() => [...document.querySelectorAll("h3")].some((h) => h.offsetParent && /version 3, exam days/.test(h.innerText)));
check(true, "version 3's trades open too");
await page.goto(new URL(story, base).href);
check(/Exam days/.test(await page.locator("body").innerText()), "the Story says the trade is from the exam days");
await page.evaluate(() => { document.cookie = "tg_theme=light;path=/"; localStorage.setItem("tg.theme", "light"); });
await open(ids[2]);
await box.locator("[data-exam] svg .hid").waitFor();
check(/Against version 5/.test(await box.innerText()), "version 3 shows the same exam from its side");
if (shots) { await open(ids[4]); await box.locator("[data-exam] svg .hid").waitFor(); await box.screenshot({ path: `${shots}/exam-light-390.png` }); await page.setViewportSize({ width: 1366, height: 900 }); await page.waitForTimeout(300); await page.screenshot({ path: `${shots}/exam-page-1366.png`, fullPage: true }); }

await browser.close();
process.exit(bad ? 1 : 0);
