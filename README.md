# Smart Instructor Coordination and Workload Management System

PHP application for instructor availability, timetable/task coordination, workload reporting and UCSC academic workload review.

## Local development

- Use the PHP version supported by the selected local stack (the integration has been exercised with XAMPP PHP 8.2.12 and MariaDB 10.4.32).
- Configure the application database through an environment-specific `config/db.php`, copied from `config/db.example.php`, with `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` and `DB_PASS` supplied by the local PHP/Apache environment. `config/db.php` is ignored by Git. Never copy local credentials into version control. For isolated Apache browser testing, the filtered copy at `/opt/lampp/htdocs/ucsc-workload-test/` uses its disposable-only bootstrap and protected credential file outside Apache; preserve those files and do not point the copy at `smart_instructor_system`.
- Serve only the application document root. Keep `database/`, `docs/`, `scripts/`, `tests/`, `.git`, backups and reference spreadsheets outside the Apache document root. Review `.htaccess` and server configuration before exposing a host.
- Complete the existing user/role setup and log in with an account assigned through the application's user management interface.

### Isolated XAMPP browser test

The local filtered test copy is served at `http://localhost:81/ucsc-workload-test/` (the XAMPP Apache listener is configured on port 81). Start the XAMPP Apache and MariaDB services through the local XAMPP controls after restart. Confirm the disposable endpoint is the XAMPP socket `/opt/lampp/var/mysql/mysql.sock`, port `3307`, schema `ucsc_workload_disposable_42`, account `ucsc_test`; do not alter its external credential file or use the application copy for any other schema. The PHP bootstrap verifies the selected database identity and enforcement settings on each connection.

## Workload integration

The system keeps two measures distinct:

- **Operational workload** is scheduled/assigned working time used for weekly capacity, availability and conflict decisions.
- **UCSC academic workload** is calculated for an exact academic term revision using the versioned `ucsc-v1` calculator. Instructor views are self-scoped and published-only. Aggregate published distribution is restricted to the approved Chief Coordinator and Director capabilities. Draft mapping and roster confirmation do not publish records.

Timetable edits remain operational. Academic mapping and synchronization are explicit coordinator actions against a draft term. No timetable page-load or ordinary assignment operation silently synchronizes or publishes academic records. Recommendation ranking continues to use the existing operational ranking because coordinators do not have aggregate academic workload access under the approved role capability map.

## Database change review and release order

The SQL files under `database/` are review artifacts, not part of automatic application startup or deployment. Before any non-disposable release:

1. Verify the exact target server/schema, deployed schema and parent-key definitions using a separately approved read-only preflight. Never use a production credential in local tests.
2. Take and verify a restorable backup; rehearse against an isolated clone.
3. The base UCSC workload schema migration (`database/ucsc_workload_migration.sql`) is guarded to accept only `ucsc_workload_disposable_42`. It must remain excluded from automated deployment and cannot migrate `smart_instructor_system`. Production execution requires a separately reviewed production-specific guard and approved process. Disposable validation is not production authorization.
4. Review and authorize the timetable provenance/synchronization extension (`database/ucsc_timetable_sync_migration.sql`) only after the base schema is verified. It was validated in the disposable MariaDB schema; this does not authorize production execution.
5. Treat `database/timetable_requirements_finalized_disposable_migration.sql` as a separate, disposable-only legacy remediation. It is not a production migration and must not be applied to another schema without a separately reviewed target-specific migration.
6. Run the matching read-only verification scripts, compare operational row counts and constraints, then test with synthetic data in a transaction that is rolled back.
7. Keep synchronization and publication inactive until role authorization, lifecycle behavior, release target and rollback procedures have passed a separate review. Normal rollback disables application access and preserves academic history; do not tear down academic tables as a routine rollback.

Do not execute migration files through a web request or generic deployment hook. Use a reviewed, fail-fast MariaDB client procedure with an explicit expected database and stop on any error or partial DDL state.

## Validation

Offline PHP contract suites are in `tests/`. The MariaDB runners under `scripts/` are restricted to the named disposable database and require secure local interactive authentication. Read each runner's usage and guard before execution. The previous integration reports distinguish executed offline tests and disposable runtime results; they are not production certification.

## Known release limitations

- No production database migration or production database validation is authorized by this repository state.
- Academic publication activation and automated synchronization are disabled/not implemented as automatic behavior.
- The finalized-column remediation is disposable-only and separate from the academic migration.
- Academic ranking is not enabled for coordinator recommendations because the coordinator capability does not authorize aggregate academic workload reads; operational ranking remains the fallback.
- Preserve and review allocations with missing, pending or uncertain coverage. Do not infer zero workload from missing data.

## Suggested review/staging sequence

Review the feature branch and stage only the intended application, migration, test and documentation files. Inspect `git diff --cached` and verify that no credentials, local test artifacts, database dumps, spreadsheet copies or generated caches are staged. Commit and publish only after project-owner approval.
