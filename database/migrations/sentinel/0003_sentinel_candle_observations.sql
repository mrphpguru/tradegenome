CREATE TABLE sentinel_candle_observations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  raw_candle_id BIGINT UNSIGNED NOT NULL,
  fetch_id BIGINT UNSIGNED NOT NULL,
  kind VARCHAR(16) NOT NULL,
  open DECIMAL(18,6) NOT NULL,
  high DECIMAL(18,6) NOT NULL,
  low DECIMAL(18,6) NOT NULL,
  close DECIMAL(18,6) NOT NULL,
  volume DECIMAL(24,6) NULL,
  content_sha256 CHAR(64) NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_candle_observations_identity (raw_candle_id, content_sha256),
  CONSTRAINT sentinel_candle_observations_raw FOREIGN KEY (raw_candle_id) REFERENCES sentinel_raw_candles (id),
  CONSTRAINT sentinel_candle_observations_fetch FOREIGN KEY (fetch_id) REFERENCES sentinel_fetches (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
