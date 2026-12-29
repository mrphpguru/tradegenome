// Stand-in for the T40's viewer server: stored prices of the owner's own trades, nothing live, nothing sent anywhere.
(() => {
  const SELECTOR = {"entry_tfs": ["1M", "3M", "5M", "15M"], "exit_tfs": ["1M", "3M", "5M", "15M"], "styles": ["scalping", "intraday", "swing"], "defaults": {"scalping": {"entry": "1M", "exit": "1M"}, "intraday": {"entry": "3M", "exit": "5M"}, "swing": {"entry": "5M", "exit": "15M"}}, "default_style": "intraday", "confirmations": ["BOS", "CHoCH", "MSS"], "default_confirmations": ["MSS", "BOS"], "primary_alignment": ["4H", "1H", "15M"], "note": "Configurable starting defaults, not claims of profitability. Display only: no orders, no automatic execution.", "struct_versions": ["struct-0.1", "struct-0.2"], "default_struct": "struct-0.1"};
  const K = "m134.pick", IST = 19800;
  let pick; try { pick = sessionStorage.getItem(K); } catch { /* fine */ }
  const P = window.PICK = { straddle: ["nifty", "v69"], rsi: ["nifty", "rsi"], natgas: ["natgas", "v78"], hybrid: ["hybrid", "hyb"], months: ["months", "m173"] }[window.FORCE || pick] ? (window.FORCE || pick) : "straddle";
  window.setPick = (p) => { try { sessionStorage.setItem(K, p); } catch { /* fine */ } location.reload(); };
  const [MK, SID] = { straddle: ["nifty", "v69"], rsi: ["nifty", "rsi"], natgas: ["natgas", "v78"], hybrid: ["hybrid", "hyb"], months: ["months", "m173"] }[P];
  window.STORY_ID = SID;
  // the page's clock stands at the moment the prices were stored (28 Dec 2026, 14:50 IST)
  const RD = Date, T0 = 1798449618826, B0 = RD.now(), clk = () => T0 + Math.min(RD.now() - B0, 5000);
  window.Date = new Proxy(RD, { construct: (T, a) => (a.length ? new T(...a) : new T(clk())), apply: () => new RD(clk()).toString(), get: (T, k) => (k === "now" ? clk : Reflect.get(T, k)) });
  const VIEW = (() => { try { return sessionStorage.getItem("m134.view") || "story"; } catch { return "story"; } })();
  window.__Q = VIEW === "story" ? `?mode=replay&story=${SID}` : MK === "nifty" ? `?mode=live&view=${VIEW}` : `?mode=replay&view=${VIEW}`;
  const real = window.fetch.bind(window), D = real(window.TODAY ? "today.json" : `${MK}.json`).then((r) => r.json());
  window.DATA = D;
  // say it on the page when it is still loading or could not load
  const say = (t) => { let e = document.getElementById("ldnote"); if (!t) return e && e.remove(); if (!e) { e = document.createElement("div"); e.id = "ldnote"; e.style.cssText = "position:fixed;left:50%;top:45%;transform:translate(-50%,-50%);z-index:99;padding:12px 18px;border-radius:10px;font:600 14px Geist,sans-serif;background:var(--s2);color:var(--ink);border:1px solid var(--rule-2);max-width:80vw;text-align:center"; document.body.append(e); } e.textContent = t; };
  addEventListener("DOMContentLoaded", () => { say("Loading the prices…"); D.then(() => say(""), (e) => say("The prices could not load: " + e.message)); });
  addEventListener("error", (e) => { if (e.message) say("This page stopped: " + e.message); });
  const SEC = { "1M": 60, "3M": 180, "5M": 300, "15M": 900, "1H": 3600, "4H": 14400, "1D": 86400 };
  const istDay = (s) => new Date((s + IST) * 1000).toISOString().slice(0, 10);
  let agg = null;
  const build = (d) => {
    if (agg) return agg;
    agg = {};
    const m = d.m1.map((x) => [x[0] / 1000, x[1], x[2], x[3], x[4]]), open = MK !== "natgas" ? 9.25 * 3600 : 9 * 3600;
    const src = m.filter((x) => MK === "natgas" || ((x[0] + IST) % 86400 >= open && (x[0] + IST) % 86400 < 15.5 * 3600));
    const close = MK !== "natgas" ? 15.5 * 3600 : 23.5 * 3600;
    for (const [n, s] of Object.entries(SEC)) {
      const o = new Map(), rows = (s >= 3600 || !src.length) && d.h1.length ? [...d.h1.map((x) => [x[0] / 1000, ...x.slice(1)]).filter((x) => !src.length || x[0] < src[0][0]), ...src] : src;
      for (const x of rows) {
        const loc = x[0] + IST, day0 = loc - (loc % 86400), k = day0 + open + Math.floor((loc - day0 - open) / s) * s - IST, e = Math.min(k + s, day0 + Math.max(close, loc - day0 + 60) - IST), q = o.get(k);
        if (q) { q.h = Math.max(q.h, x[2]); q.l = Math.min(q.l, x[3]); q.c = x[4]; q.ct = Math.max(q.ct, e); } else o.set(k, { t: k, ct: e, o: x[1], h: x[2], l: x[3], c: x[4] });
      }
      agg[n] = [...o.values()].map((q) => ({ t: q.t, ct: q.ct, o: String(q.o), h: String(q.h), l: String(q.l), c: String(q.c), v: null }));
    }
    return agg;
  };
  const empty = { status: "ready", error: null };
  const dayOf = (d, date) => {
    const start = Date.parse(date + "T00:00:00Z") / 1000, end = start + 86400, b = build(d), bars = {};
    for (const n in b) bars[n] = b[n].filter((x) => x.t < end);
    return { date, start, end, bars, facts: [], events: [], pools: [], regime: [], zones: [], mtf: { status: "off" }, zones01: { status: "off" } };
  };
  const meta = (d) => {
    const r = structuredClone(d.meta), days = [...new Set([...d.m1, ...(d.m1.length ? [] : d.h1)].map((x) => new Date(x[0]).toISOString().slice(0, 10)))].sort();
    if (MK === "natgas") Object.assign(r.instrument, { key: "natgas_mcx", name: "Natural gas mini (MCX)", label: "MCX · Natural gas", venue: "mcx", display_decimals: 1, tick: "0.1", feed_pair: "" });
    return { ...r, data_days: days, review_days: [], reviews: {}, live: { ...r.live, enabled: MK === "nifty", gated_last_day: "2026-12-27" } };
  };
  const ready = new Promise((r) => (document.readyState === "loading" ? document.addEventListener("DOMContentLoaded", r) : r()));
  const answer = async (u) => {
    await ready; const d = await D, p = u.pathname.replace(/^.*(?=\/api\/)/, "");
    if (p === "/api/meta") return meta(d);
    if (p === "/api/day" || p === "/api/live/day") return dayOf(d, u.searchParams.get("date"));
    if (p === "/api/story") { const s = d.stories[u.searchParams.get("id")]; return s ? { story: s, notes: [] } : { error: "not in this picture" }; }
    if (p === "/api/rsi5232/now") return d.now || { error: "none" };
    if (p === "/api/live/view") return MK === "nifty" ? { ...d.view, token: "t1" } : { error: "stored" };
    if (p === "/api/coach") return window.COACH_ANSWER ? window.COACH_ANSWER(d) : d.coach;
    if (p === "/api/today") return d;
    if (p === "/api/coach/others") return { markets: window.OTHERS || [] };
    if (p === "/api/alerts") return { settings: {}, alerts: [], fired: [], trades: [], levels: [], telegram: false };
    if (p === "/api/markets") return { markets: window.MARKETS || [] };
    if (p === "/api/live/status") return (d.view || {}).status || { state: "OFFLINE" };
    if (p === "/api/entryzones") return { status: "off" };
    return { error: "not in this picture" };
  };
  window.fetch = (u, o) => {
    const s = String(u && u.url ? u.url : u);
    if (!/\/api\//.test(s)) return real(u, o);
    return answer(new URL(s, "http://x/")).then((j) => { if (j && j.error) (window.MISS = window.MISS || []).push(s); return new Response(JSON.stringify(j), { status: j && j.error ? 404 : 200, headers: { "Content-Type": "application/json" } }); });
  };
})();
