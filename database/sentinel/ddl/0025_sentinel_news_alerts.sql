CREATE TABLE sentinel_news_alerts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  dedup_key VARCHAR(160) NOT NULL,
  event_id BIGINT UNSIGNED NOT NULL,
  version_id BIGINT UNSIGNED NOT NULL,
  market VARCHAR(8) NOT NULL,
  stage VARCHAR(16) NOT NULL,
  reason VARCHAR(16) NOT NULL,
  position_key VARCHAR(96) NOT NULL DEFAULT '',
  stop_distance_pts DECIMAL(18,6) NULL,
  sent_ms BIGINT NOT NULL,
  telegram VARCHAR(16) NOT NULL,
  text_sha256 CHAR(64) NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_news_alerts_identity (dedup_key),
  KEY sentinel_news_alerts_lookup (market, sent_ms),
  CONSTRAINT sentinel_news_alerts_event_fk FOREIGN KEY (event_id) REFERENCES sentinel_news_events (id),
  CONSTRAINT sentinel_news_alerts_version_fk FOREIGN KEY (version_id) REFERENCES sentinel_news_event_versions (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
