-- Requires verified 2026_12_24_school_identity.sql first. DDL is not transactional.
CREATE TABLE internal_admin_roles (
 role_name varchar(50) NOT NULL PRIMARY KEY,
 permissions JSON NOT NULL,
 is_system tinyint(1) NOT NULL DEFAULT 0,
 created_by varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
 created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (created_by) REFERENCES initkey(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO internal_admin_roles(role_name,permissions,is_system) VALUES
('Super Admin','{}',1),
('Operations Admin','{"users":{"view":true,"edit":true},"schools":{"view":true,"edit":true},"jobs":{"view":true,"edit":true},"applications":{"view":true,"edit":true},"reports":{"view":true,"edit":true}}',1),
('Verification Admin','{"users":{"view":true,"edit":true},"schools":{"view":true,"edit":true},"jobs":{"view":true,"edit":true},"applications":{"view":true,"edit":true},"verification":{"view":true,"edit":true}}',1),
('Support Admin','{"users":{"view":true,"edit":true},"schools":{"view":true,"edit":true},"applications":{"view":true,"edit":true},"reports":{"view":true,"edit":true}}',1);
ALTER TABLE internal_admin_profiles MODIFY admin_role varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Support Admin';
ALTER TABLE internal_admin_invitations ADD COLUMN temporary_password_hash varchar(255) NULL, ADD COLUMN activation_attempts int unsigned NOT NULL DEFAULT 0, ADD COLUMN delivery_status varchar(20) NOT NULL DEFAULT 'pending';
CREATE TABLE job_batches (
 batch_id varchar(80) PRIMARY KEY,
 school_id varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL,
 created_by_user_id varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL,
 request_key char(64) NOT NULL,
 status enum('published','closed') NOT NULL DEFAULT 'published',
 created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_batch_request(created_by_user_id,request_key),
 UNIQUE KEY uq_batch_school(batch_id,school_id),
 FOREIGN KEY (school_id) REFERENCES schools(school_id),
 FOREIGN KEY (created_by_user_id) REFERENCES initkey(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE jobs ADD COLUMN batch_id varchar(80) COLLATE utf8mb4_unicode_ci NULL,
 ADD COLUMN publisher_type enum('school','staffroom') NOT NULL DEFAULT 'school',
 ADD COLUMN application_type enum('marketplace','A','B','C') NOT NULL DEFAULT 'marketplace',
 ADD KEY idx_guest_jobs(school_id,application_type,status),
 ADD CONSTRAINT fk_sr_batch_school FOREIGN KEY (batch_id,school_id) REFERENCES job_batches(batch_id,school_id);
CREATE TABLE school_guest_grants (
 grant_id varchar(80) PRIMARY KEY, school_id varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL UNIQUE,
 contact_email varchar(255) NOT NULL, status enum('active','revoked') NOT NULL DEFAULT 'active',
 issued_by varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL, created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
 revoked_at datetime NULL, FOREIGN KEY(school_id) REFERENCES schools(school_id), FOREIGN KEY(issued_by) REFERENCES initkey(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE guest_access_links (
 link_id varchar(80) PRIMARY KEY, grant_id varchar(80) NOT NULL, token_hash char(64) NOT NULL UNIQUE,
 expires_at datetime NOT NULL, used_at datetime NULL, revoked_at datetime NULL,
 created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(grant_id) REFERENCES school_guest_grants(grant_id),
 KEY idx_grant_created(grant_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE guest_otp_challenges (
 challenge_id varchar(80) PRIMARY KEY, link_id varchar(80) NOT NULL,
 browser_hash char(64) NOT NULL, code_hash char(64) NOT NULL,
 attempts int unsigned NOT NULL DEFAULT 0, expires_at datetime NOT NULL, used_at datetime NULL,
 created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(link_id) REFERENCES guest_access_links(link_id),
 KEY idx_link_otp(link_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE guest_sessions (
 session_id varchar(80) PRIMARY KEY, grant_id varchar(80) NOT NULL, browser_hash char(64) NOT NULL,
 link_id varchar(80) NOT NULL, expires_at datetime NOT NULL, revoked_at datetime NULL,
 created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(grant_id) REFERENCES school_guest_grants(grant_id),
 FOREIGN KEY(link_id) REFERENCES guest_access_links(link_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE guest_email_deliveries (
 delivery_id varchar(80) PRIMARY KEY, grant_id varchar(80) NOT NULL, link_id varchar(80) NULL,
 batch_id varchar(80) NULL, kind enum('publication','new_link','otp') NOT NULL, status enum('pending','sent','failed') NOT NULL DEFAULT 'pending',
 created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, sent_at datetime NULL,
 FOREIGN KEY(grant_id) REFERENCES school_guest_grants(grant_id), FOREIGN KEY(link_id) REFERENCES guest_access_links(link_id),
 FOREIGN KEY(batch_id) REFERENCES job_batches(batch_id), KEY idx_guest_mail_rate(grant_id,kind,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO internal_admin_permissions(permission_id,user_id,module_name,permissions)
SELECT CONCAT('PRM-',SHA2(CONCAT(p.user_id,'|',m.module_name),256)),p.user_id,m.module_name,JSON_EXTRACT(p.permissions,CONCAT('$.',m.module_name))
FROM internal_admin_profiles p CROSS JOIN (
 SELECT 'users' module_name UNION ALL SELECT 'schools' UNION ALL SELECT 'jobs' UNION ALL SELECT 'applications'
 UNION ALL SELECT 'verification' UNION ALL SELECT 'reports' UNION ALL SELECT 'settings'
) m WHERE p.admin_role<>'Super Admin' AND JSON_VALID(p.permissions)
 AND JSON_TYPE(JSON_EXTRACT(p.permissions,CONCAT('$.',m.module_name)))='OBJECT';
