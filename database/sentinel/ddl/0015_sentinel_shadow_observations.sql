CREATE TABLE sentinel_shadow_observations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  assessed_at_ms BIGINT NOT NULL,
  data_as_of_ms BIGINT NOT NULL,
  freshness_ms INT NOT NULL,
  quality VARCHAR(16) NOT NULL,
  decision VARCHAR(32) NOT NULL,
  candidate_id BIGINT UNSIGNED NULL,
  payload JSON NOT NULL,
  payload_sha256 CHAR(64) NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_shadow_observations_identity (payload_sha256),
  KEY sentinel_shadow_observations_time (assessed_at_ms),
  CONSTRAINT sentinel_shadow_observations_candidate_fk FOREIGN KEY (candidate_id) REFERENCES sentinel_candidates (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
