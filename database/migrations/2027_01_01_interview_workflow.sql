-- Run once after 2026_12_24_school_identity.sql. Back up the schema and rows before DDL.
-- Existing application interviews retain their IDs, job links and the original FK.
-- Direct meetings explicitly target an existing job and teacher, without creating
-- an application or claiming the teacher chose to apply.
ALTER TABLE application_interviews
  MODIFY COLUMN application_id VARCHAR(300) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
  MODIFY COLUMN status ENUM('scheduled','completed','cancelled','no_show') NOT NULL DEFAULT 'scheduled',
  ADD COLUMN direct_job_id VARCHAR(300) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN direct_teacher_id VARCHAR(300) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
  ADD COLUMN duration SMALLINT UNSIGNED NULL,
  ADD COLUMN platform VARCHAR(100) NULL,
  ADD COLUMN contact_name VARCHAR(150) NULL,
  ADD COLUMN contact_phone VARCHAR(40) NULL,
  ADD COLUMN contact_email VARCHAR(254) NULL,
  ADD COLUMN proposed_by ENUM('teacher','school') NULL,
  ADD COLUMN previous_response ENUM('pending','accepted') NULL,
  ADD COLUMN version INT UNSIGNED NOT NULL DEFAULT 1,
  ADD KEY idx_interview_direct_job (direct_job_id),
  ADD KEY idx_interview_direct_teacher (direct_teacher_id),
  ADD CONSTRAINT fk_interview_direct_job FOREIGN KEY (direct_job_id) REFERENCES jobs(job_id),
  ADD CONSTRAINT fk_interview_direct_teacher FOREIGN KEY (direct_teacher_id) REFERENCES initkey(user_id);

-- Only teachers could propose a time before this release.
UPDATE application_interviews SET proposed_by='teacher', previous_response='pending'
WHERE teacher_response='reschedule_requested' AND proposed_by IS NULL;
