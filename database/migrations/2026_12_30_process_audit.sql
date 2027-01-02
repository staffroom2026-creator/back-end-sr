-- Phase 1: apply only after managed recruitment and school onboarding migrations.
CREATE TABLE admin_processes (
 process_id varchar(80) PRIMARY KEY,
 actor_id varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL,
 action varchar(100) NOT NULL,
 entity_id varchar(300) NULL,
 batch_id varchar(80) NULL,
 related_process_id varchar(80) NULL,
 started_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_process_actor(actor_id,started_at),
 KEY idx_process_batch(batch_id),
 FOREIGN KEY(actor_id) REFERENCES initkey(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE admin_process_events (
 event_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
 process_id varchar(80) NOT NULL,
 event_type enum('started','committed','completed','failed','interrupted','outcome_unknown','reversed','delivery_failed','client_started','client_cancelled','client_submitted','client_interrupted','client_reviewed','client_network_unknown') NOT NULL,
 client_event_id char(64) UNIQUE NULL,
 http_status smallint unsigned NULL,
 created_at datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 FOREIGN KEY(process_id) REFERENCES admin_processes(process_id),
 KEY idx_event_process(process_id,event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE job_batches ADD COLUMN reversed_at datetime NULL,
 ADD COLUMN reversed_by varchar(300) COLLATE utf8mb4_unicode_ci NULL,
 ADD COLUMN reversal_process_id varchar(80) NULL;
CREATE TABLE admin_reversal_challenges (
 challenge_id varchar(80) PRIMARY KEY,
 actor_id varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL,
 batch_id varchar(80) NOT NULL,
 impact_hash char(64) NOT NULL,
 code_hash char(64) NOT NULL,
 attempts int unsigned NOT NULL DEFAULT 0,
 delivered tinyint(1) NOT NULL DEFAULT 0,
 expires_at datetime NOT NULL,
 used_at datetime NULL,
 created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(actor_id) REFERENCES initkey(user_id),
 FOREIGN KEY(batch_id) REFERENCES job_batches(batch_id),
 KEY idx_challenge_actor(actor_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
