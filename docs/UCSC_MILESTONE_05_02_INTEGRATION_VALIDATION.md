# UCSC Milestone 5.2 — Targeted Integration Corrections and MariaDB Validation

## Scope and status

This milestone corrects course coverage consistency, hardens PDO failure handling, and establishes consistent read snapshots. Offline tests and the restricted-account MariaDB runtime validation have both been executed. The MariaDB runner verified the disposable target and schema before its synthetic transactional checks. No migration, production database access, application page, timetable workflow, recommendation, operational calculation, or workbook was changed.

## Files

- `includes/ucsc/WorkloadService.php` — centralized course coverage normalization and transaction-wrapped read APIs.
- `includes/ucsc/WorkloadRepository.php` — checked PDO calls and snapshot transaction contract.
- `tests/ucsc_workload_integration_test.php` — the original 25 offline cases plus four transaction regressions.
- `tests/ucsc_mariadb_runner_test.php` — sanitized grant-parser and PDO binding helper tests.
- `scripts/ucsc_mariadb_repository_test.php` — prepared restricted-account MariaDB test runner using the actual migrated schema.
- `docs/UCSC_MILESTONE_05_CALCULATION_ENGINE.md` — retains the externally supplied workbook-validation results.

The calculator arithmetic and all 32 original calculator test cases remain unchanged.

## Course coverage normalization

One normalization function now processes every offering returned by the selected term. `getCourseWorkloadSummary()`, `getSemesterDistribution()`, and `getPublishedSemesterDistribution()` therefore return identical course workload states.

- Offerings with allocations have `coverage_status: unverified`; category hours and total hours are NULL. `known_hours` and `known_hours_by_category` retain the exact hours of recorded allocations. Calculation completeness remains a separate field.
- Offerings without allocations are included in every semester distribution and have `coverage_status: unavailable`, `workload_state: coverage_unavailable`, NULL confirmed hours and NULL total. They are never represented as confirmed zero.
- The database has no course-level allocation completeness marker. No method infers that unrecorded activities do not exist.

Instructor roster handling remains distinct: confirmed empty instructor coverage can be confirmed zero; pending coverage keeps totals unknown and preserves only known allocated amounts.

## Repository failure contract

`UcscWorkloadRepository` still accepts an injected PDO and never changes its `PDO::ATTR_ERRMODE`. It now checks false returns from `prepare()`, every `bindValue()`, `execute()`, result retrieval and transaction calls. It also traps PDO exceptions and PDO warnings locally and replaces them with generic phase-specific exceptions without attaching the database exception as a previous cause. A `fetch()` false is treated as a genuine no-row result only when the statement has no SQLSTATE error; failed result retrieval raises an exception.

The caller may choose PDO error mode. Silent and warning modes are handled through return checks and a temporary, restored error handler around each database call. Exceptions do not include SQL parameter values, grants, account names, driver messages or record contents.

## Consistent snapshot and ownership

Each public service operation reads its exact term/revision, offerings, allocations and roster inside one `withConsistentReadSnapshot()` boundary. Exact published-period selection and subsequent calculation are also inside the same boundary, preventing a concurrent publication change from switching the selected term mid-response.

- If no transaction exists, the repository sets the next MariaDB transaction to `REPEATABLE READ`, begins it, performs the read set and commits. The setting is transaction-scoped; it does not alter the session/global server configuration.
- A caller-owned MariaDB transaction must be started through `beginConsistentReadTransaction()`. That method sets `SET TRANSACTION ISOLATION LEVEL REPEATABLE READ`, checks its return, and begins the transaction before the caller writes or reads. Unknown already-active MariaDB transactions are rejected and left untouched; reading `@@SESSION.tx_isolation` alone is not treated as proof of active transaction isolation. The caller must keep using that same active transaction and must not apply a conflicting transaction-specific isolation override before or after beginning through the repository; such an override is not reliably verifiable from the active PDO transaction. For SQLite fixtures, caller-owned transactions are preserved only when `read_uncommitted` is off.
- Other PDO drivers are rejected for snapshot orchestration. MariaDB 10.4 runtime validation completed for the runner's service-owned and caller-owned transaction checks; the runner does not simulate concurrent MariaDB publication or updates.

## Offline test results

Executed with `/opt/lampp/bin/php` (XAMPP PHP 8.2.12) during this correction:

```text
Original calculator suite: 32 passed; 0 failed; 0 skipped
Integration regression suite: 29 passed; 0 failed; 0 skipped (original 25 retained; 4 targeted transaction cases added)
MariaDB runner unit suite: 13 passed; 0 failed; 0 skipped
Syntax checks: calculator, repository, service, three PHP test files and MariaDB runner passed
```

The in-memory SQLite regression suite covers consistent course outputs across service methods, unallocated offerings, pending instructors, weak caller isolation, failed prepare/bind/execute using silent-mode PDO doubles, empty results versus failures, caller-owned transaction preservation, a failed isolation setup that prevents BEGIN, service-owned cleanup after failure, and a two-connection WAL snapshot where a concurrent publication-state change does not alter the active snapshot. The four added transaction regressions specifically cover an isolation-setting failure before BEGIN, rejection and preservation of an unknown active MySQL transaction, service-owned cleanup after a calculation failure, and preservation of a caller-owned transaction after failure. The runner unit suite tests the escaped literal grant scope, the exact required privilege set including INDEX, rejection of wildcard/additional scopes, roles, extra global privileges and grant options, and one-based positional versus unchanged named parameter binding. These tests use sanitized/synthetic examples only; results are reported separately from MariaDB runtime checks below.

## MariaDB runtime results — executed

The operator executed the prepared runner with the restricted local account. Reported results:

```text
Restricted account authentication: PASS
Disposable database and endpoint verification: PASS
Migrated schema counts and foreign keys: PASS
Synthetic repository/service runtime checks: 20 PASS
Migration executed: NO
Synthetic academic records: rolled back
Production database accessed: NO
```

The runtime checks used only the disposable database and synthetic records. Their successful completion confirms PDO MySQL connectivity, the configured MariaDB endpoint and grant scope, the migrated schema manifest, repository/service reads against that schema, and rollback of the synthetic transaction. These results do not represent a migration run or a test against production data.

## MariaDB integration runner

The runner at `scripts/ucsc_mariadb_repository_test.php` is restricted to the fixed XAMPP socket and `ucsc_workload_disposable_42`. It prompts through `/dev/tty`, disables terminal echo, restores terminal settings in `finally` and at shutdown, and keeps the password in process memory only. It uses `ucsc_test`, never root, and does not access `smart_instructor_system`.

Before writes it verifies `CURRENT_USER()`, selected schema, MariaDB 10.4.32 version, port/socket, all three enforcement settings, exactly global USAGE plus the allowed database privileges (including INDEX) on the backslash-escaped literal schema identifier, 33 base tables, 27 operational/6 academic tables, an empty row-count baseline across all 33 tables, six academic InnoDB tables, 59 academic columns, 28 indexes, 14 academic foreign keys, 12 academic CHECK constraints, 53 database foreign keys and signed INT instructor parent-key compatibility. The rows in the original structure-only fixture tables are all verified empty. It then inserts synthetic role, department, academic stream, users, instructor and timetable requirement parents using test-only values, plus synthetic academic terms, offerings, roster, allocation and timetable-link records. It does not select, print or persist real instructor information.

After read-only preflight, a harmless missing-table SELECT must fail and a genuine empty SELECT must return zero rows. The runner tests a service-owned snapshot, cleanup after a service-owned failure, and a caller-owned transaction begun through the repository helper. It then creates every parent and academic fixture inside that rollback-only REPEATABLE READ transaction and tests term/revision isolation, exact published versus superseded revision selection, real PDO parameter binding, MariaDB decimal strings, student-count normalization, NULL and explicit zero, stored formula version, pending/confirmed/empty coverage, course coverage consistency, timetable links, and transaction preservation across the full read set. It rolls the transaction back and compares exact row counts for every database table against the zero-row baseline. On fixture-path failure it also rolls back and compares those counts. There are no DDL statements or migration calls. Repository prepare/bind/execute failures are exercised by offline silent-PDO doubles; the runtime runner does not modify or drop objects to provoke a query failure.

The runtime consistency check verifies that exact revision selection and all subsequent service reads remain inside the same helper-established MariaDB transaction. It does not simulate concurrent MariaDB publication or updates; the concurrent snapshot regression was executed only with two SQLite connections. MariaDB concurrent publication/update behavior remains unverified.

Run locally from the repository root in an interactive terminal:

```bash
/opt/lampp/bin/php scripts/ucsc_mariadb_repository_test.php
```

The password prompt is hidden. Do not redirect terminal input or output, and do not run this through a CI/logging wrapper.

## Runtime limitations and readiness

The targeted offline suites and the 20 synthetic MariaDB repository/service checks passed. The runner's failure path attempts rollback and compares table row counts to its verified empty baseline before reporting a failure. Full backup restoration and physical structure reimport were not part of this milestone's executed validation and remain outside its scope. Concurrent MariaDB publication/update behavior has not been simulated.

Course-level completeness remains unavailable until an approved workflow or schema field identifies that all academic activities for an offering have been reviewed. The 6,412-hour interpretation remains pending UCSC confirmation against the workbook's 6,416-hour literal replay. No other formula change is proposed.

**Milestone 5.2 status: complete for the defined offline and disposable MariaDB validation scope.** The 32 calculator tests, 29 integration tests, 13 runner unit tests, syntax checks and 20 MariaDB runtime checks passed; the runtime checks used the restricted account and disposable database, rolled back synthetic records, and did not run a migration or access production. Remaining limitations are concurrent MariaDB publication/update verification, full backup restoration and physical structure reimport (not performed in this milestone), and unresolved course-level allocation completeness and timetable-to-occurrence mapping. These are not claims of failed tests; they are unverified or later-milestone requirements.

**Milestone 6 readiness:** the calculation integration contracts have passed offline and disposable MariaDB validation. Timetable-to-occurrence mapping and course allocation completeness still require defined handling before synchronization can be activated; no timetable synchronization is included in this milestone.
