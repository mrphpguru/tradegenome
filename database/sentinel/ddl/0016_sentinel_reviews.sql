CREATE TABLE sentinel_reviews (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  review_date DATE NOT NULL,
  verdict VARCHAR(16) NOT NULL DEFAULT '',
  families JSON NULL,
  notes TEXT NULL,
  as_of_ms BIGINT NULL,
  snapshot VARCHAR(255) NOT NULL DEFAULT '',
  facts_sha256 CHAR(64) NOT NULL DEFAULT '',
  saved_from VARCHAR(16) NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  KEY sentinel_reviews_date (review_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
