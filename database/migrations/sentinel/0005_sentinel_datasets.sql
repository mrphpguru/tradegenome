CREATE TABLE sentinel_datasets (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  dataset_key VARCHAR(32) NOT NULL,
  definition VARCHAR(32) NOT NULL,
  history_start_ms BIGINT NOT NULL,
  params JSON NOT NULL,
  raw_max_id BIGINT UNSIGNED NOT NULL,
  content_sha256 CHAR(64) NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_datasets_identity (dataset_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
