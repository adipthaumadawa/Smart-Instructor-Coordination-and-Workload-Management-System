# Smart Instructor Coordination and Workload Management System

PHP application for instructor availability, timetable/task coordination, workload reporting and UCSC academic workload review.

## Local development

- Use the PHP version supported by the selected local stack (the integration has been exercised with XAMPP PHP 8.2.12 and MariaDB 10.4.32).
- Configure the application database through an environment-specific `config/db.php`, copied from `config/db.example.php`, with `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` and `DB_PASS` supplied by the local PHP/Apache environment. `config/db.php` is ignored by Git. Never copy local credentials into version control.
- Serve only the application document root. Keep `database/`, `docs/`, `scripts/`, `tests/`, `.git`, backups and reference spreadsheets outside the Apache document root. Review `.htaccess` and server configuration before exposing a host.
- Complete the existing user/role setup and log in with an account assigned through the application's user management interface.

## Workload integration

The system keeps two measures distinct:

- **Operational workload** is scheduled/assigned working time used for weekly capacity, availability and conflict decisions.
- **UCSC academic workload** is calculated for an exact academic term revision using the versioned `ucsc-v1` calculator. Instructor views are self-scoped and published-only. Aggregate published distribution is restricted to the approved Chief Coordinator and Director capabilities. Draft mapping and roster confirmation do not publish records.

Timetable edits remain operational. Academic mapping and synchronization are explicit coordinator actions against a draft term. No timetable page-load or ordinary assignment operation silently synchronizes or publishes academic records. Recommendation ranking continues to use the existing operational ranking because coordinators do not have aggregate academic workload access under the approved role capability map.

## Local database setup and upgrades

Follow the [team database guide](docs/TEAM_DATABASE_MIGRATION.md) for existing installations, first-time setup, backup and recovery. Use `php scripts/team_database.php` from a terminal. The upgrade verifies a fresh backup on an isolated schema before changing the selected local database. A completed installation reports **35 tables, 0 pending**.

Keep the original UCSC workload, timetable sync and finalized remediation SQL restricted to their named disposable target. The team tool uses a separate reviewed schema contract. Never import the startup SQL over existing data or run migrations from web requests or deployment hooks.

## Validation

Offline PHP contract suites are in `tests/`. The original UCSC MariaDB runners under `scripts/` are restricted to the named disposable database and require secure local interactive authentication. Read each runner's usage and guard before execution. The previous integration reports distinguish executed offline tests and disposable runtime results; they are not production certification.

## Known release limitations

- No production database migration or production database validation is authorized by this repository state.
- Academic publication activation and automated synchronization are disabled/not implemented as automatic behavior.
- The legacy finalized SQL remains disposable-only. The team runner handles the column independently.
- Academic ranking is not enabled for coordinator recommendations because the coordinator capability does not authorize aggregate academic workload reads; operational ranking remains the fallback.
- Preserve and review allocations with missing, pending or uncertain coverage. Do not infer zero workload from missing data.

## Suggested review/staging sequence

Review the feature branch and stage only the intended application, migration, test and documentation files. Inspect `git diff --cached` and verify that no credentials, local test artifacts, database dumps, spreadsheet copies or generated caches are staged. Commit and publish only after project-owner approval.
