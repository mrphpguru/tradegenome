CREATE TABLE sentinel_news_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_key VARCHAR(96) NOT NULL,
  event_type VARCHAR(32) NOT NULL,
  country CHAR(3) NOT NULL,
  catalog_version VARCHAR(16) NOT NULL,
  first_seen_ms BIGINT NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_news_events_identity (event_key),
  KEY sentinel_news_events_lookup (event_type, first_seen_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
