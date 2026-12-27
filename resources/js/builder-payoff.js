// The builder's option cockpit (multi-leg plan M2, mockup 119; owner 20 Dec 2026: Opstra-style). Sentinel's builder job
// prices the legs on the newest stored chain (BuilderPayoff → 'builder-legs'); this draws the payoff at expiry and today,
// the what-if sliders, the estimated Greeks, the legs with their costs, and the chain to pick a leg from. All maths from
// the one JS port of Sentinel's options/pricing.py (option-payoff.js, cross-language test).
import { payoff, positionGreeks, positionPnl, probProfit } from './option-payoff.js';

const NS = 'http://www.w3.org/2000/svg';
const inr = (v) => (v == null ? 'No limit' : `${v < 0 ? '−' : v > 0 ? '+' : ''}₹${Math.abs(Math.round(v)).toLocaleString('en-IN')}`);
const num = (v, d = 0) => Number(v).toLocaleString('en-IN', { minimumFractionDigits: d, maximumFractionDigits: d });
const KIND = { CE: 'Call', PE: 'Put', FUT: 'Future' };

function host() {
    return document.querySelector('[data-builder-payoff]');
}

const state = { data: null, side: 'up', tab: 'payoff' };

function legsNow() {
    const d = state.data;
    if (!d) return [];
    return (d[state.side] || d.up).map((lg) => ({ ...lg, strike: lg.strike ?? 0, iv: lg.iv || 0, on: true }));
}

function svgEl(tag, attrs, parent) {
    const e = document.createElementNS(NS, tag);
    for (const [k, v] of Object.entries(attrs)) e.setAttribute(k, v);
    if (parent) parent.appendChild(e);
    return e;
}

function draw(h, legs, spot, days, iv, move) {
    const box = h.querySelector('[data-pay-chart]');
    const W = Math.max(box.clientWidth, 240), H = Math.max(box.clientHeight, 160);
    const p = payoff(legs, spot, days, iv);
    const xs = p.xs, ys = [...p.at_expiry, ...p.today];
    let lo = Math.min(0, ...ys), hi = Math.max(0, ...ys);
    if (hi - lo < 1) { hi += 1; lo -= 1; }
    const pad = { l: 8, r: 8, t: 10, b: 18 };
    const X = (x) => pad.l + (x - xs[0]) / (xs[xs.length - 1] - xs[0]) * (W - pad.l - pad.r);
    const Y = (y) => pad.t + (hi - y) / (hi - lo) * (H - pad.t - pad.b);
    box.replaceChildren();
    const svg = svgEl('svg', { viewBox: `0 0 ${W} ${H}`, preserveAspectRatio: 'none' }, box);
    const area = (cls, keep) => {
        let d = `M${X(xs[0])},${Y(0)}`;
        xs.forEach((x, i) => { d += ` L${X(x)},${Y(keep(p.at_expiry[i]) ? p.at_expiry[i] : 0)}`; });
        svgEl('path', { d: `${d} L${X(xs[xs.length - 1])},${Y(0)} Z`, class: cls }, svg);
    };
    area('gain', (v) => v > 0);
    area('loss', (v) => v < 0);
    svgEl('line', { x1: pad.l, x2: W - pad.r, y1: Y(0), y2: Y(0), class: 'zero' }, svg);
    const at = spot * (1 + move / 100);
    svgEl('line', { x1: X(at), x2: X(at), y1: pad.t, y2: H - pad.b, class: 'spot' }, svg);
    const line = (vals, cls) => svgEl('path', { d: vals.map((v, i) => `${i ? 'L' : 'M'}${X(xs[i])},${Y(v)}`).join(' '), class: cls }, svg);
    line(p.at_expiry, 'exp');
    line(p.today, 'now');
    for (const x of [xs[0], spot, xs[xs.length - 1]]) {
        const t = svgEl('text', { x: X(x), y: H - 5, 'text-anchor': x === xs[0] ? 'start' : x === spot ? 'middle' : 'end' }, svg);
        t.textContent = num(x);
    }
    return p;
}

function stats(dl, rows) {
    dl.replaceChildren(...rows.map(([k, v, cls, sub]) => {
        const d = document.createElement('div');
        const dt = document.createElement('dt'); dt.textContent = k;
        const dd = document.createElement('dd'); dd.textContent = v; if (cls) dd.className = cls;
        d.append(dt, dd);
        if (sub) { const s = document.createElement('dd'); s.className = 'sub'; s.textContent = sub; d.append(s); }
        return d;
    }));
}

// the money the legs need: margin plus any net premium paid
function marginRow(d) {
    const m = d.margin?.[state.side] || d.margin?.up;
    if (!m) return ['Margin needed', '—', '', 'no rate for this market yet'];
    if (!m.margin_inr) return ['Money needed', `₹${num(m.needed_inr)}`, '', 'the premium you pay'];
    const from = m.kind === 'broker' ? `${m.source}, ${new Date(m.at_ms).toLocaleString('en-IN', { timeZone: 'Asia/Kolkata', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hour12: false })} IST` : 'our estimate, not a broker figure';
    return ['Margin needed', `₹${num(m.needed_inr)}`, '', m.premium_inr ? `${from}; ₹${num(m.premium_inr)} of it is premium` : from];
}

function render() {
    const h = host();
    if (!h) return;
    const d = state.data;
    h.querySelector('[data-pay-empty]').hidden = !!d;
    h.querySelector('[data-pay-body]').hidden = !d;
    if (!d) return;
    const legs = legsNow();
    const maxDays = Math.max(...legs.map((lg) => lg.days || 0), 0.25);
    const ds = h.querySelector('[data-slide="days"]');
    if (Number(ds.max) !== Math.ceil(maxDays * 4) / 4) { ds.max = Math.ceil(maxDays * 4) / 4; ds.value = ds.max; }
    const move = Number(h.querySelector('[data-slide="move"]').value);
    const days = Math.min(Number(ds.value), maxDays);
    const iv = Number(h.querySelector('[data-slide="iv"]').value);
    h.querySelector('[data-out="move"]').textContent = `${move > 0 ? '+' : ''}${move}%`;
    h.querySelector('[data-out="days"]').textContent = `${num(days, 2)} d`;
    h.querySelector('[data-out="iv"]').textContent = `${iv > 0 ? '+' : ''}${iv}%`;
    const p = draw(h, legs, d.spot, days, iv, move);
    const prem = legs.filter((lg) => lg.kind !== 'FUT').reduce((s, lg) => s + (lg.side === 'buy' ? -1 : 1) * lg.entry * lg.qty, 0);
    const costs = legs.reduce((s, lg) => s + (lg.charges_inr || 0), 0);
    const what = positionPnl(legs, d.spot * (1 + move / 100), days, iv);
    // Trade numbers (owner 21 Dec 2026, Opstra-style): estimates from the newest stored prices; the margin comes from
    // Sentinel's one calculator (options/margin.py) and says whether the broker or our estimate gave it
    const near = Math.max(Math.min(...legs.map((lg) => lg.days || 0)), 0);
    const pop = probProfit(legs, d.spot, near, d.atm_iv);
    const rr = p.max_profit != null && p.max_loss != null && p.max_loss < 0 && p.max_profit > 0 ? `1 : ${num(p.max_profit / -p.max_loss, 2)}` : '—';
    stats(h.querySelector('[data-pay-stats]'), [
        ['Prob. of profit', pop == null ? 'Not enough prices' : `${num(pop * 100, 1)}%`],
        ['Max profit', inr(p.max_profit), p.max_profit == null || p.max_profit > 0 ? 'up' : 'dn'],
        ['Max loss', inr(p.max_loss), 'dn'],
        ['Max RR', rr],
        ['Breakevens', p.breakevens.length ? p.breakevens.map((b) => num(b, b < 1000 ? 2 : 0)).join(' – ') : '—'],
        ['Total P&L', '₹0', '', 'real in the backtest and on paper'],
        [prem >= 0 ? 'Net credit' : 'Net debit', inr(prem), prem >= 0 ? 'up' : 'dn'],
        marginRow(d),
        ['If price moves ' + `${move > 0 ? '+' : ''}${move}%`, inr(what), what >= 0 ? 'up' : 'dn'],
        ['Charges (open + close)', `₹${num(costs)}`],
    ]);
    const g = positionGreeks(legs, d.spot * (1 + move / 100), days);
    stats(h.querySelector('[data-pay-greeks]'), [
        ['Delta (₹ per point)', num(g.delta, 1)], ['Gamma', num(g.gamma, 3)],
        ['Theta (₹ a day)', inr(g.theta), g.theta >= 0 ? 'up' : 'dn'], ['Vega (₹ per vol point)', inr(g.vega)],
    ]);
    const t = h.querySelector('[data-pay-legs]');
    t.innerHTML = '<thead><tr><th>Leg</th><th>Strike</th><th>Expiry</th><th>Qty</th><th>Price</th><th>Fill</th><th>Vol (est.)</th><th>Charges</th></tr></thead>';
    const tb = document.createElement('tbody');
    for (const lg of legs) {
        const tr = document.createElement('tr');
        for (const c of [`${lg.n} · ${lg.side === 'buy' ? 'Buy' : 'Sell'} ${KIND[lg.kind] || lg.kind}`, lg.strike ? num(lg.strike) : '—', lg.expiry,
            num(lg.qty), num(lg.entry, 2), { bid: 'at the bid', ask: 'at the ask', 'last+slip': 'last ± slip', future: 'future' }[lg.entry_fill] || lg.entry_fill,
            lg.iv ? `${num(lg.iv * 100, 1)}%` : '—', `₹${num(lg.charges_inr || 0)}`]) {
            const td = document.createElement('td'); td.textContent = c; tr.appendChild(td);
        }
        tb.appendChild(tr);
    }
    t.appendChild(tb);
    const when = new Date(d.at_ms).toLocaleString('en-IN', { timeZone: 'Asia/Kolkata', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hour12: false });
    const from = d.spot_from === 'forward' ? ' (from these options\' prices)' : d.spot_from && d.spot_from !== 'future' ? ` (${d.spot_from}, the one these options settle on)` : '';
    h.querySelector('[data-pay-asof]').textContent = `${d.underlying} ${num(d.spot, 1)}${from} · prices stored ${when} IST · lot ${d.lot_words ? `${d.size_name} (${d.lot_words})` : d.lot}. A look at today's prices, not a test.`;
    strip(d, legs);
    const side = h.querySelector('[data-pay-side]');
    side.hidden = !d.down;
    side.querySelectorAll('button').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.side === state.side)));
}

// the market views' price strip and each leg's live price (step 2, owner 20 Dec 2026): outside the payoff box
function strip(d, legs) {
    const set = (k, v) => { const e = document.querySelector(`[data-pay-strip] [data-strip="${k}"]`); if (e) e.textContent = v; };
    if (!d) { ['future', 'settles', 'atm', 'expiry', 'iv', 'lot', 'asof'].forEach((k) => set(k, '—')); }
    else {
        set('future', d.future ? num(d.future, 2) : 'not stored');
        set('settles', d.spot ? num(d.spot, 2) : 'not stored');  // MCX: the future this expiry settles on, never the front month's
        set('atm', num(d.atm));
        set('expiry', d.chain_expiry ? new Date(`${d.chain_expiry}T12:00:00`).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' }) : '—');
        set('iv', d.atm_iv ? `${num(d.atm_iv * 100, 1)}%` : '—');
        set('lot', d.lot_words ? `${d.size_name}: ${d.lot_words}` : num(d.lot));
        set('asof', new Date(d.at_ms).toLocaleString('en-IN', { timeZone: 'Asia/Kolkata', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hour12: false }) + ' IST');
    }
    document.querySelectorAll('[data-leg-px]').forEach((e) => {
        const lg = legs?.[Number(e.dataset.legPx)];
        e.textContent = lg ? `${lg.kind === 'FUT' ? 'FUT' : num(lg.strike)} · ₹${num(lg.entry, 2)}` : '…';
    });
}

// the chain pop-up (owner 20 Dec 2026): tap B / S on several prices, then "Add" once; each price shows its estimated
// volatility and delta (Sentinel's one calculator, options/pricing.py, in the builder job's answer) and its open
// interest as a bar scaled to the largest OI shown (owner 20 Dec 2026: "in option chain we need OI bar")
const picked = new Map();

function pickLabel(dlg) {
    const n = picked.size;
    dlg.querySelector('[data-chain-count]').textContent = n ? `${n} picked: ${[...picked.values()].map((p) => p.label).join(', ')}` : 'Tap B or S on one or more prices.';
    const add = dlg.querySelector('[data-chain-add]');
    add.disabled = !n;
    add.textContent = n > 1 ? `Add ${n} legs` : 'Add the leg';
    dlg.querySelectorAll('button[data-leg]').forEach((b) => b.setAttribute('aria-pressed', String(picked.has(b.dataset.leg))));
}

let chainTab = 0;

function chainTabs() {
    const d = state.data;
    if (d?.chains?.length) return d.chains;
    return d ? [{ rule: d.chain_expiry_rule || { rule: 'week', n: 0 }, words: '', expiry: d.chain_expiry, future: d.future, rows: d.chain }] : [];
}

function tabBar(dlg) {
    const tabs = chainTabs();
    const bar = dlg.querySelector('[data-chain-tabs]');
    bar.replaceChildren(...tabs.map((x, i) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.dataset.chainTab = String(i);
        b.setAttribute('aria-pressed', String(i === chainTab));
        const n = [...picked.values()].filter((p) => p.ex === `${x.rule.rule}|${x.rule.n || 0}`).length;
        b.textContent = new Date(`${x.expiry}T12:00:00`).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' }) + (n ? ` · ${n}` : '');
        b.title = x.words;
        return b;
    }));
    bar.hidden = tabs.length < 2;
}

function chainTable(dlg) {
    const d = state.data;
    const t = dlg.querySelector('[data-chain-table]');
    const tabs = chainTabs();
    const c = tabs[Math.min(chainTab, tabs.length - 1)];
    tabBar(dlg);
    if (!c) {
        t.innerHTML = '<tbody><tr><td>No stored chain yet: add a leg first.</td></tr></tbody>';
        return;
    }
    const ex = `${c.rule.rule}|${c.rule.n || 0}`;
    t.innerHTML = '<thead><tr><th>Call OI</th><th colspan="2">Call</th><th>IV</th><th>Δ</th><th>Bid / Ask</th><th>Strike</th><th>Bid / Ask</th><th>Δ</th><th>IV</th><th colspan="2">Put</th><th>Put OI</th></tr></thead>';
    const maxOi = Math.max(1, ...c.rows.flatMap((r) => [r.CE?.oi || 0, r.PE?.oi || 0]));
    const lakh = (v) => (v >= 1e5 ? `${num(v / 1e5, 1)} L` : num(v));
    const oiBar = (q, side) => {
        const v = q?.oi || 0;
        const w = Math.round((v / maxOi) * 100);
        return `<td class="oi oi-${side}" title="${v ? num(v) : 'no OI stored'}"><span class="bar" style="width:${w}%"></span><span class="v">${v ? lakh(v) : '—'}</span></td>`;
    };
    const day = new Date(`${c.expiry}T12:00:00`).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' });
    const tb = document.createElement('tbody');
    const fr = document.createElement('tr');
    fr.className = 'fut';
    fr.innerHTML = `<td></td><td colspan="2"><button type="button" class="b" data-leg="buy|FUT|0|month|0" data-label="Buy future" aria-label="Buy the future">B</button> <button type="button" class="s" data-leg="sell|FUT|0|month|0" data-label="Sell future" aria-label="Sell the future">S</button></td><td colspan="7" class="k">Future ${c.future || d.future ? num(c.future || d.future, 2) : ''}</td><td colspan="2"></td><td></td>`;
    tb.appendChild(fr);
    const px = (q) => (q && (q.bid || q.ask) ? `${q.bid ? num(q.bid, 2) : '—'}<br>${q.ask ? num(q.ask, 2) : '—'}` : q && q.ltp ? num(q.ltp, 2) : '—');
    const iv = (q) => (q && q.iv ? num(q.iv * 100, 1) : '—');
    const dl = (q) => (q && q.delta != null ? num(q.delta, 2) : '—');
    for (const r of c.rows) {
        const tr = document.createElement('tr');
        if (r.n === 0) tr.className = 'atm';
        const btn = (side, kind) => {
            const word = `${side === 'buy' ? 'Buy' : 'Sell'} ${num(r.k)} ${kind} ${day}`;
            return `<button type="button" class="${side === 'buy' ? 'b' : 's'}" data-leg="${side}|${kind}|${r.n}|${ex}" data-label="${word}" aria-pressed="false" aria-label="${word}">${side === 'buy' ? 'B' : 'S'}</button>`;
        };
        tr.innerHTML = `${oiBar(r.CE, 'ce')}<td>${btn('buy', 'CE')}</td><td>${btn('sell', 'CE')}</td><td class="g">${iv(r.CE)}</td><td class="g">${dl(r.CE)}</td><td>${px(r.CE)}</td><td class="k">${num(r.k)}</td><td>${px(r.PE)}</td><td class="g">${dl(r.PE)}</td><td class="g">${iv(r.PE)}</td><td>${btn('buy', 'PE')}</td><td>${btn('sell', 'PE')}</td>${oiBar(r.PE, 'pe')}`;
        tb.appendChild(tr);
    }
    t.appendChild(tb);
    pickLabel(dlg);
}

function chain() {
    const h = host();
    const dlg = h?.querySelector('[data-pay-chain]');
    if (!dlg) return;
    picked.clear();
    chainTab = 0;
    chainTable(dlg);
    dlg.showModal();
    dlg.querySelector('tr.atm td.k')?.scrollIntoView({ block: 'center', inline: 'center' });
}

function wire() {
    const h = host();
    if (!h || h.dataset.wired) return;
    h.dataset.wired = '1';
    h.querySelectorAll('[data-slide]').forEach((s) => s.addEventListener('input', render));
    h.querySelector('[data-pay-side]').addEventListener('click', (e) => {
        const b = e.target.closest('button[data-side]');
        if (b) { state.side = b.dataset.side; render(); }
    });
    h.querySelectorAll('[data-tab]').forEach((b) => b.addEventListener('click', () => {
        state.tab = b.dataset.tab;
        h.querySelectorAll('[data-tab]').forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
        h.querySelectorAll('[data-pane]').forEach((p) => { p.hidden = p.dataset.pane !== state.tab; });
        render();
    }));
    const dlg = h.querySelector('[data-pay-chain]');
    dlg.addEventListener('click', (e) => {
        if (e.target === dlg || e.target.closest('[data-close]')) { dlg.close(); return; }
        if (e.target.closest('[data-chain-clear]')) { picked.clear(); tabBar(dlg); pickLabel(dlg); return; }
        const tab = e.target.closest('button[data-chain-tab]');
        if (tab) { chainTab = Number(tab.dataset.chainTab); chainTable(dlg); dlg.querySelector('tr.atm td.k')?.scrollIntoView({ block: 'center', inline: 'center' }); return; }
        if (e.target.closest('[data-chain-add]')) {
            const legs = [...picked.keys()].map((key) => {
                const [side, kind, n, rule, en] = key.split('|');
                return { side, kind, n: Number(n), expiry: rule || 'week', en: Number(en || 0) };
            });
            if (legs.length) window.Livewire?.dispatch('builder-add-legs', { legs });
            picked.clear();
            dlg.close();
            return;
        }
        const b = e.target.closest('button[data-leg]');
        if (!b) return;
        const key = b.dataset.leg;
        const [side, ...rest] = key.split('|');
        const other = [side === 'buy' ? 'sell' : 'buy', ...rest].join('|');
        if (picked.has(key)) picked.delete(key);
        else { picked.delete(other); picked.set(key, { label: b.dataset.label, ex: rest.slice(2).join('|') }); }
        tabBar(dlg);
        pickLabel(dlg);
    });
    new ResizeObserver(() => render()).observe(h.querySelector('[data-pay-chart]'));
}

window.addEventListener('builder-legs', (e) => {
    wire();
    state.data = e.detail?.legs || null;
    if (state.data && !state.data.down) state.side = 'up';
    render();
    if (!state.data) strip(null, null);
});
window.addEventListener('builder-chain-open', () => { wire(); chain(); });
document.addEventListener('livewire:navigated', wire);
document.addEventListener('DOMContentLoaded', wire);
wire();
