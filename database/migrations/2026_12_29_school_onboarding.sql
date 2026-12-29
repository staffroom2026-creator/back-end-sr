-- Apply AFTER 2026_12_28_school_claims.sql; back up and verify first.
-- Existing schools, memberships, users and application identities are unchanged.
ALTER TABLE school_memberships ADD COLUMN administrator_position varchar(120) DEFAULT NULL;
ALTER TABLE school_claim_requests ADD COLUMN administrator_position varchar(120) DEFAULT NULL;

CREATE TABLE school_onboarding_intents (
 user_id varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL PRIMARY KEY,
 created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
 completed_at datetime DEFAULT NULL,
 completed_school_id varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
 FOREIGN KEY (user_id) REFERENCES initkey(user_id),
 FOREIGN KEY (completed_school_id) REFERENCES schools(school_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Preserve legacy pending claim receipts, but never reopen setup for a former administrator.
INSERT INTO school_onboarding_intents(user_id)
SELECT DISTINCT c.user_id FROM school_claim_requests c
JOIN initkey u ON u.user_id=c.user_id
WHERE c.status='pending' AND u.role='user' AND u.deleted_at IS NULL
AND NOT EXISTS (SELECT 1 FROM school_memberships m WHERE m.user_id=c.user_id);
