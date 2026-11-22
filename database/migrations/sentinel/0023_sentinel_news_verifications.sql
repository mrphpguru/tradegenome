CREATE TABLE sentinel_news_verifications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_id BIGINT UNSIGNED NOT NULL,
  verdict VARCHAR(16) NOT NULL,
  ff_utc_ms BIGINT NULL,
  official_utc_ms BIGINT NULL,
  official_source VARCHAR(32) NOT NULL DEFAULT '',
  detail VARCHAR(255) NOT NULL DEFAULT '',
  checked_ms BIGINT NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  KEY sentinel_news_verifications_lookup (event_id, checked_ms),
  CONSTRAINT sentinel_news_verifications_event_fk FOREIGN KEY (event_id) REFERENCES sentinel_news_events (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
