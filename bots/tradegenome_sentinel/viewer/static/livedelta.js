// Live view patches ld-0.1 (viewer/live_delta.py), shared by app.js and the Node tests
// (tests/test_sentinel_live_delta.py): the page keeps the last Live view the server sent and applies each poll's patch
// to it. apply() never changes its input; the result is exactly the server's new view.
//   {"=": v}  replace · {"o": {k: node}, "x": [k]}  object · {"l": [drop, keep, tail]}  list
//   {"i": [ids | null, {id: node}]}  rows by "id"
// Scroll-back candles (older()) are display only: merged in front of the view's own candles, never replacing them.
const LiveDelta = {
  VERSION: "ld-0.1",

  apply(a, node) {
    if ("=" in node) return node["="];
    if ("o" in node) {
      const out = { ...a };
      for (const [k, n] of Object.entries(node.o)) out[k] = LiveDelta.apply(a ? a[k] : undefined, n);
      for (const k of node.x || []) delete out[k];
      return out;
    }
    if ("l" in node) {
      const [drop, keep, tail] = node.l;
      return a.slice(drop, drop + keep).concat(tail);
    }
    if ("i" in node) {
      const [ids, changes] = node.i, old = new Map(a.map((r) => [r.id, r]));
      return (ids || a.map((r) => r.id)).map((id) => (id in changes ? LiveDelta.apply(old.get(id), changes[id]) : old.get(id)));
    }
    throw new Error("unknown live patch node");
  },

  // A poll's response: the new raw view, or null when the page must ask for the full view again (unknown base).
  next(raw, token, resp) {
    if (!resp.patch) { const v = { ...resp }; delete v.token; delete v.delta; return v; }
    if (!raw || resp.base !== token) return null;
    return LiveDelta.apply(raw, resp.patch);
  },

  // Older candles (by native timeframe, oldest first) in front of the view's own: only those opening before its first.
  withOlder(bars, older) {
    const out = { ...bars };
    for (const [tf, rows] of Object.entries(older || {})) {
      const own = out[tf] || [];
      const first = own.length ? own[0].t : Infinity;
      const pre = rows.filter((b) => b.t < first);
      if (pre.length) out[tf] = pre.concat(own);
    }
    return out;
  },
};
if (typeof module !== "undefined") module.exports = LiveDelta;
