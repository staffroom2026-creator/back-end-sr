ALTER TABLE teacher_profiles
    ADD COLUMN expertise LONGTEXT NULL,
    ADD COLUMN certifications LONGTEXT NULL,
    ADD COLUMN availability_preferences LONGTEXT NULL;

ALTER TABLE teacher_education
    ADD COLUMN education_level VARCHAR(100) NULL AFTER degree,
    ADD COLUMN start_month CHAR(2) NULL AFTER start_year,
    ADD COLUMN end_month CHAR(2) NULL AFTER end_year;

ALTER TABLE application_interviews
    ADD COLUMN teacher_response ENUM('pending', 'accepted', 'declined', 'reschedule_requested') NOT NULL DEFAULT 'pending' AFTER status,
    ADD COLUMN proposed_date DATE NULL AFTER teacher_response,
    ADD COLUMN proposed_time TIME NULL AFTER proposed_date,
    ADD COLUMN response_message TEXT NULL AFTER proposed_time;

CREATE TABLE teacher_profile_documents (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    document_id VARCHAR(64) NOT NULL,
    user_id VARCHAR(300) NOT NULL,
    category ENUM('supporting', 'certification', 'education') NOT NULL,
    record_id VARCHAR(300) NULL,
    name VARCHAR(255) NOT NULL,
    file_url VARCHAR(500) NOT NULL,
    mime_type VARCHAR(100) NOT NULL,
    file_size INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_teacher_profile_documents_document_id (document_id),
    KEY idx_teacher_profile_documents_user_category (user_id, category),
    KEY idx_teacher_profile_documents_record (user_id, category, record_id),
    CONSTRAINT fk_teacher_profile_documents_user
        FOREIGN KEY (user_id) REFERENCES initkey (user_id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
