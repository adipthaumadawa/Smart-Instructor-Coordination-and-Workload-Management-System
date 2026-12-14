# Accelerated UCSC Integration — Stage A Readiness

## Status

**Stage A disposable MariaDB migration and runtime validation passed.** The verified result was supplied at `/tmp/ucsc-stage-a-results-20261213-053149-4a71f3.json` and is recorded below. This validates the approved schema and tested synchronization paths on the isolated disposable database only. It does not establish production readiness. Synchronization remains unwired and disabled in the application.

## Runtime validation

The local runner used the restricted account `ucsc_test@localhost` against `ucsc_workload_disposable_42` on MariaDB `10.4.32-MariaDB`, port `3307`, socket `/opt/lampp/var/mysql/mysql.sock`. The result reports foreign-key, unique and CHECK enforcement enabled. Its exact grant-scope check excluded access to other database schemas; the runner did not query another schema.

The disposable baseline was empty before migration. The approved `ucsc_timetable_sync_migration.sql` completed successfully. The separate `finalized` remediation was not run; `timetable_requirements.finalized` was absent before the academic migration and remains outside this migration.

| Structural measure | Before | After |
|---|---:|---:|
| Total tables | 33 | 35 |
| Total foreign keys | 53 | 58 |
| UCSC academic tables | 6 | 8 |
| UCSC academic columns | 59 | 74 |
| UCSC academic indexes, including primary keys | 28 | 36 |
| UCSC academic foreign keys | 14 | 19 |
| UCSC academic CHECK constraints | 12 | 16 |

The runner reported operational row counts preserved. It also reported `exact_row_counts_restored` after the synthetic fixture transaction rolled back. No real instructor or student records were used. The successful result reports these eight runtime scenarios:

1. Initial synchronization.
2. Idempotent duplicate prevention.
3. Multiple timetable requirements supporting one occurrence allocation.
4. Instructor removal while another timetable support remains.
5. Last support release reopening roster coverage.
6. Cross-period requirement rejection.
7. Published revision rejection.
8. Caller-owned transaction preservation.

No migration was rerun during documentation or regression validation.

## Implementation and safety corrections

- `includes/ucsc/TimetableSync.php` reconciles removed instructors against active timetable support. It releases stale support edges, preserves academic allocations for review, and reopens previously confirmed roster coverage only when an allocation has no remaining timetable support.
- Synchronization checks requirement and assigned-slot academic year/semester against the explicit term. Missing, unknown or mismatched periods stop for review.
- `includes/ucsc/TimetableSyncRepository.php` checks transaction-control results, uses unique savepoints, and handles failed savepoint recovery by rolling back the outer transaction. Unverifiable transaction state requires discarding the connection.
- `database/ucsc_timetable_sync_migration.sql` permits only the named disposable database and checks the MariaDB version, enforcement settings, parent keys, base schema counts, duplicate-prevention key, partial objects, and unexpected UCSC objects before DDL.
- The legacy `finalized` correction remains a separate guarded migration. It was not applied.
- `scripts/ucsc_stage_a_mariadb_runner.php` uses hidden terminal password entry and a mode-0600 temporary client configuration, invokes the XAMPP client with fail-fast source handling, validates the exact disposable target, compares structural and row-count baselines, and writes sanitized results. It never queries another schema.

## Offline validation

Executed with XAMPP PHP 8.2.12:

| Suite | Passed | Failed | Skipped |
|---|---:|---:|---:|
| Workload calculator | 32 | 0 | 0 |
| Workload integration | 29 | 0 | 0 |
| Existing MariaDB runner unit tests | 13 | 0 | 0 |
| Timetable synchronization | 29 | 0 | 0 |
| Stage A runner safety | 10 | 0 | 0 |
| **Total** | **113** | **0** | **0** |

PHP syntax checks passed for the changed PHP service/repository, Stage A runner and runner tests. These offline tests complement the eight executed MariaDB scenarios; they do not replace them.

## Remaining limitations and approvals

- The migration and runtime tests were against `ucsc_workload_disposable_42`; no production or working application database was accessed. Production schema compatibility, deployment, and production migration remain unverified and require separate authorization and preflight.
- Synchronization is not connected to timetable pages or enabled in production. No application roles or permissions were changed.
- Exact existing-role assignments for mapping, review, roster confirmation and synchronization remain to be confirmed. Occurrence grouping, pending-roster draft handling, publication completeness/authority, and post-publication change behavior remain business decisions.
- The separate `timetable_requirements.finalized` remediation is pending. The result confirms that column was absent before the academic migration; this remains a legacy-schema issue.
- Runtime concurrency races, HTTP/CSRF authorization integration, timetable edit/delete/semester lifecycle hooks, and end-to-end browser regression were not covered by this Stage A runner.
- Full backup restoration and physical structure reimport were not performed as part of this result.
- No publication activation, synchronization activation, commit, push or deployment occurred.

### Readiness assessment

**Stage A passes for the authorized disposable database.** Milestone 6.2's schema/runtime gate is complete in that scope. Further application integration must keep synchronization disabled until the role and policy decisions are resolved, lifecycle hooks are tested, and a separate production readiness review and approval are completed.
