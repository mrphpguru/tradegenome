// DS2 · the visual checks (docs/DESIGN_SYSTEM.md S7, S8): each page at four widths in both themes. Reads its plan as
// JSON on stdin (from design/check.py), writes screenshots and report.json to the plan's out folder.
import { chromium } from "playwright-core";
import { readFileSync, writeFileSync, mkdirSync } from "node:fs";

const plan = JSON.parse(readFileSync(0, "utf8"));
mkdirSync(plan.out, { recursive: true });
const browser = await chromium.launch({ executablePath: plan.chrome, args: ["--no-sandbox"] });
const results = [];

function pageChecks(o) {
  const out = [], W = innerWidth, H = innerHeight, de = document.documentElement;
  const key = (el) => (el.tagName.toLowerCase() + (el.id ? "#" + el.id : "") + (el.classList.length ? "." + [...el.classList].slice(0, 2).join(".") : "")) + ' "' + (el.textContent || "").trim().replace(/\s+/g, " ").slice(0, 40).replace(/\d/g, "#") + '"';  // digits masked: live prices must not look like new faults
  // [data-nocheck]: a record that shows old colours on purpose (the gallery's DS5 comparison)
  const shown = (el) => { if (el.closest && el.closest("[data-nocheck]")) return false; if (el.checkVisibility && !el.checkVisibility({ contentVisibilityAuto: true, opacityProperty: true, visibilityProperty: true })) return false; const s = getComputedStyle(el); if (s.visibility === "hidden" || s.display === "none" || +s.opacity === 0) return false; const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0; };
  // inside a box that scrolls sideways (a wide table) or a fixed / sticky layer (bars over the page): not a fault there
  const inScroller = (el) => { for (let e = el.parentElement; e && e !== document.body; e = e.parentElement) { const x = getComputedStyle(e).overflowX; if (x === "auto" || x === "scroll") return true; } return false; };
  const layer = (el) => { for (let e = el; e && e !== document.body; e = e.parentElement) { const p = getComputedStyle(e).position; if (p === "fixed" || p === "sticky") return e; } return null; };
  if (de.scrollWidth > W + 1) out.push({ kind: "sideways-scroll", what: `page is ${de.scrollWidth}px wide in ${W}px` });
  if (o.noScroll) { const sc = document.scrollingElement; if (sc.scrollHeight > H + 1) out.push({ kind: "page-scroll", what: `chart screen scrolls: ${sc.scrollHeight}px in ${H}px` }); }
  const texts = [...document.querySelectorAll("body *")].filter((el) => [...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim()) && shown(el));
  for (const el of texts) {
    const s = getComputedStyle(el), r = el.getBoundingClientRect();
    const clamped = s.webkitLineClamp && s.webkitLineClamp !== "none";  // "…" after N lines: cut on purpose
    if (el.scrollWidth > el.clientWidth + 1 && ["hidden", "clip"].includes(s.overflowX) && s.textOverflow !== "ellipsis" && !clamped) out.push({ kind: "clipped-text", what: key(el) });
    if (r.right > W + 1 && !layer(el) && !inScroller(el)) out.push({ kind: "off-screen", what: key(el) });
  }
  const boxes = texts.filter((el) => !el.closest("[data-tip],.toast,.tg-tip,svg,canvas")).map((el) => {
    const range = document.createRange(); range.selectNodeContents(el);
    let clip = { left: -1e9, top: -1e9, right: 1e9, bottom: 1e9 };  // what a scroller or a clipped box lets show
    for (let e = el; e && e !== document.body; e = e.parentElement) { const st = getComputedStyle(e); if (st.overflowX !== "visible" || st.overflowY !== "visible") { const b = e.getBoundingClientRect(); clip = { left: Math.max(clip.left, b.left), top: Math.max(clip.top, b.top), right: Math.min(clip.right, b.right), bottom: Math.min(clip.bottom, b.bottom) }; } }
    const rs = [...range.getClientRects()].map((q) => ({ left: Math.max(q.left, clip.left), top: Math.max(q.top, clip.top), right: Math.min(q.right, clip.right), bottom: Math.min(q.bottom, clip.bottom) })).filter((q) => q.right > q.left && q.bottom > q.top);
    return { el, rs, layer: layer(el) };
  });
  const seen = new Set(), uniq = (list) => { const m = new Map(); list.forEach((i) => m.set(i.kind + i.what, i)); return [...m.values()]; };
  for (let i = 0; i < boxes.length && out.length < 400; i++) for (let j = i + 1; j < boxes.length; j++) {
    const a = boxes[i], b = boxes[j];
    if (a.el.contains(b.el) || b.el.contains(a.el) || a.layer !== b.layer) continue;
    const hit = a.rs.some((p) => b.rs.some((q) => Math.min(p.right, q.right) - Math.max(p.left, q.left) > 3 && Math.min(p.bottom, q.bottom) - Math.max(p.top, q.top) > 3));
    if (hit) { const k = key(a.el) + " × " + key(b.el); if (!seen.has(k)) { seen.add(k); out.push({ kind: "overlap", what: k }); } }
  }
  // any colour the browser computes (rgb, oklab, oklch, color-mix …) → its sRGB pixel, through a 1 × 1 canvas
  const cv = document.createElement("canvas"); cv.width = cv.height = 1; const cx = cv.getContext("2d", { willReadFrequently: true }), seen2 = new Map();
  const rgb = (c) => {
    if (!c) return null;
    if (seen2.has(c)) return seen2.get(c);
    const m = c.match(/^rgba?\(([^)]+)\)$/);
    let out;
    if (m) { const v = m[1].split(/[ ,/]+/).filter(Boolean).map(Number); out = { r: v[0], g: v[1], b: v[2], a: v.length > 3 ? v[3] : 1 }; }
    else { cx.clearRect(0, 0, 1, 1); cx.fillStyle = "#000"; cx.fillStyle = c; cx.fillRect(0, 0, 1, 1); const d = cx.getImageData(0, 0, 1, 1).data; out = { r: d[0], g: d[1], b: d[2], a: d[3] / 255 }; }
    seen2.set(c, out); return out;
  };
  const lum = ({ r, g, b }) => [r, g, b].map((x) => x / 255).map((x) => (x <= 0.03928 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4)).reduce((t, x, i) => t + x * [0.2126, 0.7152, 0.0722][i], 0);
  const bgOf = (el) => { for (let e = el; e; e = e.parentElement) { const s = getComputedStyle(e); if (s.backgroundImage !== "none") return null; const c = rgb(s.backgroundColor); if (c && c.a > 0.9) return c; } return rgb(getComputedStyle(document.body).backgroundColor); };
  for (const el of texts) {
    const s = getComputedStyle(el), fg = rgb(s.color), bg = bgOf(el); if (!fg || !bg || fg.a < 0.9) continue;
    const [x, y] = [lum(fg), lum(bg)].sort((p, q) => q - p), ratio = (x + 0.05) / (y + 0.05);
    const big = parseFloat(s.fontSize) >= 24 || (parseFloat(s.fontSize) >= 18.66 && +s.fontWeight >= 700);
    const tag = el.tagName.toLowerCase() + (el.classList.length ? "." + [...el.classList].slice(0, 2).join(".") : "");
    if (ratio < (big ? 3 : 4.5)) out.push({ kind: "contrast", what: `${tag}: ${s.color} on rgb(${bg.r}, ${bg.g}, ${bg.b})`, detail: `${ratio.toFixed(2)}:1 "${(el.textContent || "").trim().slice(0, 30)}"` });
  }
  const nav = performance.getEntriesByType("navigation")[0];
  const res = performance.getEntriesByType("resource").filter((e) => /\.(js|css)(\?|$)/.test(e.name) || ["script", "link", "css"].includes(e.initiatorType));
  const kb = Math.round(res.filter((e) => !/fonts\.(googleapis|gstatic)/.test(e.name)).reduce((t, e) => t + (e.encodedBodySize || 0), 0) / 1024);
  const inline = Math.round([...document.querySelectorAll("script:not([src]),style")].reduce((t, e) => t + e.textContent.length, 0) / 1024);
  return { issues: uniq(out), timing: { ready_ms: Math.round(nav ? nav.domContentLoadedEventEnd : 0), load_ms: Math.round(nav ? nav.loadEventEnd : 0), js_css_kb: kb + inline } };
}

// A pop-up, sheet or drawer, open on its own: its parts past its own edge, clipped text inside it, sideways scroll
function popupChecks(id) {
  const el = document.getElementById(id); if (!el) return [];
  const panel = el.querySelector(".mspanel") || (el.classList.contains("tg-sheet") ? el.firstElementChild : el);
  if (!panel || !panel.offsetHeight) return [{ kind: "popup-empty", what: `#${id} did not show` }];
  const pr = panel.getBoundingClientRect(), out = [];
  const key = (e) => e.tagName.toLowerCase() + (e.id ? "#" + e.id : "") + (typeof e.className === "string" && e.className ? "." + e.className.split(" ")[0] : "");
  for (const e of panel.querySelectorAll("*")) {
    const r = e.getBoundingClientRect(); if (!r.width || !r.height || getComputedStyle(e).visibility === "hidden") continue;
    let scroller = false; for (let a = e.parentElement; a && a !== panel; a = a.parentElement) { const x = getComputedStyle(a).overflowX; if (x === "auto" || x === "scroll" || x === "hidden") { scroller = true; break; } }
    if (!scroller && (r.right > pr.right + 1 || r.left < pr.left - 1)) out.push({ kind: "popup-overflow", what: `#${id}: ${key(e)} past its edge` });
  }
  if (pr.right > innerWidth + 1 || pr.left < -1) out.push({ kind: "popup-overflow", what: `#${id} wider than the screen` });
  if (document.documentElement.scrollWidth > innerWidth + 1) out.push({ kind: "sideways-scroll", what: `with #${id} open` });
  return out;
}

// sign in once for the pages behind the login (plan.login: the seed check user), then reuse the session
let signedIn = null;
if (plan.login && plan.pages.some((p) => p.login)) {
  const ctx = await browser.newContext(); const p = await ctx.newPage();
  try {
    await p.goto(plan.base + plan.login.path, { timeout: 45000 }); await p.fill(plan.login.email_field, plan.login.email); await p.fill(plan.login.password_field, plan.login.password);
    await p.click(plan.login.submit); await p.waitForURL((u) => !String(u).includes(plan.login.path), { timeout: 45000 });
    signedIn = await ctx.storageState();
  } catch (e) { process.stderr.write(`sign-in failed: ${e.message.split("\n")[0]}\n`); }
  await ctx.close();
}

for (const pg of plan.pages) for (const sz of plan.sizes) for (const theme of plan.themes) {
  const ctx = await browser.newContext({ viewport: { width: sz.w, height: sz.h }, deviceScaleFactor: 1, ...(pg.login && signedIn ? { storageState: signedIn } : {}) });
  await ctx.addInitScript((t) => { try { localStorage.setItem("tg.theme", t); } catch (e) { /* none */ } }, theme);
  const page = await ctx.newPage(), errors = [];
  page.on("pageerror", (e) => errors.push(e.message)); page.on("console", (m) => m.type() === "error" && errors.push(m.text()));
  const shot = `${pg.id}-${sz.id}-${theme}.png`;
  let r = { page: pg.id, size: sz.id, theme, shot, issues: [], timing: {}, errors, popups: [] };
  try {
    if (pg.login && !signedIn) throw new Error("not signed in (the check user)");
    await page.goto(plan.base + pg.path, { waitUntil: "load", timeout: 45000 });
    await page.waitForTimeout(plan.settle_ms);
    Object.assign(r, await page.evaluate(pageChecks, { noScroll: !!pg.no_scroll }));
    r.popups = [];
    await page.screenshot({ path: `${plan.out}/${shot}`, timeout: 60000 });
    // the opened-up pass: every fold-out open, then each pop-up / sheet / drawer on its own
    const have = new Set(r.issues.map((i) => i.kind + i.what));
    // fold-outs that open in place are opened together; those that open over the page (their content is absolute /
    // fixed: the ⓘ box, a settings pop-over) are pop-overs and are checked one at a time below
    const popovers = await page.evaluate(() => {
      const over = [];
      let n = 0;
      for (const d of document.querySelectorAll("details:not([open])")) {
        d.open = true;
        const body = [...d.children].find((c) => c.tagName !== "SUMMARY");
        const pos = body ? getComputedStyle(body).position : "static";
        if (pos === "absolute" || pos === "fixed") { d.open = false; if (!d.id) d.id = `tg-check-pop-${n++}`; over.push(d.id); }
      }
      return over;
    });
    const folded = await page.evaluate(() => document.querySelectorAll("details[open]").length);
    if (folded) {
      await page.waitForTimeout(250);
      const again = await page.evaluate(pageChecks, { noScroll: !!pg.no_scroll });
      for (const i of again.issues) if (!have.has(i.kind + i.what)) r.issues.push({ ...i, what: `[fold-outs open] ${i.what}` });
      await page.evaluate(() => document.querySelectorAll("details[open]").forEach((x) => (x.open = false)));
    }
    for (const id of popovers) {  // pop-overs: open alone, checked like a pop-up (its own edges, the screen)
      const found = await page.evaluate((id) => {
        const d = document.getElementById(id); d.open = true;
        const body = [...d.children].find((c) => c.tagName !== "SUMMARY"), r = body.getBoundingClientRect(), out = [];
        if (r.right > innerWidth + 1 || r.left < -1 || r.bottom > innerHeight + 1 && getComputedStyle(body).position === "fixed") out.push({ kind: "popup-overflow", what: `pop-over in ${d.className || d.id} past the screen` });
        if (document.documentElement.scrollWidth > innerWidth + 1) out.push({ kind: "sideways-scroll", what: `with a pop-over open (${d.className || d.id})` });
        d.open = false; return out;
      }, id);
      r.issues.push(...found);
    }
    const ids = await page.evaluate(() => [...document.querySelectorAll(".msheet[id], .tg-sheet[id], aside.drawer[id]")].map((e) => e.id));
    for (const id of ids) {
      await page.evaluate(([id, opener]) => {
        const el = document.getElementById(id);
        try { if (opener && typeof window[opener] === "function") window[opener](); else if (el.classList.contains("drawer") && typeof openDrawer === "function") openDrawer(id); else el.hidden = false; } catch (e) { el.hidden = false; }
        if (el.hidden) el.hidden = false;
      }, [id, (pg.openers || {})[id] || null]);
      await page.waitForTimeout(400);
      const found = await page.evaluate(popupChecks, id);
      r.popups.push(id);
      if (found.length) { r.issues.push(...found); await page.screenshot({ path: `${plan.out}/${pg.id}-${id}-${sz.id}-${theme}.png`, timeout: 60000 }).catch(() => {}); }
      await page.evaluate((id) => { const el = document.getElementById(id); el.hidden = true; document.body.classList.remove("drawer-open"); }, id);
    }
  } catch (e) { r.issues.push({ kind: "failed-to-open", what: String(e.message).split("\n")[0] }); }
  r.errors = [...new Set(errors)].slice(0, 10);
  results.push(r); process.stderr.write(`${pg.id} ${sz.id} ${theme}: ${r.issues.length} issues, ${r.popups.length} pop-ups opened\n`);
  await ctx.close();
}
await browser.close();
writeFileSync(`${plan.out}/report.json`, JSON.stringify({ at: new Date().toISOString(), base_hidden: true, results }, null, 1));
