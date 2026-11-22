CREATE TABLE sentinel_regime_labels (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  dataset_id BIGINT UNSIGNED NOT NULL,
  version VARCHAR(32) NOT NULL,
  tf VARCHAR(8) NOT NULL,
  opened_at_ms BIGINT NOT NULL,
  at_ms BIGINT NOT NULL,
  label VARCHAR(32) NOT NULL,
  structure VARCHAR(32) NOT NULL,
  volatility VARCHAR(16) NOT NULL,
  atr DECIMAL(24,10) NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_regime_labels_identity (dataset_id, version, tf, opened_at_ms),
  KEY sentinel_regime_labels_time (dataset_id, tf, at_ms),
  CONSTRAINT sentinel_regime_labels_dataset_fk FOREIGN KEY (dataset_id) REFERENCES sentinel_datasets (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
