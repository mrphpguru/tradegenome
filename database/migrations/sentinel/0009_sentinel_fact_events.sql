CREATE TABLE sentinel_fact_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  fact_id BIGINT UNSIGNED NOT NULL,
  kind VARCHAR(16) NOT NULL,
  at_ms BIGINT NOT NULL,
  attributes JSON NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_fact_events_identity (fact_id, kind, at_ms),
  KEY sentinel_fact_events_time (at_ms),
  CONSTRAINT sentinel_fact_events_fact_fk FOREIGN KEY (fact_id) REFERENCES sentinel_facts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
