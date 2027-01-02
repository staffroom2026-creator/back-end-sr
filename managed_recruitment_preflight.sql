-- READ ONLY; report schema metadata, not user records.
SELECT DATABASE() AS database_name, VERSION() AS database_version;
SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA=DATABASE() AND (
TABLE_NAME IN ('schools','school_memberships','internal_admin_roles','job_batches','school_guest_grants','guest_access_links','guest_otp_challenges','guest_sessions','guest_email_deliveries','school_claim_requests')
OR (TABLE_NAME='jobs' AND COLUMN_NAME IN ('school_id','created_by_user_id','batch_id','publisher_type','application_type','status','application_deadline'))
OR (TABLE_NAME='internal_admin_profiles' AND COLUMN_NAME IN ('admin_role','permissions','status'))
OR (TABLE_NAME='internal_admin_invitations' AND COLUMN_NAME IN ('temporary_password_hash','activation_attempts','delivery_status'))
OR (TABLE_NAME='teacher_profiles' AND COLUMN_NAME IN ('expertise','certifications','availability_preferences','cv_url'))
OR (TABLE_NAME='teacher_education' AND COLUMN_NAME IN ('education_level','start_month','end_month'))
OR (TABLE_NAME='application_interviews' AND COLUMN_NAME IN ('teacher_response','proposed_date','proposed_time','response_message'))
OR (TABLE_NAME='teacher_profile_documents' AND COLUMN_NAME='document_id'))
ORDER BY TABLE_NAME,ORDINAL_POSITION;
SELECT TABLE_NAME,CONSTRAINT_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME
FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE()
AND TABLE_NAME IN ('schools','school_memberships','jobs','applications','internal_admin_profiles','school_guest_grants','guest_sessions','job_batches','school_claim_requests')
AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME,CONSTRAINT_NAME,ORDINAL_POSITION;