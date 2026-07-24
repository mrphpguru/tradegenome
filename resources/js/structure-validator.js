// SMC Structure — visual validation overlay (docs/smc-engine-clasic/22, 27). Renders real candles
// with every detected fact: swings/BOS/CHoCH/mitigation as markers, FVG & order-block zones as
// translucent boxes drawn on a canvas synced to the chart's coordinate system. Read-only inspection.
window.structureValidator = function (initial) {
    return {
        chart: null, candle: null, ro: null, zones: [], symbol: initial.symbol, timeframe: initial.timeframe,
        loading: false, counts: {},

        async init() {
            const { createChart, CandlestickSeries, createSeriesMarkers } = await import('lightweight-charts');
            const el = this.$refs.chart;

            this.chart = createChart(el, {
                width: el.clientWidth, height: el.clientHeight,
                layout: { background: { type: 'solid', color: '#020617' }, textColor: '#94a3b8', fontFamily: 'ui-monospace, Menlo, monospace' },
                grid: { vertLines: { color: '#0f172a' }, horzLines: { color: '#0f172a' } },
                rightPriceScale: { borderColor: '#334155' },
                timeScale: { borderColor: '#334155', timeVisible: true, secondsVisible: false },
                crosshair: { mode: 0 },
            });
            this.candle = this.chart.addSeries(CandlestickSeries, {
                upColor: '#22c55e', downColor: '#ef4444', borderUpColor: '#22c55e',
                borderDownColor: '#ef4444', wickUpColor: '#22c55e', wickDownColor: '#ef4444',
            });
            // v5: markers are a series primitive, not a series method. Create once; update via setMarkers().
            this.markers = createSeriesMarkers(this.candle, []);

            // Canvas overlay for zone boxes, positioned over the chart.
            this.canvas = document.createElement('canvas');
            Object.assign(this.canvas.style, { position: 'absolute', inset: '0', pointerEvents: 'none' });
            el.style.position = 'relative';
            el.appendChild(this.canvas);

            this.ro = new ResizeObserver(() => { this.chart.applyOptions({ width: el.clientWidth, height: el.clientHeight }); this.sizeCanvas(); this.drawZones(); });
            this.ro.observe(el);
            this.chart.timeScale().subscribeVisibleTimeRangeChange(() => this.drawZones());

            await this.load();
        },

        async load() {
            this.loading = true;
            const res = await fetch(`/admin/structure/data/${this.symbol}/${this.timeframe}`, { headers: { Accept: 'application/json' } });
            const d = await res.json();
            this.loading = false;

            this.candle.setData(d.candles || []);
            this.markers.setMarkers((d.markers || []).map(m => ({ time: m.time, position: m.position, shape: m.shape, color: m.color, text: m.text })));
            this.zones = d.zones || [];
            this.counts = (d.markers || []).length + ' markers · ' + (d.zones || []).length + ' zones · ' + (d.candles || []).length + ' bars';
            this.chart.timeScale().fitContent();
            this.sizeCanvas();
            requestAnimationFrame(() => this.drawZones());
        },

        sizeCanvas() {
            const el = this.$refs.chart;
            this.canvas.width = el.clientWidth; this.canvas.height = el.clientHeight;
        },

        drawZones() {
            if (!this.canvas || !this.candle) return;
            const ctx = this.canvas.getContext('2d');
            ctx.clearRect(0, 0, this.canvas.width, this.canvas.height);
            const ts = this.chart.timeScale();
            for (const z of this.zones) {
                const x1 = ts.timeToCoordinate(z.from), x2 = ts.timeToCoordinate(z.to);
                const yTop = this.candle.priceToCoordinate(z.top), yBot = this.candle.priceToCoordinate(z.bottom);
                if (x1 == null || yTop == null || yBot == null) continue;
                const left = Math.min(x1, x2 == null ? this.canvas.width : x2);
                const right = (x2 == null ? this.canvas.width : Math.max(x1, x2));
                ctx.fillStyle = z.color;
                ctx.fillRect(left, Math.min(yTop, yBot), Math.max(2, right - left), Math.abs(yBot - yTop));
                ctx.fillStyle = '#e2e8f0'; ctx.font = '10px ui-monospace, Menlo, monospace';
                ctx.fillText(z.label, left + 3, Math.min(yTop, yBot) + 11);
            }
        },

        async pick(symbol, timeframe) {
            this.symbol = symbol; this.timeframe = timeframe;
            await this.load();
        },

        // Highlight the inspected fact: draw its level(s) and scroll it into view.
        focus(detail) {
            if (!this.candle) return;
            (this._focusLines || []).forEach(l => this.candle.removePriceLine(l));
            this._focusLines = [];
            for (const price of [detail.top, detail.bottom]) {
                if (price == null) continue;
                this._focusLines.push(this.candle.createPriceLine({ price: Number(price), color: '#0ea5e9', lineWidth: 1, lineStyle: 2, axisLabelVisible: true, title: 'selected' }));
            }
            if (detail.time) {
                this.chart.timeScale().scrollToPosition(0, false);
                this.chart.timeScale().setVisibleRange({ from: detail.time - 3600 * 6, to: detail.time + 3600 * 6 });
            }
        },
    };
};
