// One app (owner 19 Nov 2026): every Sentinel page works both inside the app (one address, each service under its
// path, e.g. /s/gold/) and on its own local port. APP_MAP is served with this file from config/app_map.json
// (bots/tradegenome_sentinel/appmap.py); nothing here knows a host or a port.
//   AppLinks.at(port, rest)  the address of another page: its app path inside the app, its port outside it
//   AppLinks.rehost(url)     a server-made link to a local port (http://127.0.0.1:<port>/…) for this browser
//   AppLinks.inApp / base    on an app path / the page's own folder ("/s/gold"), "" on a port
// Inside the app, fetch("/api/…") and <a href="/…"> go to the page's own folder, not to the site root.
const AppLinks = (() => {
  const svc = APP_MAP.services, here = location.pathname;
  const own = svc.filter((s) => s.path !== "/").sort((a, b) => b.path.length - a.path.length)
    .find((s) => here === s.path.replace(/\/$/, "") || here.startsWith(s.path));
  const inApp = !!own;
  if (inApp && here === own.path.replace(/\/$/, "")) location.replace(own.path + location.search + location.hash);  // /s/gold → /s/gold/
  const base = inApp ? own.path.replace(/\/$/, "") : "";
  const origin = `${location.protocol}//${location.hostname}`;
  const byPort = (port) => svc.find((s) => String(s.port) === String(port));
  const at = (port, rest = "/") => {
    const s = byPort(port), r = String(rest || "/");
    if (inApp && s) return origin + s.path + r.replace(/^\//, "");
    return `${origin}:${port}${r.startsWith("/") ? r : "/" + r}`;
  };
  const rehost = (url) => {
    try {
      const u = new URL(url, location.href);
      return u.port ? at(u.port, u.pathname + u.search + u.hash) : u.href;
    } catch { return null; }
  };
  if (base) {
    const f = window.fetch.bind(window);
    window.fetch = (u, o) => f(typeof u === "string" && u[0] === "/" && u[1] !== "/" ? base + u : u, o);
    document.addEventListener("click", (e) => {  // <a href="/…"> made by any page script: into this page's folder
      const a = e.target.closest && e.target.closest("a[href^='/']:not([href^='//'])");
      if (!a || a.dataset.appfixed) return;
      a.setAttribute("href", base + a.getAttribute("href")); a.dataset.appfixed = "1";
    }, true);
  }
  const start = svc.find((s) => s.id === APP_MAP.start);
  if (inApp && start && !document.querySelector("link[rel=manifest]")) {  // installable from every page of the app
    const l = document.createElement("link"); l.rel = "manifest"; l.href = start.path + "manifest.webmanifest";
    document.head.appendChild(l);
  }
  return { inApp, base, at, rehost, service: (id) => svc.find((s) => s.id === id), home: (rest = "/") => at(start.port, rest) };
})();
if (typeof module !== "undefined") module.exports = AppLinks;
