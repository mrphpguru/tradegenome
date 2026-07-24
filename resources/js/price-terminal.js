// Alpine factory for the MD-4 Price Terminal. Registered globally so the Blade
// `x-data="priceTerminal(...)"` can use it. lightweight-charts is dynamically
// imported, so its ~45kb chunk only loads on the terminal page, not app-wide.
window.priceTerminal = function (initial) {
    return {
        chart: null,
        candle: null,
        vol: null,
        ro: null,

        async init() {
            const { createChart, CandlestickSeries, HistogramSeries } = await import('lightweight-charts');
            const el = this.$refs.chart;

            this.chart = createChart(el, {
                width: el.clientWidth,
                height: el.clientHeight,
                layout: {
                    background: { type: 'solid', color: '#020617' },
                    textColor: '#94a3b8',
                    fontFamily: 'ui-monospace, SFMono-Regular, Menlo, monospace',
                },
                grid: { vertLines: { color: '#1e293b' }, horzLines: { color: '#1e293b' } },
                rightPriceScale: { borderColor: '#334155' },
                timeScale: { borderColor: '#334155', timeVisible: true, secondsVisible: false },
                crosshair: {
                    mode: 0,
                    vertLine: { color: '#64748b', labelBackgroundColor: '#0ea5e9' },
                    horzLine: { color: '#64748b', labelBackgroundColor: '#0ea5e9' },
                },
            });

            this.candle = this.chart.addSeries(CandlestickSeries, {
                upColor: '#22c55e', downColor: '#ef4444',
                borderUpColor: '#22c55e', borderDownColor: '#ef4444',
                wickUpColor: '#22c55e', wickDownColor: '#ef4444',
            });

            this.vol = this.chart.addSeries(HistogramSeries, { priceFormat: { type: 'volume' }, priceScaleId: '' });
            this.vol.priceScale().applyOptions({ scaleMargins: { top: 0.82, bottom: 0 } });

            this.ro = new ResizeObserver(() =>
                this.chart.applyOptions({ width: el.clientWidth, height: el.clientHeight }));
            this.ro.observe(el);

            this.draw(initial);
            Livewire.on('chart-data', (d) => this.draw(d));
        },

        draw(d) {
            if (!d || !this.candle) return;
            this.candle.setData(d.series || []);
            this.vol.setData(d.volume || []);
            this.chart.timeScale().fitContent();
        },
    };
};
