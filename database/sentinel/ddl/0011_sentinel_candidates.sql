CREATE TABLE sentinel_candidates (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  dataset_id BIGINT UNSIGNED NULL,
  shadow_session VARCHAR(64) NOT NULL DEFAULT '',
  family VARCHAR(48) NOT NULL,
  family_version VARCHAR(32) NOT NULL,
  direction VARCHAR(8) NOT NULL,
  detected_at_ms BIGINT NOT NULL,
  context JSON NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  KEY sentinel_candidates_time (family, detected_at_ms),
  CONSTRAINT sentinel_candidates_dataset_fk FOREIGN KEY (dataset_id) REFERENCES sentinel_datasets (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
