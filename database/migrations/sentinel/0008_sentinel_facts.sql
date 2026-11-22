CREATE TABLE sentinel_facts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  dataset_id BIGINT UNSIGNED NOT NULL,
  definition VARCHAR(32) NOT NULL,
  params_hash CHAR(16) NOT NULL,
  fact_key CHAR(16) NOT NULL,
  kind VARCHAR(32) NOT NULL,
  tf VARCHAR(8) NOT NULL,
  side VARCHAR(16) NOT NULL,
  price DECIMAL(18,6) NOT NULL,
  formed_at_ms BIGINT NOT NULL,
  confirmed_at_ms BIGINT NOT NULL,
  derived_from JSON NULL,
  attributes JSON NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_facts_identity (dataset_id, definition, params_hash, fact_key),
  KEY sentinel_facts_time (dataset_id, tf, confirmed_at_ms),
  CONSTRAINT sentinel_facts_dataset_fk FOREIGN KEY (dataset_id) REFERENCES sentinel_datasets (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
