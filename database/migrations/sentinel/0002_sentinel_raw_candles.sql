CREATE TABLE sentinel_raw_candles (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  pair VARCHAR(32) NOT NULL,
  resolution VARCHAR(8) NOT NULL,
  open_ms BIGINT NOT NULL,
  opened_at DATETIME(3) AS (TIMESTAMPADD(MICROSECOND, open_ms * 1000, '1970-01-01 00:00:00.000')) STORED,
  open DECIMAL(18,6) NOT NULL,
  high DECIMAL(18,6) NOT NULL,
  low DECIMAL(18,6) NOT NULL,
  close DECIMAL(18,6) NOT NULL,
  volume DECIMAL(24,6) NULL,
  content_sha256 CHAR(64) NOT NULL,
  first_fetch_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_raw_candles_identity (pair, resolution, open_ms),
  KEY sentinel_raw_candles_time (resolution, opened_at),
  CONSTRAINT sentinel_raw_candles_fetch FOREIGN KEY (first_fetch_id) REFERENCES sentinel_fetches (id),
  CONSTRAINT sentinel_raw_candles_ohlc CHECK (low <= open AND low <= close AND high >= open AND high >= close)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
