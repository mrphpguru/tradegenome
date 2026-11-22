CREATE TABLE sentinel_news_overrides (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_key VARCHAR(96) NOT NULL,
  action VARCHAR(16) NOT NULL,
  event_type VARCHAR(32) NOT NULL DEFAULT '',
  scheduled_utc_ms BIGINT NULL,
  markets VARCHAR(64) NOT NULL DEFAULT '',
  tier TINYINT UNSIGNED NULL,
  reason VARCHAR(255) NOT NULL,
  entered_ms BIGINT NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  KEY sentinel_news_overrides_lookup (event_key, entered_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
