CREATE TABLE sentinel_research_runs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  plan_hash CHAR(16) NOT NULL,
  dataset_id BIGINT UNSIGNED NOT NULL,
  period VARCHAR(16) NOT NULL,
  params JSON NOT NULL,
  code_version VARCHAR(64) NOT NULL,
  status VARCHAR(16) NOT NULL,
  started_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  finished_at TIMESTAMP(3) NULL,
  summary JSON NULL,
  UNIQUE KEY sentinel_research_runs_identity (plan_hash, dataset_id, period),
  CONSTRAINT sentinel_research_runs_dataset_fk FOREIGN KEY (dataset_id) REFERENCES sentinel_datasets (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
