CREATE TABLE sentinel_orderbook_samples (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  fetch_id BIGINT UNSIGNED NOT NULL,
  pair VARCHAR(32) NOT NULL,
  ts_ms BIGINT NOT NULL,
  best_bid DECIMAL(18,6) NOT NULL,
  best_ask DECIMAL(18,6) NOT NULL,
  bid_depth_10 DECIMAL(24,6) NOT NULL,
  ask_depth_10 DECIMAL(24,6) NOT NULL,
  age_ms INT NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_orderbook_samples_identity (pair, ts_ms),
  CONSTRAINT sentinel_orderbook_samples_fetch FOREIGN KEY (fetch_id) REFERENCES sentinel_fetches (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
