CREATE TABLE sentinel_structure_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  dataset_id BIGINT UNSIGNED NOT NULL,
  version VARCHAR(32) NOT NULL,
  tf VARCHAR(8) NOT NULL,
  label VARCHAR(16) NOT NULL,
  direction VARCHAR(8) NOT NULL DEFAULT '',
  qualifier VARCHAR(32) NULL,
  ref_opened_at_ms BIGINT NOT NULL DEFAULT 0,
  ref_price DECIMAL(18,6) NULL,
  formed_at_ms BIGINT NOT NULL,
  confirmed_at_ms BIGINT NOT NULL,
  state_before VARCHAR(96) NOT NULL,
  state_after VARCHAR(96) NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_structure_events_identity (dataset_id, version, tf, label, direction, ref_opened_at_ms, confirmed_at_ms),
  KEY sentinel_structure_events_time (dataset_id, version, tf, confirmed_at_ms),
  CONSTRAINT sentinel_structure_events_dataset_fk FOREIGN KEY (dataset_id) REFERENCES sentinel_datasets (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
