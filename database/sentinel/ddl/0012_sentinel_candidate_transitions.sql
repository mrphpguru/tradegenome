CREATE TABLE sentinel_candidate_transitions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  candidate_id BIGINT UNSIGNED NOT NULL,
  state VARCHAR(32) NOT NULL,
  at_ms BIGINT NOT NULL,
  reason_code VARCHAR(64) NOT NULL,
  facts_used JSON NULL,
  levels JSON NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_candidate_transitions_identity (candidate_id, state, at_ms),
  CONSTRAINT sentinel_candidate_transitions_fk FOREIGN KEY (candidate_id) REFERENCES sentinel_candidates (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
