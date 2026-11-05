// Shows dates on the page as dd-mm-yyyy (owner 2026-11-05). Only the text on screen changes: stored dates, links and data stay yyyy-mm-dd.
(function () {
  const STAMP = /\b(20\d\d)-(\d\d)-(\d\d)T(\d\d):(\d\d)(?::\d\d(?:\.\d+)?)?(?:Z|\+00:00)(?![\w.])/g;
  const DAY = /(^|[^\w.-])(20\d\d)-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])(?![\w-]|\.\w)/g;
  const MONTH = /(^|[^\w.-])(20\d\d)-(0[1-9]|1[0-2])(?![\w-]|\.\w)/g;
  const fix = (s) => s.replace(STAMP, "$3-$2-$1 $4:$5 UTC").replace(DAY, "$1$4-$3-$2").replace(MONTH, "$1$3-$2");
  const SKIP = new Set(["SCRIPT", "STYLE", "TEXTAREA", "INPUT", "CODE", "PRE"]);
  const text = (n) => { if (n.parentNode && !SKIP.has(n.parentNode.nodeName) && /20\d\d-/.test(n.nodeValue)) { const v = fix(n.nodeValue); if (v !== n.nodeValue) n.nodeValue = v; } };
  const title = (el) => { const t = el.getAttribute && el.getAttribute("title"); if (t && /20\d\d-/.test(t)) { const v = fix(t); if (v !== t) el.setAttribute("title", v); } };
  const walk = (root) => {
    if (root.nodeType === 3) return text(root);
    if (root.nodeType !== 1 || SKIP.has(root.nodeName)) return;
    title(root);
    if (root.querySelectorAll) root.querySelectorAll("[title]").forEach(title);
    const w = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    for (let n = w.nextNode(); n; n = w.nextNode()) text(n);
  };
  const start = () => {
    walk(document.body);
    new MutationObserver((list) => list.forEach((m) => {
      if (m.type === "characterData") text(m.target);
      else if (m.type === "attributes") title(m.target);
      else m.addedNodes.forEach(walk);
    })).observe(document.body, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ["title"] });
  };
  if (document.body) start(); else document.addEventListener("DOMContentLoaded", start);
})();
