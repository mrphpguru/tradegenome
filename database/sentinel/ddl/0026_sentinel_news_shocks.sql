CREATE TABLE sentinel_news_shocks (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  market VARCHAR(8) NOT NULL,
  shock_ms BIGINT NOT NULL,
  range_pts DECIMAL(18,6) NOT NULL,
  range_x DECIMAL(10,2) NOT NULL,
  volume_x DECIMAL(10,2) NULL,
  net_pts DECIMAL(18,6) NOT NULL,
  nearest_event_id BIGINT UNSIGNED NULL,
  offset_s INT NULL,
  attribution VARCHAR(16) NOT NULL,
  method_version VARCHAR(16) NOT NULL,
  run_ms BIGINT NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_news_shocks_identity (market, shock_ms, method_version),
  CONSTRAINT sentinel_news_shocks_event_fk FOREIGN KEY (nearest_event_id) REFERENCES sentinel_news_events (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
