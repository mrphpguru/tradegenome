// Alpine factory for the Market Detail chart (Sprint 8 foundation).
//
// Candles only. The overlay pipeline is wired end to end — the server sends an `overlays` array on
// every payload and `renderOverlays()` iterates it — but no overlay provider is registered yet, so
// it is always empty. A future overlay (Price Structure, Liquidity, Option Walls, …) becomes a
// server-side ChartOverlayProvider; the branches below draw its primitives with zero changes here.
//
// lightweight-charts is dynamically imported so its ~45kb chunk loads only on pages with a chart.
// Alpine auto-calls init(); the blade must NOT also add x-init="init()".
window.marketDetailChart = function (initial) {
    return {
        chart: null,
        candle: null,
        vol: null,
        cleanups: [],
        overlayHandles: [],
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
            const { createChart } = LWC;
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
                timeScale: { borderColor: c.border, timeVisible: true, secondsVisible: false },
                crosshair: { mode: 0 },
            });

            this.candle = this.chart.addCandlestickSeries({
                upColor: '#16a34a', downColor: '#dc2626',
                borderUpColor: '#16a34a', borderDownColor: '#dc2626',
                wickUpColor: '#16a34a', wickDownColor: '#dc2626',
            });

            this.vol = this.chart.addHistogramSeries({ priceFormat: { type: 'volume' }, priceScaleId: '' });
            this.vol.priceScale().applyOptions({ scaleMargins: { top: 0.85, bottom: 0 } });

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
            this.candle.setData(d.bars || []);
            this.vol.setData(d.volume || []);
            this.renderOverlays(d.overlays || []);
            if (fit) this.chart.timeScale().fitContent();
        },

        // Live tail upsert — never resets the zoom/scroll the user set.
        upsert(tail) {
            if (!tail || !this.candle) return;
            (tail.bars || []).forEach((b) => this.candle.update(b));
            (tail.volume || []).forEach((v) => this.vol.update(v));
            if ((tail.bars || []).length) this.hasData = true;
            this.renderOverlays(tail.overlays || []);
        },

        // The overlay seam. Empty in Sprint 8. Each set carries lines / markers / zones / segments;
        // the draw calls are stubbed per kind so a registered provider renders with no change here.
        renderOverlays(sets) {
            this.overlayHandles.forEach((h) => { try { h.remove && h.remove(); } catch (e) { /* noop */ } });
            this.overlayHandles = [];
            if (!Array.isArray(sets) || sets.length === 0) return;

            for (const set of sets) {
                if (!set || set.visible === false) continue;
                // lines  → this.candle.createPriceLine({ price, title, color, lineStyle })
                // markers→ collect then this.candle.setMarkers([...])
                // zones  → shaded box primitive
                // segments → two-point line primitive
                // Implemented per overlay in Sprint 9+; intentionally inert now.
            }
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
