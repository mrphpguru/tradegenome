CREATE TABLE sentinel_quality_runs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  dataset_id BIGINT UNSIGNED NOT NULL,
  definition VARCHAR(32) NOT NULL,
  verdict VARCHAR(16) NOT NULL,
  report_sha256 CHAR(64) NOT NULL,
  report_file VARCHAR(255) NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_quality_runs_identity (report_sha256),
  CONSTRAINT sentinel_quality_runs_dataset_fk FOREIGN KEY (dataset_id) REFERENCES sentinel_datasets (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
