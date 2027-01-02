-- Apply after 2026_12_28_managed_recruitment.sql.
CREATE TABLE school_claim_requests (
 claim_id varchar(80) PRIMARY KEY,
 school_id varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL,
 user_id varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL,
 submitted_name varchar(255) NOT NULL,
 status enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
 reviewed_by varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
 created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
 reviewed_at datetime NULL,
 UNIQUE KEY uq_claim_user(school_id,user_id),
 FOREIGN KEY(school_id) REFERENCES schools(school_id),
 FOREIGN KEY(user_id) REFERENCES initkey(user_id),
 FOREIGN KEY(reviewed_by) REFERENCES initkey(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;