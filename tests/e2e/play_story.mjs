// The Story of an option trade played by hand (mockup 131, owner 27 Dec 2026), pressed the way he presses it: opened from
// a finished test, Play to each step, Go on, a candle on and back on 1M / 3M / 5M / 15M, a step from the list, the time
// bar, All, the next trade, six legs, thin prices, and a rule without option legs. No sideways scroll at four widths.
// Run: TG_E2E_JOURNEY=play_story TG_E2E_REDIS=1 … tests/e2e/save_and_backtest.sh   (needs python3 and redis-server)
// TG_E2E_STORY=<file made by builder.story> plays that one too (a real trade: its prices never go in git).
import { chromium } from "playwright-core";
import { existsSync, readFileSync, writeFileSync } from "node:fs";
import { execFileSync } from "node:child_process";

const base = process.env.TG_E2E_BASE, shots = process.env.TG_E2E_SHOTS, tmp = process.env.TG_E2E_TMP;
const php = (code) => execFileSync("php", ["artisan", "tinker", "--execute", code], { encoding: "utf8" }).trim();
let bad = 0;
const check = (ok, what) => { console.log(ok ? "ok  " : "FAIL", what); if (!ok) bad++; };
const stories = JSON.parse(execFileSync("python3", ["tests/e2e/story_stand_in.py"], { encoding: "utf8", maxBuffer: 1 << 26 }));
if (process.env.TG_E2E_STORY) { const r = JSON.parse(readFileSync(process.env.TG_E2E_STORY)); stories.real = { conf_ms: r.story.play.from_ms, result: r }; }
const names = Object.keys(stories);
names.forEach((n, i) => { stories[n].conf_ms += i; writeFileSync(`${tmp}/${n}.json`, JSON.stringify(stories[n].result)); });
const v = +php(`
    $u = App\\Models\\User::first();
    $s = App\\Domain\\Strategy\\Models\\Strategy::create(['user_id' => $u->id, 'name' => 'NIFTY 50 straddle intraday, each leg']);
    $v = App\\Domain\\Strategy\\Models\\StrategyVersion::create(['strategy_id' => $s->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now(), 'ir' => ['name' => 'NIFTY 50 straddle intraday, each leg', 'key' => 'k']]);
    foreach (${`json_decode('${JSON.stringify(names.map((n) => [n, stories[n].conf_ms]))}', true)`} as [$n, $c]) {
        Illuminate\\Support\\Facades\\Redis::set(App\\Domain\\PublicLab\\Services\\BuilderJobs::storyKey($v->id, $c, 'nifty'), file_get_contents('${tmp}/'.$n.'.json'));
        $list[] = ['entry_ms' => $c, 'conf_ms' => $c, 'side' => 'long', 'net_inr' => 1.0];
    }
    App\\Domain\\Strategy\\Models\\StrategyTestRun::create(['strategy_version_id' => $v->id, 'market' => 'nifty', 'period' => 'all', 'kind' => 'official', 'status' => 'done', 'result' => ['trade_list' => $list], 'requested_by' => $u->id]);
    echo $v->id;`);
const run = php("echo App\\Domain\\Strategy\\Models\\StrategyTestRun::latest('id')->value('id');");
const chrome = [process.env.DESIGN_CHROME, "/opt/pw-browsers/chromium", "/usr/bin/google-chrome", "/usr/bin/chromium"].find((p) => p && existsSync(p));
const browser = await chromium.launch({ executablePath: chrome, args: ["--no-sandbox"] });
const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, hasTouch: true });
const page = await ctx.newPage();
page.setDefaultTimeout(9000);
page.on("pageerror", (e) => check(false, `page error: ${e.message}`));
await page.goto(`${base}/login`);
await page.fill("input[type=email]", "e2e@x.test");
await page.fill("input[type=password]", "password");
await Promise.all([page.waitForNavigation(), page.click("button[type=submit]")]);
const shot = async (name) => { if (shots) await page.evaluate(() => scrollTo(0, 0)); if (shots) await page.screenshot({ path: `${shots}/story-${name}.png` }); };
const now = () => page.locator("#play-now").textContent();
const sheet = async (s) => { for (let k = 0; k < 3 && await page.locator("#play-sheet").getAttribute("data-state") !== s; k++) await page.click("#ps-pull"); await page.waitForTimeout(150); };
const clock = async () => (await now()).match(/\d\d:\d\d/)?.[0];
const open = async (n) => { await page.goto(`${base}/admin/system/strategy-builder/story/${v}/${stories[n].conf_ms}?market=nifty&run=${run}`); await page.waitForSelector("#lab-cover[hidden]", { state: "attached", timeout: 40000 }); await page.waitForTimeout(250); };
const wide = async (what) => { for (const w of [360, 390, 768, 1024, 1366, 2560]) { await page.setViewportSize({ width: w, height: w < 500 ? 844 : 900 }); await page.waitForTimeout(150);
    check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `${what}: nothing sideways at ${w}`); if (w === 1366) await shot(`${what}-1366`); } await page.setViewportSize({ width: 390, height: 844 }); await page.waitForTimeout(500); };
const inr = (t) => +t.replace("−", "-").replace(/[^\d.-]/g, "");

await open("two");
const P = stories.two.result.story.play;
check((await now()).includes(`09:40 You sell the ${P.legs[0].name} and the ${P.legs[1].name}`), "opens on the first step, paused");
check(await page.locator('[data-tf="5M"]').getAttribute("aria-pressed") === "true", "a trade of one day opens on 5 minute candles");
check(await page.locator(".tg-play-row").count() === 3, "a row for each leg and one for the money");
check(/^Sold [\d,]+ call$/.test(await page.locator("#pr0n").innerText()) && /Entry ₹[\d.]+, now ₹[\d.]+/.test(await page.locator("#pr0s").innerText()) && /From strike: [\d,.]+ (away|past) at start, [\d,.]+ (away|past) now/.test(await page.locator("#pr0s").innerText()), "a leg says its strike, entry, price now and how far the strike is");
await shot("start");
// owner 30 Dec 2026: the chart is the main thing; on a phone one row stands under it, the others one tap away
await sheet("peek");
for (const [w, h, most] of [[360, 691, 0.6], [390, 844, 0.65], [768, 1024, 0.45], [1024, 768, 0.45], [1366, 768, 0.45]]) for (const mode of ["dark", "light"]) {
    await page.setViewportSize({ width: w, height: h }); await page.evaluate((m) => { if (document.documentElement.dataset.theme !== m) window.tgTheme.toggle(); scrollTo(0, 0); }, mode); await page.waitForTimeout(400);
    const share = await page.evaluate(() => document.querySelector("#chartwrap").offsetHeight / innerHeight), rows = await page.locator(".tg-play-row:visible").count();
    check(share >= most && rows === (w < 500 ? 0 : 3), `${w}x${h} ${mode}: the chart has ${Math.round(share * 100)}% of the height, ${rows} row(s) under it`);
    await shot(`legs-${w}-${mode}`);
}
await page.setViewportSize({ width: 390, height: 844 }); await page.evaluate(() => { if (document.documentElement.dataset.theme !== "dark") window.tgTheme.toggle(); }); await page.waitForTimeout(400);
await page.click('[data-pick="0"]'); await page.waitForTimeout(200);
check(await page.locator("#pr0c").isVisible() && !(await page.locator("#prmc").isVisible()) && await page.evaluate(() => document.querySelector("#pr0c").width > 100), "a tap on a leg puts that leg under the candles");
await shot("leg-picked"); await page.click('[data-pick="0"]'); check(!(await page.locator("#pr0c").isVisible()), "a second tap gives the candles its room back"); await page.click('[data-pick="m"]'); await sheet("half");
await page.click("#pb-speed"); await page.click("#pb-speed");
for (const s of P.steps.slice(1)) {
    await page.click("#pb-play");
    await page.waitForFunction((t) => document.querySelector("#play-now").textContent.includes(t), `${s.when} ${s.title}`, { timeout: 60000 });
    check(!(await page.locator("#pb-play").innerText()).includes("Pause"), `Play waits at step ${s.n}: ${s.title}`);
    if (s.n === 2) await shot("stop");
}
check((await now()).includes("The trade is over"), "the end says the result");
check(inr(await page.locator("#prmv").innerText()) === Math.round(P.net) && inr(await page.locator("#play-sum tr:last-child td:last-child").innerText()) === Math.round(P.net), "the money row and the table end on the test's own result");
await shot("end");
check((await page.locator("#pb-play").innerText()).includes("Again") && await page.locator("#pb-next").isDisabled(), "at the end: Again, no candle on");
await page.click("#pb-speed"); await page.click("#pb-speed");
await page.click("#pb-play"); await page.waitForTimeout(500); await page.click("#pb-play");
const paused = await clock(); await page.waitForTimeout(400);
check(paused === await clock() && paused < "10:30", "Again starts over and Pause holds the clock");
for (const [tf, a, b] of [["1M", "09:41", "09:42"], ["3M", "09:42", "09:45"], ["5M", "09:45", "09:50"], ["15M", "09:45", "10:00"]]) {
    await page.click('#play-steps button >> nth=0');
    await page.click(`[data-tf="${tf}"]`);
    await page.click("#pb-next"); const x = await clock();
    await page.click("#pb-next"); const y = await clock();
    check(x === a && y === b, `${tf}: one candle on is ${a}, then ${b} (${x}, ${y})`);
    await page.click("#pb-back");
    check(await clock() === a, `${tf}: one candle back`);
}
await page.click('[data-tf="5M"]');
await page.click('#play-steps button >> nth=2');
check((await now()).includes(P.steps[2].title), "a step from the list");
await page.click("#pb-step");
check((await now()).includes(P.steps[1].title), "the step before");
await page.click("#pb-next");
check((await page.locator("#pr0s").innerText() + await page.locator("#pr1s").innerText()).includes(", again at ₹"), "a closed leg says what it waits for");
check(/Entry ₹[\d.]+, exit ₹[\d.]+ at \d\d:\d\d/.test(await page.locator("#play-rows").textContent()) && (await page.locator("#play-rows").textContent()).includes("at close"), "a closed leg says entry, exit, when and how far the strike was");
await shot("waiting");
await page.evaluate(() => window.tgTheme.toggle()); await page.waitForTimeout(300);
await shot("waiting-light");
await page.evaluate(() => window.tgTheme.toggle()); await page.waitForTimeout(300);
const bar = await page.locator("#play-track").boundingBox();
await page.mouse.click(bar.x + bar.width * 0.9, bar.y + bar.height / 2);
check((await clock()) > "13:00", "the time bar moves the clock");
await page.click("#pb-all"); check(await page.locator("#pb-all").getAttribute("aria-pressed") === "true", "All shows the whole trade"); await shot("all"); await page.click("#pb-all");
await page.evaluate(() => scrollTo(0, 0));
check(await page.evaluate(() => document.querySelector("#prmc").getBoundingClientRect().bottom <= document.querySelector(".tg-play-dock").getBoundingClientRect().top + 1), `candles (${await page.evaluate(() => Math.round(document.querySelector("#prmc").getBoundingClientRect().bottom - document.querySelector(".tg-play-dock").getBoundingClientRect().top))} px over), legs, money and keys on one phone screen`);
check(!(await page.locator("#play-days").isVisible()), "a trade of one day has no day list");
await wide("two");
await page.evaluate(() => scrollTo(0, 0));
check(await page.evaluate(() => Math.abs(document.querySelector(".tg-play-dock").getBoundingClientRect().bottom - innerHeight) < 2), "the play keys stay at the bottom of the screen");
await page.click("#play-more summary");
check((await page.locator("#storypanel").innerText()).includes("Every stored price"), "the detail keeps every stored price");
const was = page.url();
await page.locator('.tg-play-head nav a').first().click(); await page.waitForURL((u) => u.href !== was);
check(page.url() !== was, "the trade beside it opens");
await open("six");
check((await now()).includes("You open 6 legs") && await page.locator(".tg-play-row").count() === 7, "six legs, a short row each");
await page.locator("#play-steps button").last().click();
check(inr(await page.locator("#prmv").innerText()) === Math.round(stories.six.result.story.play.net), "six legs: the same result as the test");
await page.click("#pb-step"); await wide("six"); await shot("six");
// prices stored some seconds into the minute, as our recorder does: every press moves the clock a candle, never less
const mins = (t) => +t.slice(0, 2) * 60 + +t.slice(3);
const walk = async (what) => { for (const tf of ["3M", "5M", "15M"]) {
    await page.click('#play-steps button >> nth=0'); await page.click(`[data-tf="${tf}"]`);
    const seen = [await clock()]; for (let k = 0; k < 9 && await page.locator("#pb-next").isEnabled(); k++) { await page.click("#pb-next"); seen.push(await clock()); }
    check(seen.length > 3 && seen.every((t, k) => !k || mins(t) > mins(seen[k - 1])), `${what} ${tf}: the clock moves on every press (${seen.join(" ")})`);
    const back = [seen[seen.length - 1]]; for (let k = 0; k < 4; k++) { await page.click("#pb-back"); back.push(await clock()); }
    check(back.every((t, k) => !k || mins(t) < mins(back[k - 1])), `${what} ${tf}: and back on every press (${back.join(" ")})`);
} await page.click('[data-tf="5M"]'); };
await open("thin"); await walk("thin prices");
check(await page.evaluate(() => document.querySelector(".tg-play-head").offsetHeight <= 48), "a long name keeps to one line");
check(await page.evaluate(() => { const d = document.createElement("div"); d.innerHTML = '<div><div class="tg-marquee">NIFTY 26,000</div></div>'; document.querySelector("header").append(d); const h = d.offsetHeight; d.remove(); return h === 0; }), "the price strip leaves the phone screen to the trade");
check((await page.locator("#play-key").innerText()).includes("stored about every 5 minutes"), "thin prices are said");
await open("plain");
check(!(await page.locator("#play-rows .tg-play-row").count()) && (await now()).length > 20, "a rule without option legs: no leg rows, its own steps");
await page.click("#pb-play"); await page.waitForTimeout(400); await page.click("#pb-play"); await page.click("#pb-next"); // it opens on its end since 30 Dec: chart_trade_story.mjs
check(await page.locator("#play-steps button").count() >= 3, "and its steps under it");
await wide("plain"); await shot("plain");
await open("held"); const H = stories.held.result.story.play; // held for two weeks: it opens, says its days and ends on the test's result
check((await now()).includes("14 Dec") && /A long trade: the legs are shown about every \d+ minutes/.test(await page.locator("#play-key").innerText()), "a trade held over weeks opens and says how it is drawn");
await shot("held-start");
await page.locator("#play-steps button").last().click();
check((await now()).includes("28 Dec") && inr(await page.locator("#prmv").innerText()) === Math.round(H.net), "it ends the day before expiry on the test's own result");
await page.click("#play-days summary"); // day by day with each week's total (mockup 134 v3)
const dayRows = page.locator("#play-days button"), dayInr = (await dayRows.locator("> :last-child").allInnerTexts()).map(inr);
check(await dayRows.count() > 5 && Math.abs(dayInr.reduce((x, y) => x + y, 0) - H.net) <= dayInr.length && await page.locator("#play-days h3").count() >= 2, `the days add up to the result (${dayInr.length} days, ${Math.round(dayInr.reduce((x, y) => x + y, 0))} of ${Math.round(H.net)})`);
check((await dayRows.last().innerText()).includes("Trade over") && (await dayRows.first().innerText()).includes("Sold"), "the first day says what was sold, the last that the trade is over");
if (shots) await page.locator("#play-days").screenshot({ path: `${shots}/story-days.png` });
await dayRows.nth(3).click();
check(!(await now()).includes("The trade is over") && await page.locator("#play-days button.later").count() > 0, "a tap on a day goes to it, later days are faded");
await page.locator("#play-steps button").last().click();
await page.click("#pb-all"); await wide("held"); await shot("held-end"); await page.click("#pb-all");
const t0 = Date.now(); for (let k = 0; k < 10; k++) await page.click("#pb-back"); check(Date.now() - t0 < 4000, `ten candles back in ${Date.now() - t0} ms`);
await page.goto(`${base}/admin/system/strategy-builder/story/${v}/${stories.gone.conf_ms}?market=nifty&run=${run}`);
await page.waitForFunction(() => document.querySelector("#play-now").textContent.includes("No trade of this rule"));
check(!(await page.locator("body").innerText()).includes("Making this trade"), "a story that can't be made says why and stops waiting");
if (stories.real) {
    await open("real"); const R = stories.real.result.story.play;
    await walk("real trade");
    for (const s of R.steps) { await page.locator("#play-steps button").nth(s.n - 1).click(); await page.evaluate(() => scrollTo(0, 0)); await page.waitForTimeout(500); await shot(`real-${s.n}`); }
    check(inr(await page.locator("#prmv").innerText()) === Math.round(R.net), `the real trade ends on ${R.net}`);
    await page.click("#pb-back"); await page.click("#pb-back"); await wide("real");
}
await browser.close();
if (bad) { console.error(`${bad} failed`); process.exit(1); }
console.log("play_story ok");
