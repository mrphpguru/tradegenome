// Alpine factory for the Market Detail chart.
//
// Sprint 8 shipped candles + an inert overlay pipeline. Sprint 9 makes the pipeline REAL: the server
// sends an `overlays` array (see ChartOverlayRegistry) and `renderOverlays()` draws each layer's
// primitives. Option Walls — the first overlay — emits horizontal `lines`; the line + marker branches
// below are live, so any future line/marker overlay renders with zero change here. Zones and segments
// still await the lightweight-charts v5 pane-primitive work (their own sprint).
//
// The axis is pinned to IST (Asia/Kolkata) so session boundaries (09:15 / 15:30) read correctly for
// every viewer regardless of their own timezone — the bars remain UTC epoch seconds on the wire.
//
// lightweight-charts is dynamically imported so its ~45kb chunk loads only on pages with a chart.
// Alpine auto-calls init(); the blade must NOT also add x-init="init()".

const IST = 'Asia/Kolkata';
const istTime = new Intl.DateTimeFormat('en-GB', { timeZone: IST, hour12: false, hour: '2-digit', minute: '2-digit' });
const istDate = new Intl.DateTimeFormat('en-GB', { timeZone: IST, day: '2-digit', month: 'short' });
const istStamp = new Intl.DateTimeFormat('en-GB', { timeZone: IST, day: '2-digit', month: 'short', hour12: false, hour: '2-digit', minute: '2-digit' });

// lightweight-charts LineStyle enum values.
const LINE_STYLE = { solid: 0, dotted: 1, dashed: 2 };

// A single lightweight-charts v5 ISeriesPrimitive that draws every overlay ZONE (box) and SEGMENT
// (two-point line) from the payload, anchored to the time/price scales so they track pan/zoom. This
// is the render half of the zone/segment primitives — written ONCE here; every future zone/segment
// overlay (Liquidity bands, FVG, order blocks, trendlines, BOS/CHoCH) reuses it with no changes. A
// primitive owns its own paint pass inside the chart's render loop (unlike a sibling <canvas>), so it
// stays pixel-aligned through zoom/scroll. Zones draw beneath the candles, segments above.
function overlayShapesPrimitive(chart, series) {
    const data = { zones: [], segments: [], focusedId: null };
    let requestUpdate = null;

    // Off-screen anchors clamp to the pane edge (a zone open to "now" has timeTo=null → right edge).
    const xAt = (time, side, width) => {
        if (time == null) return side === 'left' ? 0 : width;
        const x = chart.timeScale().timeToCoordinate(time);
        return x == null ? (side === 'left' ? 0 : width) : x;
    };
    const isDark = () => document.documentElement.classList.contains('dark') ||
        document.documentElement.dataset.theme === 'dark';
    const num = (n) => Number(n).toLocaleString('en-IN', { maximumFractionDigits: 0 });
    // Re-alpha an rgb/rgba colour (for the focus border) without a colour library.
    const withAlpha = (rgba, a) => (rgba || 'rgba(148,163,184,1)').replace(
        /rgba?\(([^)]+)\)/, (_, inner) => `rgba(${inner.split(',').slice(0, 3).map((s) => s.trim()).join(',')},${a})`);

    const zoneRenderer = {
        draw(target) {
            target.useMediaCoordinateSpace((scope) => {
                const ctx = scope.context;
                const width = scope.mediaSize.width;
                const dark = isDark();
                const roleText = dark ? 'rgba(226,232,240,0.95)' : 'rgba(30,41,59,0.92)';
                const subText = dark ? 'rgba(148,163,184,0.92)' : 'rgba(71,85,105,0.88)';
                for (const z of data.zones) {
                    const yH = series.priceToCoordinate(z.priceHigh);
                    const yL = series.priceToCoordinate(z.priceLow);
                    if (yH == null || yL == null) continue;
                    const x1 = xAt(z.timeFrom, 'left', width);
                    const x2 = xAt(z.timeTo, 'right', width);
                    const left = Math.min(x1, x2);
                    const top = Math.min(yH, yL);
                    const w = Math.max(1, Math.abs(x2 - x1));
                    const h = Math.max(1, Math.abs(yL - yH));
                    const focused = z.id && z.id === data.focusedId;

                    ctx.fillStyle = z.color || 'rgba(148,163,184,0.14)';
                    ctx.fillRect(left, top, w, h);
                    if (focused) {
                        ctx.fillRect(left, top, w, h);                    // 2nd pass ≈ 2× opacity
                        ctx.strokeStyle = withAlpha(z.color, 0.9);
                        ctx.lineWidth = 1.5;
                        ctx.strokeRect(left + 0.75, top + 0.75, w - 1.5, Math.max(1, h - 1.5));
                    }

                    // Subtle in-band label so the trader reads WHY the zone exists — role, then
                    // "<direction> <type>", then the price range. Anchored top-left inside the band.
                    const x = left + 5;
                    let y = top + 13;
                    ctx.font = '600 11px ui-sans-serif, system-ui, sans-serif';
                    ctx.fillStyle = roleText;
                    if (z.label) { ctx.fillText(z.label, x, y); y += 12; }
                    ctx.font = '10px ui-sans-serif, system-ui, sans-serif';
                    ctx.fillStyle = subText;
                    const type = z.meta ? [z.meta.direction, z.meta.kind].filter(Boolean).join(' ') : '';
                    if (type) { ctx.fillText(type, x, y); y += 11; }
                    ctx.fillText(num(z.priceLow) + ' – ' + num(z.priceHigh), x, y);
                }
            });
        },
    };

    const segmentRenderer = {
        draw(target) {
            target.useMediaCoordinateSpace((scope) => {
                const ctx = scope.context;
                const width = scope.mediaSize.width;
                const ts = chart.timeScale();
                for (const s of data.segments) {
                    const x1 = ts.timeToCoordinate(s.time1);
                    const y1 = series.priceToCoordinate(s.price1);
                    const y2 = series.priceToCoordinate(s.price2);
                    if (x1 == null || y1 == null || y2 == null) continue;
                    let x2 = ts.timeToCoordinate(s.time2);
                    if (x2 == null) x2 = width;         // ray to the visible edge
                    ctx.strokeStyle = s.color || '#94a3b8';
                    ctx.lineWidth = 1.5;
                    ctx.setLineDash(s.style === 'dashed' ? [6, 4] : s.style === 'dotted' ? [2, 3] : []);
                    ctx.beginPath();
                    ctx.moveTo(x1, y1);
                    ctx.lineTo(x2, y2);
                    ctx.stroke();
                    ctx.setLineDash([]);
                    if (s.label) {
                        ctx.fillStyle = s.color || '#94a3b8';
                        ctx.font = '10px ui-sans-serif, system-ui, sans-serif';
                        ctx.fillText(s.label, x1 + 4, Math.min(y1, y2) - 3);
                    }
                }
            });
        },
    };

    const zonesView = { renderer: () => zoneRenderer, zOrder: () => 'bottom' };
    const segmentsView = { renderer: () => segmentRenderer, zOrder: () => 'top' };

    return {
        setData(zones, segments) {
            data.zones = zones || [];
            data.segments = segments || [];
            if (requestUpdate) requestUpdate();
        },
        // Brief emphasis on one band by id (the card⇄chart cross-highlight).
        setFocus(id) {
            data.focusedId = id || null;
            if (requestUpdate) requestUpdate();
        },
        zoneAtPrice(price) {
            if (price == null) return null;
            const z = data.zones.find((z) => price <= Math.max(z.priceHigh, z.priceLow) && price >= Math.min(z.priceHigh, z.priceLow));
            return z ? z.id : null;
        },
        attached(params) { requestUpdate = params.requestUpdate; },
        detached() { requestUpdate = null; },
        updateAllViews() { /* renderers read `data` live; nothing to precompute */ },
        paneViews() { return [zonesView, segmentsView]; },
    };
}

window.marketDetailChart = function (initial) {
    return {
        chart: null,
        candle: null,
        vol: null,
        markers: null,           // v5 series-markers primitive (createSeriesMarkers)
        shapes: null,            // v5 ISeriesPrimitive drawing overlay zones + segments
        lastTime: null,          // newest bar time on the chart — guards out-of-order live updates
        cleanups: [],
        priceLines: [],          // live createPriceLine handles, cleared on every redraw
        overlaySets: [],         // last overlays received — retained so a toggle can redraw
        layers: [],              // legend model: [{ key, title, visible, interactive }]
        instrument: (initial && initial.instrument) || '',
        hasData: !!(initial && initial.hasData),

        async init() {
            if (this.chart) return; // idempotent — never build two charts on one element

            let LWC;
            try {
                LWC = await import('lightweight-charts');
            } catch (e) {
                console.error('[market-chart] lightweight-charts failed to load', e);
                return;
            }
            const { createChart, CandlestickSeries, HistogramSeries, createSeriesMarkers } = LWC;
            const el = this.$refs.chart;
            const c = this.palette();

            this.chart = createChart(el, {
                autoSize: true, // observes the container — robust to a 0-height first paint + resizes
                layout: {
                    background: { type: 'solid', color: 'transparent' },
                    textColor: c.text,
                    fontFamily: 'ui-sans-serif, system-ui, sans-serif',
                    fontSize: 11,
                },
                grid: { vertLines: { color: c.grid }, horzLines: { color: c.grid } },
                rightPriceScale: { borderColor: c.border },
                // IST-pinned time axis + crosshair label. Bars are UTC epoch seconds; we format in
                // Asia/Kolkata so the axis matches Indian session hours for every viewer.
                timeScale: {
                    borderColor: c.border,
                    timeVisible: true,
                    secondsVisible: false,
                    tickMarkFormatter: (t, tickType) => (tickType <= 2
                        ? istDate.format(new Date(t * 1000))
                        : istTime.format(new Date(t * 1000))),
                },
                localization: {
                    timeFormatter: (t) => istStamp.format(new Date(t * 1000)) + ' IST',
                },
                crosshair: { mode: 0 },
            });

            this.candle = this.chart.addSeries(CandlestickSeries, {
                upColor: '#16a34a', downColor: '#dc2626',
                borderUpColor: '#16a34a', borderDownColor: '#dc2626',
                wickUpColor: '#16a34a', wickDownColor: '#dc2626',
                // Current Price (Chart Visualization Spec Stage A, Tier 0) — a calm neutral dashed
                // line + axis label, the anchor the trader reads price against.
                priceLineVisible: true, priceLineWidth: 1, priceLineStyle: 2, priceLineColor: '#64748b',
            });

            this.vol = this.chart.addSeries(HistogramSeries, { priceFormat: { type: 'volume' }, priceScaleId: '' });
            this.vol.priceScale().applyOptions({ scaleMargins: { top: 0.85, bottom: 0 } });

            // v5: markers are a series primitive, not a series method. Create once; update via setMarkers().
            this.markers = createSeriesMarkers(this.candle, []);

            // Zone/segment primitive — attached once, fed by renderOverlays().
            this.shapes = overlayShapesPrimitive(this.chart, this.candle);
            this.candle.attachPrimitive(this.shapes);

            this.draw(initial, true);

            // Card ⇄ chart cross-highlight (Chart Visualization Spec §7 — "one system"). A 'zone-focus'
            // window event pulses the matching band; clicking a band emits the same event so the
            // corresponding card row lights up. Pure client-side, no server round-trip.
            this._onZoneFocus = (e) => this.focusBand(e && e.detail && e.detail.side);
            window.addEventListener('zone-focus', this._onZoneFocus);
            this.cleanups.push(() => window.removeEventListener('zone-focus', this._onZoneFocus));
            this.chart.subscribeClick((param) => {
                if (!param.point || !this.shapes) return;
                const id = this.shapes.zoneAtPrice(this.candle.coordinateToPrice(param.point.y));
                if (id) window.dispatchEvent(new CustomEvent('zone-focus', { detail: { side: id } }));
            });

            // Live wiring from the Livewire component. Livewire 3 delivers the dispatched params as an
            // object; we also tolerate the bare payload defensively.
            this.cleanups.push(Livewire.on('chart-reload', (p) => this.draw((p && p.chart) || p, true)));
            this.cleanups.push(Livewire.on('chart-tick', (p) => {
                const d = (p && p.tail !== undefined) ? p : (p && p[0]) || p;
                if (!d) return;
                if (d.symbol && this.instrument && d.symbol !== this.instrument) return; // ignore others
                this.upsert(d.tail);
            }));
        },

        // Full (re)draw — initial paint and timeframe switch. Fits the view once.
        draw(d, fit) {
            if (!d || !this.candle) return;
            this.hasData = d.hasData !== undefined ? !!d.hasData : (Array.isArray(d.bars) && d.bars.length > 0);
            const bars = d.bars || [];
            this.candle.setData(bars);
            this.vol.setData(d.volume || []);
            this.lastTime = d.lastBarTime ?? (bars.length ? bars[bars.length - 1].time : null);
            this.applyOverlays(d.overlays || []);
            if (fit) this.chart.timeScale().fitContent();
        },

        // Live tail upsert — never resets the zoom/scroll the user set. Only bars at/after the last
        // drawn bar are applied: lightweight-charts v5's series.update() THROWS on an older time
        // ("Cannot update oldest data"), and the tail deliberately carries a few trailing (already
        // drawn) bars, so the historical ones must be skipped rather than replayed.
        upsert(tail) {
            if (!tail || !this.candle) return;
            const floor = this.lastTime ?? -Infinity;
            let newest = floor;
            (tail.bars || []).forEach((b) => {
                if (b.time < floor) return;          // older than the last bar — v5 would throw
                this.candle.update(b);
                if (b.time > newest) newest = b.time;
            });
            (tail.volume || []).forEach((v) => {
                if (v.time < floor) return;
                this.vol.update(v);
            });
            if (newest !== -Infinity) this.lastTime = newest;
            if ((tail.bars || []).length) this.hasData = true;
            this.applyOverlays(tail.overlays || []);
        },

        // Ingest a fresh overlays payload: keep any visibility the user toggled, rebuild the legend,
        // then draw. Called on first paint, timeframe switch and every live tick.
        applyOverlays(sets) {
            const prev = {};
            this.layers.forEach((l) => { prev[l.key] = l.visible; });

            this.overlaySets = Array.isArray(sets) ? sets : [];
            this.layers = this.overlaySets.map((s) => ({
                key: s.key,
                title: s.title,
                visible: prev[s.key] !== undefined ? prev[s.key] : (s.visible !== false),
                interactive: !!(s.capabilities && s.capabilities.supportsInteraction),
            }));

            this.renderOverlays();
        },

        // Draw the retained overlay sets, honouring the legend's per-layer visibility. Idempotent:
        // clears prior handles first, so it is safe to call on every tick and every toggle.
        renderOverlays() {
            this.priceLines.forEach((h) => { try { this.candle.removePriceLine(h); } catch (e) { /* noop */ } });
            this.priceLines = [];
            const markers = [];
            const zones = [];
            const segments = [];

            const visible = {};
            this.layers.forEach((l) => { visible[l.key] = l.visible; });

            for (const set of this.overlaySets) {
                if (!set || visible[set.key] === false) continue;

                (set.lines || []).forEach((ln) => {
                    this.priceLines.push(this.candle.createPriceLine({
                        price: ln.price,
                        color: ln.color || '#64748b',
                        lineWidth: ln.width || 1,
                        lineStyle: LINE_STYLE[ln.style] ?? 0,
                        axisLabelVisible: true,
                        title: ln.label || '',
                    }));
                });

                (set.markers || []).forEach((m) => {
                    markers.push({
                        time: m.time,
                        position: m.position || 'aboveBar',
                        shape: m.shape || 'circle',
                        color: m.color || '#64748b',
                        text: m.text || '',
                    });
                });

                (set.zones || []).forEach((z) => zones.push(z));
                (set.segments || []).forEach((s) => segments.push(s));
            }

            // setMarkers replaces the full set each call, which is exactly the redraw semantics we want.
            this.markers.setMarkers(markers.sort((a, b) => a.time - b.time));
            // Feed the ISeriesPrimitive — it repaints (and tracks pan/zoom) from here.
            if (this.shapes) this.shapes.setData(zones, segments);
        },

        // Pulse a band for ~1.6s, then release. Triggered by the card row click (or a chart click,
        // which also lights the card row via the shared 'zone-focus' event).
        focusBand(side) {
            if (!this.shapes || !side) return;
            this.shapes.setFocus(side);
            clearTimeout(this._focusT);
            this._focusT = setTimeout(() => { if (this.shapes) this.shapes.setFocus(null); }, 1600);
        },

        // Legend interaction — flip a layer's visibility and redraw without refetching anything.
        toggleLayer(key) {
            const layer = this.layers.find((l) => l.key === key);
            if (layer) layer.visible = !layer.visible;
            this.renderOverlays();
        },

        palette() {
            const dark = document.documentElement.classList.contains('dark') ||
                document.documentElement.dataset.theme === 'dark';

            return dark
                ? { text: '#94a3b8', grid: 'rgba(148,163,184,0.10)', border: 'rgba(148,163,184,0.25)' }
                : { text: '#64748b', grid: 'rgba(100,116,139,0.10)', border: 'rgba(100,116,139,0.22)' };
        },

        destroy() {
            this.cleanups.forEach((off) => { try { off && off(); } catch (e) { /* noop */ } });
            if (this.chart) this.chart.remove();
            this.chart = null;
        },
    };
};
