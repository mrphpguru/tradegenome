CREATE TABLE sentinel_news_excursions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_id BIGINT UNSIGNED NOT NULL,
  market VARCHAR(8) NOT NULL,
  release_ms BIGINT NOT NULL,
  ref_close DECIMAL(18,6) NOT NULL,
  down_1m DECIMAL(18,6) NOT NULL,
  up_1m DECIMAL(18,6) NOT NULL,
  down_5m DECIMAL(18,6) NOT NULL,
  up_5m DECIMAL(18,6) NOT NULL,
  path_json TEXT NOT NULL,
  path_sha256 CHAR(64) NOT NULL,
  method_version VARCHAR(16) NOT NULL,
  measured_ms BIGINT NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_news_excursions_identity (event_id, market, method_version),
  KEY sentinel_news_excursions_lookup (market, release_ms),
  CONSTRAINT sentinel_news_excursions_event_fk FOREIGN KEY (event_id) REFERENCES sentinel_news_events (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
