// The chart's colours from the design tokens (docs/DESIGN_SYSTEM.md S1, F27): the chart library and the canvases need
// real colour values, so they ask here by role — PAL.k("up"), PAL.a("chart-yellow", 0.2) — and get the current theme's
// value. Never a colour written into the drawing code. Loaded first; the theme switch clears the cache.
var PAL = (() => {
  let cache = {};
  const browser = typeof document !== "undefined";
  // outside a browser (the page tests under node): the dark theme's values from design/tokens.json
  const file = !browser && typeof process !== "undefined" && process.env.TG_TOKENS
    ? JSON.parse(process.getBuiltinModule("node:fs").readFileSync(process.env.TG_TOKENS, "utf8")).color.dark : {};
  const k = (name) => {
    if (!(name in cache)) cache[name] = (browser ? getComputedStyle(document.documentElement).getPropertyValue(`--${name}`).trim() : file[name]) || "#888888";
    return cache[name];
  };
  const a = (name, alpha) => {
    const v = k(name), m = /^#([0-9a-f]{6})$/i.exec(v);
    if (!m) return v;
    const [r, g, b] = [0, 2, 4].map((i) => parseInt(m[1].slice(i, i + 2), 16));
    return `rgba(${r},${g},${b},${alpha})`;
  };
  if (browser) {
    window.addEventListener("tg-theme", () => { cache = {}; });
    new MutationObserver(() => { cache = {}; }).observe(document.documentElement, { attributes: true, attributeFilter: ["data-theme"] });
  }
  // a colour table built once (a module's COLOR, a palette): its "@token" entries are read at use, so a theme switch
  // recolours them too
  const live = (obj) => new Proxy(obj, { get: (t, p) => (typeof t[p] === "string" && t[p][0] === "@" ? k(t[p].slice(1)) : t[p]) });
  return { k, a, live, reset() { cache = {}; } };
})();
if (typeof globalThis !== "undefined") globalThis.PAL = PAL;
