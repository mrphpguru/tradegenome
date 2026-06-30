The current implementation is acceptable as a temporary state, but it is not the target architecture.

The target architecture is:

Live market data continuously builds and stores 1-minute candles during market hours.
Neo is the primary live source; SmartAPI is the automatic fallback.
Every completed minute is immediately available in market_candles.
After market close, historical APIs are used only to verify and repair the day's data, never as the primary source.
Historical reconciliation certifies the warehouse and fills any missed candles caused by outages or provider failures.

This ensures Strategy Lab, Forward Testing, Replay, AI, and future Live Trading all consume the same continuously updated canonical candle store.

That architecture is consistent with the "Zero Data Loss" goal you've been building toward. Historical APIs become the verification layer, while live data becomes the primary ingestion layer.