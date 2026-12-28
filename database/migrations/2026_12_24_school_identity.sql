-- School identity cutover. DO NOT apply against live data before schema
-- comparison, a tested backup/restore and an app maintenance window.
-- Existing school IDs retain their values, but now reference institutions.
-- The old school_profiles table remains a pre-cutover snapshot.
-- DDL auto-commits in MySQL. Stop on ANY error; do not run with --force.
-- Extend legacy account role enum without changing existing values or ordinals.
ALTER TABLE initkey MODIFY role enum('teacher','school','admin','police','user') COLLATE utf8mb4_unicode_ci NOT NULL;

CREATE TABLE user_profiles (
 user_id varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL PRIMARY KEY,
 first_name varchar(255) NOT NULL DEFAULT '',
 last_name varchar(255) NOT NULL DEFAULT '',
 full_name varchar(255) NOT NULL DEFAULT '',
 phone varchar(50) DEFAULT NULL,
 profile_photo varchar(500) DEFAULT NULL,
 notification_preferences text,
 updated_at timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 CONSTRAINT fk_sr_user_profile_user FOREIGN KEY (user_id) REFERENCES initkey(user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO user_profiles (user_id,first_name,last_name,full_name,phone,profile_photo,notification_preferences)
SELECT user_id,first_name,last_name,full_name,phone,profile_photo,notification_preferences FROM initkey;

CREATE TABLE roles (
 role_code varchar(30) NOT NULL PRIMARY KEY,
 display_name varchar(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO roles VALUES ('user','User'),('teacher','Teacher'),('school','School Administrator'),('admin','Platform Administrator'),('police','Internal Administrator');
CREATE TABLE user_roles (
 user_id varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL,
 role_code varchar(30) NOT NULL,
 PRIMARY KEY (user_id,role_code),
 FOREIGN KEY (user_id) REFERENCES initkey(user_id) ON DELETE CASCADE,
 FOREIGN KEY (role_code) REFERENCES roles(role_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO user_roles SELECT user_id,'user' FROM initkey;
INSERT INTO user_roles SELECT user_id,role FROM initkey WHERE role IN ('teacher','admin','police');

CREATE TABLE schools LIKE school_profiles;
INSERT INTO schools SELECT * FROM school_profiles;
ALTER TABLE schools CHANGE user_id school_id varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL,
 ADD COLUMN email varchar(255) DEFAULT NULL,
 ADD COLUMN phone varchar(50) DEFAULT NULL;
UPDATE schools s JOIN initkey u ON u.user_id=s.school_id SET s.email=u.email,s.phone=u.phone;

CREATE TABLE school_memberships (
 school_id varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL,
 user_id varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL,
 role_code varchar(30) NOT NULL DEFAULT 'school',
 status enum('active','revoked') NOT NULL DEFAULT 'active',
 assigned_by varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
 assigned_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
 revoked_by varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
 revoked_at datetime DEFAULT NULL,
 active_user varchar(300) COLLATE utf8mb4_unicode_ci GENERATED ALWAYS AS (CASE WHEN status='active' THEN user_id ELSE NULL END) STORED,
 active_school varchar(300) COLLATE utf8mb4_unicode_ci GENERATED ALWAYS AS (CASE WHEN status='active' THEN school_id ELSE NULL END) STORED,
 PRIMARY KEY (school_id,user_id),
 UNIQUE KEY uq_sr_active_user(active_user),
 UNIQUE KEY uq_sr_active_school(active_school),
 FOREIGN KEY (school_id) REFERENCES schools(school_id),
 FOREIGN KEY (user_id) REFERENCES initkey(user_id),
 FOREIGN KEY (role_code) REFERENCES roles(role_code),
 FOREIGN KEY (assigned_by) REFERENCES initkey(user_id),
 FOREIGN KEY (revoked_by) REFERENCES initkey(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO school_memberships (school_id,user_id,assigned_by,status)
SELECT s.school_id,u.user_id,NULL,CASE WHEN u.deleted_at IS NOT NULL OR u.status='deleted' THEN 'revoked' ELSE 'active' END
FROM schools s JOIN initkey u ON u.user_id=s.school_id;

-- Repoint institution references; values and job/application IDs are unchanged.
ALTER TABLE jobs DROP FOREIGN KEY fk_jobs_school_initkey,
 ADD CONSTRAINT fk_sr_jobs_school FOREIGN KEY (school_id) REFERENCES schools(school_id);
ALTER TABLE application_interviews DROP FOREIGN KEY fk_interview_school,
 ADD CONSTRAINT fk_sr_interview_school FOREIGN KEY (school_user_id) REFERENCES schools(school_id);
ALTER TABLE saved_teachers DROP FOREIGN KEY fk_saved_teacher_school,
 ADD CONSTRAINT fk_sr_saved_teacher_school FOREIGN KEY (school_user_id) REFERENCES schools(school_id);
ALTER TABLE school_verifications DROP FOREIGN KEY fk_verif_school_user,
 ADD CONSTRAINT fk_sr_verif_school FOREIGN KEY (school_user_id) REFERENCES schools(school_id);
ALTER TABLE teacher_invitations DROP FOREIGN KEY fk_invitation_school,
 ADD CONSTRAINT fk_sr_invitation_school FOREIGN KEY (school_user_id) REFERENCES schools(school_id);
ALTER TABLE teacher_profile_views DROP FOREIGN KEY fk_teacher_profile_views_school,
 ADD CONSTRAINT fk_sr_view_school FOREIGN KEY (school_user_id) REFERENCES schools(school_id);
-- Email templates are absent in the November snapshot but may exist on hosting.
CREATE TABLE IF NOT EXISTS email_templates (
 template_id varchar(300) COLLATE utf8mb4_unicode_ci PRIMARY KEY,
 school_user_id varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL,
 name varchar(255) NOT NULL,
 subject varchar(255) NOT NULL,
 body text NOT NULL,
 cta_label varchar(255) DEFAULT NULL,
 cta_url varchar(500) DEFAULT NULL,
 created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @sr_old_template_fk = (SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='email_templates' AND COLUMN_NAME='school_user_id' AND REFERENCED_TABLE_NAME='initkey' LIMIT 1);
SET @sr_template_drop = IF(@sr_old_template_fk IS NULL, 'SELECT 1', CONCAT('ALTER TABLE email_templates DROP FOREIGN KEY ', @sr_old_template_fk));
PREPARE sr_stmt FROM @sr_template_drop; EXECUTE sr_stmt; DEALLOCATE PREPARE sr_stmt;
ALTER TABLE email_templates ADD CONSTRAINT fk_sr_template_school FOREIGN KEY(school_user_id) REFERENCES schools(school_id);
ALTER TABLE jobs ADD COLUMN created_by_user_id varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
 ADD CONSTRAINT fk_sr_job_creator FOREIGN KEY (created_by_user_id) REFERENCES initkey(user_id) ON DELETE SET NULL;
-- Historical creator is not inferred; new writes set the actual actor.

ALTER TABLE notifications MODIFY user_id varchar(300) COLLATE utf8mb4_unicode_ci NULL,
 ADD COLUMN school_id varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
 ADD KEY idx_sr_notification_school(school_id),
 ADD CONSTRAINT fk_sr_notification_school FOREIGN KEY(school_id) REFERENCES schools(school_id);
UPDATE notifications n JOIN schools s ON n.user_id=s.school_id SET n.school_id=s.school_id;

-- Transitional mirrors: legacy write paths still work while API reads personal data
-- from user_profiles. Do not drop legacy columns until all direct SQL is reconciled.
DELIMITER //
CREATE TRIGGER sr_identity_after_insert AFTER INSERT ON initkey FOR EACH ROW
BEGIN
 INSERT INTO user_profiles(user_id,first_name,last_name,full_name,phone,profile_photo,notification_preferences)
 VALUES (NEW.user_id,NEW.first_name,NEW.last_name,NEW.full_name,NEW.phone,NEW.profile_photo,NEW.notification_preferences);
 INSERT INTO user_roles VALUES (NEW.user_id,'user');
 IF NEW.role IN ('teacher','admin','police') THEN
   INSERT INTO user_roles VALUES(NEW.user_id,NEW.role);
 END IF;
END//
CREATE TRIGGER sr_identity_after_update AFTER UPDATE ON initkey FOR EACH ROW
BEGIN
 UPDATE user_profiles SET first_name=NEW.first_name,last_name=NEW.last_name,full_name=NEW.full_name,phone=NEW.phone,profile_photo=NEW.profile_photo,notification_preferences=NEW.notification_preferences WHERE user_id=NEW.user_id;
 IF OLD.role <> NEW.role THEN
   DELETE FROM user_roles WHERE user_id=NEW.user_id AND role_code IN ('teacher','admin','police');
   IF NEW.role IN ('teacher','admin','police') THEN
      INSERT INTO user_roles VALUES (NEW.user_id,NEW.role);
   END IF;
 END IF;
END//
DELIMITER ;
