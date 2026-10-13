CREATE TABLE sentinel_quality_findings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  run_id BIGINT UNSIGNED NOT NULL,
  check_code VARCHAR(16) NOT NULL,
  kind VARCHAR(64) NOT NULL,
  at_ms BIGINT NULL,
  detail JSON NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  KEY sentinel_quality_findings_run (run_id, check_code),
  CONSTRAINT sentinel_quality_findings_run_fk FOREIGN KEY (run_id) REFERENCES sentinel_quality_runs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
