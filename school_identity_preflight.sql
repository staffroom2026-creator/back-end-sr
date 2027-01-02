-- Read-only preflight for the current hosted Staffroom DB.
-- Select the correct database in phpMyAdmin first. Share schema metadata and
-- these aggregate counts only, not personal records or credential values.
SELECT DATABASE() AS selected_schema, VERSION() AS engine_version;
SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLLATION_NAME
FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
AND TABLE_NAME IN ('initkey','school_profiles','jobs','application_interviews','saved_teachers','school_verifications','teacher_invitations','teacher_profile_views','notifications','email_templates','internal_school_status_history')
ORDER BY TABLE_NAME,ORDINAL_POSITION;
SELECT TABLE_NAME,COLUMN_NAME,CONSTRAINT_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME
FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE()
AND REFERENCED_TABLE_NAME IS NOT NULL AND TABLE_NAME IN ('school_profiles','jobs','application_interviews','saved_teachers','school_verifications','teacher_invitations','teacher_profile_views','notifications','email_templates','internal_school_status_history')
ORDER BY TABLE_NAME,CONSTRAINT_NAME;
SELECT 'duplicate school owners' AS check_name,COUNT(*) AS problems FROM (SELECT user_id FROM school_profiles GROUP BY user_id HAVING COUNT(*)>1) x
UNION ALL SELECT 'profile missing user',COUNT(*) FROM school_profiles s LEFT JOIN initkey u ON u.user_id=s.user_id WHERE u.user_id IS NULL
UNION ALL SELECT 'jobs missing school',COUNT(*) FROM jobs j LEFT JOIN school_profiles s ON s.user_id=j.school_id WHERE s.user_id IS NULL
UNION ALL SELECT 'interviews missing school',COUNT(*) FROM application_interviews r LEFT JOIN school_profiles s ON s.user_id=r.school_user_id WHERE s.user_id IS NULL
UNION ALL SELECT 'saved teachers missing school',COUNT(*) FROM saved_teachers r LEFT JOIN school_profiles s ON s.user_id=r.school_user_id WHERE s.user_id IS NULL
UNION ALL SELECT 'verifications missing school',COUNT(*) FROM school_verifications r LEFT JOIN school_profiles s ON s.user_id=r.school_user_id WHERE s.user_id IS NULL
UNION ALL SELECT 'teacher invitations missing school',COUNT(*) FROM teacher_invitations r LEFT JOIN school_profiles s ON s.user_id=r.school_user_id WHERE s.user_id IS NULL
UNION ALL SELECT 'teacher views missing school',COUNT(*) FROM teacher_profile_views r LEFT JOIN school_profiles s ON s.user_id=r.school_user_id WHERE s.user_id IS NULL;
SELECT COUNT(*) AS school_count FROM school_profiles;
SELECT COUNT(*) AS jobs_count FROM jobs;
SELECT COUNT(*) AS application_count FROM applications;
SELECT COUNT(*) AS interviews_count FROM application_interviews;
SELECT COUNT(*) AS invitation_count FROM teacher_invitations;
