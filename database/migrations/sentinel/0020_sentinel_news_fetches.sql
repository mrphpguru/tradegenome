CREATE TABLE sentinel_news_fetches (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  source VARCHAR(32) NOT NULL,
  url VARCHAR(255) NOT NULL,
  fetched_at_ms BIGINT NOT NULL,
  http_status SMALLINT NULL,
  etag VARCHAR(128) NOT NULL DEFAULT '',
  not_modified TINYINT(1) NOT NULL DEFAULT 0,
  rows_returned INT UNSIGNED NOT NULL DEFAULT 0,
  response_sha256 CHAR(64) NOT NULL DEFAULT '',
  client_version VARCHAR(64) NOT NULL,
  error VARCHAR(500) NOT NULL DEFAULT '',
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  KEY sentinel_news_fetches_lookup (source, fetched_at_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
