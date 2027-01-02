# Staffroom school identity rollout (not a production deployment)

## Scope
- `initkey` remains authentication/identity state. `user_profiles` supplies personal display data.
- Legacy non-secret profile columns remain mirrored by database triggers until all legacy direct SQL has been reconciled; do not remove them during this migration.
- `schools` is the durable institution. Existing school identifiers are retained deliberately so historical job, application, interview, invitation and saved-teacher references are preserved; new schools use their own unrelated SCH identifiers.
- `roles`, `user_roles`, and scoped `school_memberships` resolve dashboard access. Existing onboarding creates a new school and immediately attaches its creator inside the registration transaction.
- An internal administrator with schools.edit can revoke or assign existing verified users. V1 allows one active school membership per school and per person; revoke before replacement. Teachers retain their base teacher role. Revocation never deletes an account or school.
- School recruitment notifications are scoped to the institution, not the original recipient.
- Existing frontend screens are retained. The frontend is backward-compatible with the older hosted API (membership controls stay hidden until the new endpoint is supported).

## Before touching Truehost/cPanel
1. Use the read-only `school_identity_preflight.sql` in the selected hosted database. Compare the actual schema, constraints and aggregate orphan counts with the migration. Zero orphan counts required; resolve discrepancies without deleting history. Check `email_templates` if present and its school references, and existing notification types. Ensure the current hosted PHP files correspond to the same baseline.
2. Take a tested backup of **the entire database and existing API source**. Do not upload local .env, real data, logs, uploads, credentials or this synthetic test DB. Confirm maintenance and rollback arrangements; DDL auto-commits.
3. First rehearse the migration and the PHP file changes against an isolated copy/schema with fabricated data. Apply the SQL once, stop on the first error. It creates independent institutions, backfills memberships/profiles and repoints foreign keys; the legacy school_profiles table stays as a snapshot.
4. In an agreed maintenance window only, apply the verified migration and deploy the changed API files together. Do not deploy the source independently of the schema or run the migration twice. Verify counts, OAuth/JWT login if applicable, profile updates, job posting, teacher application, interview, invitation, school notification, revoke and reassign. Check that a stale school token receives 403 for school-only routes.
5. If rollback is necessary, restore the database and matched pre-migration API files together from backup; DDL is not transactionally reversible. Keep main unchanged until team approval.

## Local test method
The migration's core DDL was run using schema extracted from the November snapshot (no INSERT data from the dump) on a loopback-only synthetic MariaDB fixture. An unrelated MySQL generated teacher-experience hash was normalized for MariaDB fixture compatibility. `tests/school_identity_smoke.php` uses a strict fixture-only database name and synthetic users/jobs, and never loads production configuration or sends mail. The unused legacy VTU Users.php controller already has syntax errors and is deliberately excluded from this release.

**Important:** The actual hosted schema, hosted API version and end-to-end email/notification delivery are not verified. No production data or cPanel files were modified.
