// The Story of a chart rule's trade (no option legs), pressed the way he presses it (owner 30 Dec 2026: "Make this page
// usable … I am seeing each trade why it fails … main thing that is chart is in small area"): a loser, a trade of hours and
// a buy, one after another with ‹ ›; the result, the chart's share of the screen, why it ended, Replay, steps, candle sizes.
// Run: TG_E2E_JOURNEY=chart_trade_story TG_E2E_REDIS=1 … tests/e2e/save_and_backtest.sh   (python3 and redis-server)
// TG_E2E_TRADES=<folder of <signal ms>.json made by builder.story> plays real trades instead (their candles never go in git).
import { chromium } from "playwright-core";
import { existsSync, readdirSync, readFileSync, writeFileSync } from "node:fs";
import { execFileSync } from "node:child_process";

const base = process.env.TG_E2E_BASE, shots = process.env.TG_E2E_SHOTS, tmp = process.env.TG_E2E_TMP, real = process.env.TG_E2E_TRADES;
const php = (code) => execFileSync("php", ["artisan", "tinker", "--execute", code], { encoding: "utf8" }).trim();
let bad = 0;
const check = (ok, what) => { console.log(ok ? "ok  " : "FAIL", what); if (!ok) bad++; };
const trades = real ? readdirSync(real).filter((f) => /^\d+\.json$/.test(f)).sort().map((f) => ({ conf_ms: +f.slice(0, -5), result: JSON.parse(readFileSync(`${real}/${f}`)) }))
    : JSON.parse(execFileSync("python3", ["tests/e2e/chart_trade_stand_in.py"], { encoding: "utf8", maxBuffer: 1 << 26 }));
const lvl = (t, k) => +t.result.story.levels.find((l) => l.kind === k).price;
const list = trades.map((t) => { const s = t.result.story, d = s.side === "short" ? -1 : 1, risk = Math.abs(lvl(t, "entry") - lvl(t, "sl")), gross = (lvl(t, "exit") - lvl(t, "entry")) * d, fee = 0.9;
    writeFileSync(`${tmp}/${t.conf_ms}.json`, JSON.stringify(t.result));
    return { entry_ms: t.conf_ms, conf_ms: t.conf_ms, side: s.side, entry: lvl(t, "entry").toFixed(4), stop: lvl(t, "sl").toFixed(4), exit: lvl(t, "exit").toFixed(4), exit_kind: gross < 0 ? "stop" : "target",
        net_pts: (gross - fee).toFixed(4), r: +((gross - fee) / risk).toFixed(4) }; });
const v = +php(`
    $u = App\\Models\\User::first();
    $s = App\\Domain\\Strategy\\Models\\Strategy::create(['user_id' => $u->id, 'name' => 'London Asia High/Low Sweep Reversal Strategy']);
    $v = App\\Domain\\Strategy\\Models\\StrategyVersion::create(['strategy_id' => $s->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now(), 'ir' => ['name' => 'London Asia High/Low Sweep Reversal Strategy', 'key' => 'k']]);
    foreach (json_decode('${JSON.stringify(list)}', true) as $t) {
        Illuminate\\Support\\Facades\\Redis::set(App\\Domain\\PublicLab\\Services\\BuilderJobs::storyKey($v->id, $t['conf_ms'], 'xau'), file_get_contents('${tmp}/'.$t['conf_ms'].'.json'));
    }
    App\\Domain\\Strategy\\Models\\StrategyTestRun::create(['strategy_version_id' => $v->id, 'market' => 'xau', 'period' => 'all', 'kind' => 'official', 'status' => 'done', 'result' => ['trade_list' => json_decode('${JSON.stringify(list)}', true)], 'requested_by' => $u->id]);
    echo $v->id;`);
const run = php("echo App\\Domain\\Strategy\\Models\\StrategyTestRun::latest('id')->value('id');");
const chrome = [process.env.DESIGN_CHROME, "/opt/pw-browsers/chromium", "/usr/bin/google-chrome", "/usr/bin/chromium"].find((p) => p && existsSync(p));
const browser = await chromium.launch({ executablePath: chrome, args: ["--no-sandbox"] });
const ctx = await browser.newContext({ viewport: { width: 360, height: 691 }, deviceScaleFactor: 2, hasTouch: true });
const page = await ctx.newPage();
page.setDefaultTimeout(9000);
page.on("pageerror", (e) => check(false, `page error: ${e.message}`));
await page.goto(`${base}/login`);
await page.fill("input[type=email]", "e2e@x.test");
await page.fill("input[type=password]", "password");
await Promise.all([page.waitForNavigation(), page.click("button[type=submit]")]);
const shot = async (name) => { if (shots) await page.screenshot({ path: `${shots}/chart-story-${name}.png` }); };
const ready = async () => { await page.waitForSelector("#lab-cover[hidden]", { state: "attached", timeout: 40000 }); await page.waitForTimeout(500); };
const now = () => page.locator("#play-now").textContent();
const sheet = async (s) => { for (let k = 0; k < 3 && await page.locator("#play-sheet").getAttribute("data-state") !== s; k++) await page.click("#ps-pull"); await page.waitForTimeout(150); };
const box = (sel) => page.locator(sel).first().boundingBox();
const seen = () => page.evaluate(() => { const v = chart.timeScale().getVisibleRange(), s = Story.story.steps.filter((x) => x.n), t = (x) => (x.at || x.ms) / 1000 + IST, sec = TFS.find(([n]) => n === S.tf)[1];
    return { start: t(s[0]) + sec > v.from, end: t(s[s.length - 1]) <= v.to + sec, px: chart.timeScale().options().barSpacing, sign: document.querySelector("#storysign:not([hidden])") !== null }; });
const tf = () => page.locator("#lab-tfs [aria-pressed=true]").innerText();

for (const [w, h, name] of [[360, 691, "phone"], [768, 1024, "tablet"], [1024, 768, "tablet sideways"], [1366, 768, "laptop"]]) for (const theme of ["dark", "light"]) {
    await page.setViewportSize({ width: w, height: h });
    await page.goto(`${base}/admin/system/strategy-builder/story/${v}/${list[0].conf_ms}?market=xau&run=${run}`);
    await ready();
    if ((await page.evaluate(() => document.documentElement.dataset.theme)) !== theme) { await page.evaluate(() => window.tgTheme.toggle()); await page.waitForTimeout(300); }
    for (let k = 0; k < list.length; k++) {
        const t = list[k], at = `${name} ${theme} trade ${k + 1}`, head = await page.locator(".tg-play-head").innerText();
        check(head.includes(`${Math.abs(t.r).toFixed(2)}R`) && head.includes(`${k + 1} of ${list.length}`) && head.includes(t.r > 0 ? "TP hit" : "SL hit"), `${at}: the first line says how it ended (${head.split("\n").filter((q) => q.length > 1)[0]})`);
        const c = await box("#chartwrap"), n = await box(w < 864 ? "#ps-pull" : "#play-now"), dock = await box(".tg-play-dock"), s = await seen();
        check(c.height / h > (w < 500 ? 0.68 : 0.75), `${at}: the chart has ${Math.round(c.height / h * 100)}% of the screen's height`);
        check(await page.evaluate(() => document.querySelector('.tg-play-head').offsetHeight <= 45 && document.querySelector('#chartwrap').getBoundingClientRect().top <= 88 && document.querySelector('#chart').getBoundingClientRect().left <= 1), `${at}: one thin line above, the chart edge to edge`);
        check(w >= 864 || (n.y >= c.y + c.height - 1 && n.y + n.height <= dock.y + 1), `${at}: the reason is one line under the chart`);
        check(s.start && s.end && s.px >= 10.5 && !s.sign, `${at}: the whole trade is in sight on ${await tf()}, ${s.px.toFixed(1)} px a candle`);
        check((await now()).includes("Why it ") && (t.r > 0 || /after the SL/i.test(await now())), `${at}: it says why it ended`);
        const body = await page.locator("main").innerText();
        check(body.split("London Asia High/Low Sweep Reversal Strategy").length <= 2, `${at}: the strategy's name at most once`);
        check(!/SETUP|PENDING|FORMING/.test(body), `${at}: no second state beside the card`);
        check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `${at}: nothing sideways`);
        await shot(`${name}-${theme}-${k + 1}`);
        if (k + 1 < list.length) { const was = page.url(); await page.locator('.tg-play-head nav a[aria-label="Trade ' + (k + 2) + '"]').click(); await page.waitForURL((u) => u.href !== was); await ready(); }
    }
}
// the sheet, as a finger does it: pulled to half and full, the chart stays in sight, the height is kept for the next trade
await page.setViewportSize({ width: 360, height: 691 });
await page.goto(`${base}/admin/system/strategy-builder/story/${v}/${list[0].conf_ms}?market=xau&run=${run}`); await ready();
const state = () => page.locator("#play-sheet").getAttribute("data-state");
const drag = async (dy) => { const b = await box("#ps-pull"), x = b.x + b.width / 2, y = b.y + 12; await page.mouse.move(x, y); await page.mouse.down(); for (let k = 1; k <= 8; k++) await page.mouse.move(x, y + dy * k / 8); await page.mouse.up(); await page.waitForTimeout(250); };
check(await state() === "peek" && (await page.locator("#ps-text").innerText()).includes("Why it hit the SL"), "the sheet starts as one line");
const full = (await box("#chartwrap")).height;
await drag(-260); check(await state() === "half" && await page.locator("#play-now li").first().isVisible(), `pulled up: the reason is read (${await state()})`);
const half = (await box("#chartwrap")).height; check(half > 150 && half < full, `and the chart stays in sight above it (${Math.round(half)} of ${Math.round(full)} px)`); await shot("sheet-half");
await drag(-400); check(await state() === "full" && (await box("#chartwrap")).height >= 149, "pulled further: the steps, the chart still there"); await shot("sheet-full");
await page.locator("#play-steps button").first().click(); await page.waitForTimeout(300); check(await state() === "half", "a tapped step gives the chart its room back");
{ const was = page.url(); await page.locator('.tg-play-head nav a').last().click(); await page.waitForURL((u) => u.href !== was); await ready(); } check(await state() === "half", "the next trade opens with the sheet as he left it");
await drag(500); check(await state() === "peek" && Math.abs((await box("#chartwrap")).height - full) < 2, "pushed down: the full chart again");
for (const s of ["half", "full", "peek"]) { await page.click("#ps-pull"); check(await state() === s, `a tap: ${s}`); }
check(await page.evaluate(() => document.scrollingElement.scrollHeight <= innerHeight), "the page itself never scrolls");
await page.setViewportSize({ width: 1366, height: 768 }); await page.waitForTimeout(300);
const w0 = (await box("#chart")).width; await page.click("#ps-panel"); await page.waitForTimeout(300);
check((await box("#chart")).width === 1366 && !(await page.locator("#play-now").isVisible()), `laptop: the panel folds away, the chart takes the whole width (${Math.round(w0)} to 1366)`); await shot("laptop-nopanel");
await page.reload(); await ready(); check(!(await page.locator("#play-now").isVisible()), "and stays folded"); await page.click("#ps-panel"); check(await page.locator("#play-now").isVisible(), "and comes back");
// Replay, twice, on the trade of hours: from the entry on the rule's own candles, the card follows the price
await page.setViewportSize({ width: 360, height: 691 });
await page.goto(`${base}/admin/system/strategy-builder/story/${v}/${list[1].conf_ms}?market=xau&run=${run}`); await ready();
await page.click("#pb-speed"); await page.click("#pb-speed");
for (let k = 0; k < 2; k++) {
    await page.click("#pb-play"); await page.waitForTimeout(2600);
    check(/In the trade [+−]\d+\.\d\dR/.test(await now()) && /to the SL, [\d.]+ to the TP/.test(await now()), `Replay ${k + 1}: the card says the trade so far (${(await now()).replace(/\n/g, " ")})`);
    check(await tf() === "5M" && (await page.locator("#pb-play").innerText()).includes("Pause"), "on the rule's own candles");
    if (!k) await shot("phone-playing");
    await page.click("#pb-play");
    const tr = await box("#play-track"); await page.mouse.click(tr.x + tr.width - 1, tr.y + tr.height / 2); await page.waitForTimeout(200);
    check((await now()).includes("Why it ") && (await page.locator("#pb-play").innerText()).includes("Replay"), "the bar's end: why it ended, Replay again");
}
{ const tr = await box("#play-track"); await page.mouse.click(tr.x + tr.width * 0.6, tr.y + tr.height / 2); await page.waitForTimeout(300); }
const sign = await page.evaluate(() => { const e = document.querySelector("#storysign"), r = e && !e.hidden && e.getBoundingClientRect(), c = document.querySelector("#chart").getBoundingClientRect(), ts = chart.timeScale(); return r ? { clear: r.left >= c.left + ts.width() - 1 && r.top >= c.bottom - ts.height() - 1, text: e.innerText } : null; });
check(sign && sign.clear, `far from the entry on 5M: the way back stands in the corner, off the candles (${sign && sign.text})`);
await shot("phone-corner");
await page.click("#storysign"); await page.waitForTimeout(300);
check((await seen()).start && !(await seen()).sign, "a tap brings the entry back");
for (const s of ["1M", "3M", "15M", "30M", "1H"]) { await page.click(`[data-tf="${s}"]`); check(await tf() === s, `candle size ${s}`); }
await sheet("half"); await page.locator("#play-steps button").first().click(); await page.waitForTimeout(400);
check(/Went (above|below) the level|Closed|Price|level/i.test(await now()), "a step from the list tells what happened then");
await page.click("#pb-next"); check(/In the trade|Went|level/i.test(await now()), "one candle on");
await shot("phone-steps");
check(await (async () => { await page.setViewportSize({ width: 820, height: 1180 }); await page.waitForTimeout(200); return !(await page.locator("#ps-panel").isVisible()) && await page.locator("#ps-pull").isVisible(); })(), "a tablet upright has the sheet, and no panel button that does nothing");
for (const w of [390, 768, 1024, 2560]) { await page.setViewportSize({ width: w, height: 900 }); await page.waitForTimeout(200); check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `nothing sideways at ${w}`); }
await browser.close();
if (bad) { console.error(`${bad} failed`); process.exit(1); }
console.log("chart_trade_story ok");
