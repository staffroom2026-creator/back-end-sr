# Backend release and database migration order

This source review branch reconciles November teacher dashboard persistence, teacher invitations, document uploads and web push with December school identity, role-based internal administration, managed job batches and guest-school access. It retains the previous hardened authentication, production JWT configuration, health endpoint and GitHub CI.

Migration history is included for new installations. On an existing deployment, inspect the exact database schema first. The current deployment export reviewed on 28 December already includes both November migrations. Do not rerun installed migrations. For that baseline, the four pending migrations, in order, are:
1. database/migrations/2026_12_24_school_identity.sql
2. database/migrations/2026_12_28_managed_recruitment.sql
3. database/migrations/2026_12_28_school_claims.sql
4. database/migrations/2026_12_29_school_onboarding.sql

The final onboarding migration preserves existing claim receipts and stores school-representative positions separately from access roles. The new search-first signup must be released with this migration and corresponding frontend; the older signup contract is retained during cutover.

The identity migration appends the legacy account role user to allow a verified claimant without school membership, preserving existing enum values and order. It preserves existing school, job and recruitment identifiers. First run school_identity_preflight.sql and managed_recruitment_preflight.sql on the selected live database; verify current source, schema, aggregate referential integrity, and backup/restore. DDL auto-commits. Do not use --force. Deploy matched source and schema in an agreed maintenance window only.

Use the private environment for GUEST_ACCESS_SECRET, GUEST_FRONTEND_ORIGIN, and exact CORS origins. Verify the actual HTTPS email-link origin, browser-facing API origin, isolated backend/database and browser cookie acceptance; OTP-to-reload must preserve the original absolute ten-minute expiry. Verify existing document and CV access policies, and test mail with synthetic addresses before use.

No live database export, private keys, actual uploaded files or environment credentials are part of this change. The synthetic-only smoke scripts are intended for loopback fixtures and do not configure the normal local API or production.