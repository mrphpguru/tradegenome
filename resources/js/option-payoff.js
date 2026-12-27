// THE option payoff maths for pages (SC-1 R19 library first, owner 20 Dec 2026; mockup 119 sliders): a JS port of
// bots/tradegenome_sentinel/options/pricing.py (Black-76, Greeks, leg value, position P&L, payoff, limits). The page
// only draws what-if curves; money in tests, replay and paper always comes from Sentinel. A cross-language test
// (test_sentinel_options_library.py::test_js_payoff_matches_python) keeps the two equal.

export const R = 0.065;

// erf to ~1e-12 (W. J. Cody's rational approximations are overkill here; this series / continued fraction pair is
// exact enough for prices in rupees and has no dependency).
function erf(x) {
    const s = x < 0 ? -1 : 1;
    const a = Math.abs(x);
    if (a < 2.5) {
        let sum = a, term = a, n = 0;
        while (Math.abs(term) > 1e-17 * Math.abs(sum) && n < 200) {
            n += 1;
            term *= -a * a / n;
            sum += term / (2 * n + 1);
        }
        return s * (2 / Math.sqrt(Math.PI)) * sum;
    }
    // erfc continued fraction (Lentz) for the tail
    let f = a, c = a, d = 0;
    for (let i = 1; i < 200; i++) {
        const k = i / 2;
        d = a + k * d;
        d = 1 / (d === 0 ? 1e-300 : d);
        c = a + k / c;
        if (c === 0) c = 1e-300;
        const delta = c * d;
        f *= delta;
        if (Math.abs(delta - 1) < 1e-16) break;
    }
    return s * (1 - Math.exp(-a * a) / (f * Math.sqrt(Math.PI)));
}

const N = (x) => 0.5 * (1 + erf(x / Math.SQRT2));
const pdf = (x) => Math.exp(-x * x / 2) / Math.sqrt(2 * Math.PI);

export function b76(f, k, t, v, call) {
    if (v <= 0 || t <= 0) return Math.max(0, call ? f - k : k - f) * Math.exp(-R * t);
    const d1 = (Math.log(f / k) + 0.5 * v * v * t) / (v * Math.sqrt(t));
    const d2 = d1 - v * Math.sqrt(t);
    const df = Math.exp(-R * t);
    return call ? df * (f * N(d1) - k * N(d2)) : df * (k * N(-d2) - f * N(-d1));
}

export function greeks(f, k, t, v, call) {
    if (v <= 0 || t <= 0) {
        const itm = call ? f > k : f < k;
        return { delta: itm ? (call ? 1 : -1) : 0, gamma: 0, theta: 0, vega: 0 };
    }
    const st = v * Math.sqrt(t);
    const d1 = (Math.log(f / k) + 0.5 * v * v * t) / st;
    const df = Math.exp(-R * t);
    return {
        delta: df * (call ? N(d1) : N(d1) - 1),
        gamma: df * pdf(d1) / (f * st),
        theta: (-df * f * pdf(d1) * v / (2 * Math.sqrt(t)) + R * b76(f, k, t, v, call)) / 365,
        vega: df * f * pdf(d1) * Math.sqrt(t) / 100,
    };
}

export function legValue(leg, price, days, ivShiftPct = 0) {
    if (leg.kind === 'FUT') return price;
    const call = leg.kind === 'CE';
    if (days <= 0) return call ? Math.max(0, price - leg.strike) : Math.max(0, leg.strike - price);
    const v = (leg.iv || 0) * (1 + ivShiftPct / 100);
    return b76(price, leg.strike, days / 365, v, call);
}

export function positionPnl(legs, price, days, ivShiftPct = 0) {
    let total = 0;
    for (const lg of legs) {
        if (lg.on === false) continue;
        const sign = lg.side === 'buy' ? 1 : -1;
        total += sign * lg.qty * (legValue(lg, price, days, ivShiftPct) - lg.entry);
    }
    return total;
}

const round2 = (x) => Math.round(x * 100) / 100;

// The chance the position ends in profit at expiry (owner 21 Dec 2026, Trade numbers): lognormal price at expiry around
// spot with the ATM volatility; same cells as Sentinel's pricing.prob_profit (cross-language test). An estimate.
export function probProfit(legs, spot, days, iv, n = 400) {
    if (!iv || iv <= 0 || days <= 0 || spot <= 0) return null;
    const sd = iv * Math.sqrt(days / 365);
    const mu = Math.log(spot) - sd * sd / 2;
    let p = 0;
    for (let i = 0; i < n; i++) {
        const a = -6 + 12 * i / n, b = -6 + 12 * (i + 1) / n;
        if (positionPnl(legs, Math.exp(mu + sd * (a + b) / 2), 0) > 0) p += N(b) - N(a);
    }
    return Math.round(p * 1e6) / 1e6;
}

export function limits(legs, spot) {
    const on = legs.filter((lg) => lg.on !== false);
    const kinks = [...new Set([0, ...on.filter((lg) => lg.kind !== 'FUT').map((lg) => Number(lg.strike))])].sort((a, b) => a - b);
    const vals = kinks.map((k) => positionPnl(on, k, 0));
    const top = kinks.length ? kinks[kinks.length - 1] : spot;
    const far = positionPnl(on, top + spot, 0);
    const slopeUp = positionPnl(on, top + spot + 1, 0) - far;
    const all = [...vals, far];
    return {
        max_profit: slopeUp > 1e-9 ? null : round2(Math.max(...all)),
        max_loss: slopeUp < -1e-9 ? null : round2(Math.min(...all)),
    };
}

// the prices run ±widthPct around spot and always take in every leg's strike with a little room past it (owner 25 Dec
// 2026: sold strikes off the picture hid the cap and the big loss) and the breakeven beyond the outer strikes; same as
// pricing.payoff
export function payoff(legs, spot, days, ivShiftPct = 0, widthPct = 4.5, n = 120) {
    const ks = legs.filter((lg) => lg.on !== false && lg.kind !== 'FUT' && lg.strike).map((lg) => Number(lg.strike));
    let lo = spot * (1 - widthPct / 100), hi = spot * (1 + widthPct / 100);
    if (ks.length) {
        lo = Math.min(lo, Math.min(...ks) * (1 - widthPct / 200)); hi = Math.max(hi, Math.max(...ks) * (1 + widthPct / 200));
        for (const [k, way] of [[Math.min(...ks), -1], [Math.max(...ks), 1]]) {
            const v = positionPnl(legs, k, 0);
            const slope = positionPnl(legs, k + way, 0) - v;
            const gap = Math.abs(slope) > 1e-9 ? -v / slope : 0;
            if (gap > 0 && Math.abs(k + way * gap - spot) <= spot / 2) {
                const x = (k + way * gap) * (1 + way * widthPct / 200);
                lo = Math.min(lo, x); hi = Math.max(hi, x);
            }
        }
    }
    const xs = Array.from({ length: n + 1 }, (_, i) => lo + (hi - lo) * i / n);
    const atExp = xs.map((x) => positionPnl(legs, x, 0));
    const today = xs.map((x) => positionPnl(legs, x, days, ivShiftPct));
    const be = [];
    for (let i = 1; i < xs.length; i++) {
        if ((atExp[i - 1] < 0) !== (atExp[i] < 0)) {
            be.push(round2(xs[i - 1] + (xs[i] - xs[i - 1]) * (0 - atExp[i - 1]) / (atExp[i] - atExp[i - 1])));
        }
    }
    return { xs, at_expiry: atExp, today, breakevens: be, ...limits(legs, spot) };
}

// The whole position's estimated Greeks (money per 1 point / per day / per volatility point), labelled "estimated".
export function positionGreeks(legs, spot, days) {
    const out = { delta: 0, gamma: 0, theta: 0, vega: 0 };
    for (const lg of legs) {
        if (lg.on === false) continue;
        const sign = (lg.side === 'buy' ? 1 : -1) * lg.qty;
        const g = lg.kind === 'FUT' ? { delta: 1, gamma: 0, theta: 0, vega: 0 } : greeks(spot, lg.strike, days / 365, lg.iv || 0, lg.kind === 'CE');
        for (const k of Object.keys(out)) out[k] += sign * g[k];
    }
    return out;
}
