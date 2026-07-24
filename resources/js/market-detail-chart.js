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

window.marketDetailChart = function (initial) {
    return {
        chart: null,
        candle: null,
        vol: null,
        markers: null,           // v5 series-markers primitive (createSeriesMarkers)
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
            });

            this.vol = this.chart.addSeries(HistogramSeries, { priceFormat: { type: 'volume' }, priceScaleId: '' });
            this.vol.priceScale().applyOptions({ scaleMargins: { top: 0.85, bottom: 0 } });

            // v5: markers are a series primitive, not a series method. Create once; update via setMarkers().
            this.markers = createSeriesMarkers(this.candle, []);

            this.draw(initial, true);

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

                // zones + segments → lightweight-charts v5 pane primitives (ISeriesPrimitive).
                // Deliberately not drawn yet — the overlays that need them land in a later sprint.
            }

            // setMarkers replaces the full set each call, which is exactly the redraw semantics we want.
            this.markers.setMarkers(markers.sort((a, b) => a.time - b.time));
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
