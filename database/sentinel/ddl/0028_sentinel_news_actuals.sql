CREATE TABLE sentinel_news_actuals (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(160) NOT NULL,
  actual VARCHAR(24) NOT NULL,
  source VARCHAR(32) NOT NULL,
  note VARCHAR(255) NOT NULL DEFAULT '',
  entered_ms BIGINT NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  KEY sentinel_news_actuals_lookup (event_id, entered_ms),
  CONSTRAINT sentinel_news_actuals_event_fk FOREIGN KEY (event_id) REFERENCES sentinel_news_events (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
