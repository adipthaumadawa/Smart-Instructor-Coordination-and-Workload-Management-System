# UCSC Milestone 6.2 — Timetable Synchronization Service

## Status and scope

**Milestone 6.2 implementation is present; synchronization remains inactive.** The approved additive synchronization migration and eight synthetic runtime scenarios were executed successfully against the isolated `ucsc_workload_disposable_42` database on MariaDB 10.4.32. No production or working application database was accessed. No timetable route or page calls the new service, no application role or permission was changed, and no existing allocation or workload formula was changed.

The write service requires injected actor and authorization callbacks. No role permissions are assigned by this milestone. `WorkloadRepository.php` remains read-only; `WorkloadCalculator.php` and its verified `ucsc-v1` formulas are unchanged. The `timetable_requirements.finalized` correction remains a separate legacy-schema task and is not included in the academic migration.

## Owner-approved architecture and remaining confirmations

The project owner approved all six recommended approaches from [the decision review](UCSC_MILESTONE_06_ARCHITECTURAL_DECISIONS.md), plus retaining current roles, narrowly scoped academic permissions, separating operational timetable edits from academic mapping, preserving allocations and published records, and treating `finalized` separately.

The architecture approval and separate disposable migration authorization do not authorize activation or production migration. Concrete role assignment and publication/completeness policy remain unconfirmed. Source role definitions are [`config/config.php:61–67`](../config/config.php#L61-L67), role descriptions are [`database/smart_instructor_system.sql:544–552`](../database/smart_instructor_system.sql#L544-L552), and current action authorization is [`includes/role_check.php:42–56`](../includes/role_check.php#L42-L56).

| Capability | Suitable existing-role candidate | Confirmation still needed |
|---|---|---|
| Academic mapping | Instructor Coordinator (`ROLE_COORDINATOR`); Chief Instructor Coordinator (`ROLE_CHIEF_COORDINATOR`) as alternate/oversight | Select role(s), map versus review separation, remapping rights. Neither description explicitly grants academic mapping authority. |
| Mapping review | Chief Instructor Coordinator | Confirm this role’s review authority. |
| Roster confirmation | Chief Instructor Coordinator; Instructor Coordinator could be considered for operationally sourced membership | Confirm accountable UCSC role and delegation. |
| Synchronization authorization | Same authenticated Coordinator/Chief action, subject to a distinct injected capability check | Confirm which role(s) may invoke mapping/sync and how actor attribution works for later automatic staffing hooks. |

These are candidates only. The implementation does not grant roles, mutate `canPerformAction()`, add role names, or assume Non-Academic Staff has academic workload authority.

Remaining policy confirmation includes whether pending roster allocations can be kept in drafts (the service currently keeps them incomplete), what completeness blocks publication, the occurrence grouping convention, and the operational behavior after a published mapping changes. Publication activation is not implemented.

## Implemented files

| File | Responsibility |
|---|---|
| [`includes/ucsc/TimetableSync.php`](../includes/ucsc/TimetableSync.php) | Explicit draft-only mapping/synchronization, idempotent allocation/support reconciliation, explicit roster confirmation, authorization callback enforcement and review results. |
| [`includes/ucsc/TimetableSyncRepository.php`](../includes/ucsc/TimetableSyncRepository.php) | Separate parameterized write repository, transaction/savepoint ownership, row locks, CRUD/audit and source-review queries. |
| [`database/ucsc_timetable_sync_migration.sql`](../database/ucsc_timetable_sync_migration.sql) | Additive MariaDB migration for origin, source support and durable mapping history. Executed only against the authorized disposable database. |
| [`database/ucsc_timetable_sync_verify.sql`](../database/ucsc_timetable_sync_verify.sql) | Read-only metadata queries; run as part of disposable post-migration verification. |
| [`database/ucsc_timetable_sync_rollback.sql`](../database/ucsc_timetable_sync_rollback.sql) | Data-preserving disablement guidance; no rollback was executed. Destructive teardown remains commented and disposable-test-only. |
| [`scripts/ucsc_stage_a_mariadb_runner.php`](../scripts/ucsc_stage_a_mariadb_runner.php) | Restricted-target migration, verification and rollback-only synthetic test runner; sanitized runtime results are recorded below. |
| [`tests/ucsc_timetable_sync_test.php`](../tests/ucsc_timetable_sync_test.php) | Repeatable synthetic SQLite contract tests for the new service. |
| [`docs/UCSC_MILESTONE_06_ARCHITECTURAL_DECISIONS.md`](UCSC_MILESTONE_06_ARCHITECTURAL_DECISIONS.md) | Updated with owner approval and role candidates/confirmation boundary. |

No application page/dashboard, `includes/functions.php`, coordinator route, non-academic route, `WorkloadRepository.php`, or `WorkloadCalculator.php` was modified. The current feature tree already contained untracked milestone files; this work preserves them.

## Architecture and service contract

```mermaid
flowchart LR
    Caller[Future authorized application caller] -->|explicit term, revision, requirement, offering, category, occurrence| Sync[UcscTimetableSync]
    Actor[Injected authenticated actor provider] --> Sync
    Policy[Injected narrow authorization policy] --> Sync
    Sync --> Repo[UcscTimetableSyncRepository]
    Repo --> Op[(timetable_requirements and timetable_slots)]
    Repo --> Academic[(UCSC terms, offerings, roster, links, allocations)]
    Repo --> History[(mapping history and workload events)]
    Academic --> Read[Read-only WorkloadRepository and WorkloadService]
    Read --> Calc[Unchanged ucsc-v1 WorkloadCalculator]
```

### Public operations

`UcscTimetableSync` receives a `UcscTimetableSyncRepository`, `callable(): int` authenticated actor provider, and `callable(string,int): bool` authorizer. Missing or denied authorization throws before any transaction begins. Actor IDs are not accepted as operation arguments.

- `synchronizeRequirement(termId, revision, requirementId, offeringId, category, occurrenceKey)` requires exact identifiers and an explicit supported category/key. It checks that the term/revision exists and is draft, the offering belongs to that term, and the operational requirement exists. An identical existing mapping is idempotent; a different existing mapping is rejected for explicit review/unlinking. The service reads distinct assigned instructors for the requirement, adds missing roster membership as `pending`, creates a `timetable` origin allocation only when no allocation identity exists, and tracks the requirement as a support source.
- `unlinkRequirement(termId, revision, requirementId, reason)` only operates on a draft. It archives each support release, removes active support rows and the current mapping, and returns allocations with no remaining support for human review. It never deletes or rewrites an allocation.
- `confirmRosterMember(termId, revision, instructorId)` requires the separate `ucsc.roster.confirm` authorization callback and an explicit draft action. It records the actor and timestamp. No schedule path calls it automatically.
- `getAllocationReviewItems(termId, revision)` uses the `ucsc.mapping.review` permission and returns timetable-origin allocations with no active source support; it changes no rows.

The service requires `ucsc.mapping.write` and `ucsc.sync.execute` for mapping/synchronization, `ucsc.roster.confirm` for explicit roster confirmation, and `ucsc.mapping.review` for the review queue. These are capability identifiers passed to the caller’s policy, not role names; this milestone does not bind them to roles.

### Mapping and allocation rules

The mapping unit is exactly:

`requirement → (term ID + revision, offering ID, academic category, occurrence key)`

- Term and revision are required on every write; there is no “latest” selection.
- Course offering is checked against the exact term.
- Category is one of the six existing UCSC categories.
- Occurrence key is an explicitly provided stable ASCII identifier. The service does not derive it from dates, times, subject names, courses, or slot IDs.
- Multiple requirements may deliberately map to one tuple. Each distinct instructor is represented once per unique offering/category/occurrence/instructor identity, regardless of repeated slot rows.
- Existing `manual`, `imported`, `legacy_unknown`, or unsupported-origin allocations are not overwritten and do not acquire false timetable ownership. They are returned as review items. An existing `timetable` allocation is shared across multiple support requirements unless `manual_retained=1`, in which case it is preserved and reviewed.
- `manual_retained` remains a separate protection bit. `source_ref` is never read or written by the sync service.
- New lecture allocations use unresolved/null lecture mode and are therefore incomplete until an explicit academic lecture calculation mode is entered through a future approved workflow. No fraction is inferred. Other formulas and course overrides remain in the existing calculator.
- Pending roster members can have draft allocations so known partial work is not discarded; coverage stays pending/incomplete through the existing workload service. Publication completeness policy is not decided or implemented here.
- Every synchronization response includes `academic_coverage_complete=false` and a nonzero completeness state (`pending`, `unverified`, or `unavailable`); no empty participant list is returned as confirmed academic zero. Explicit roster confirmation alone does not certify course completeness.
- A released final support leaves its timetable-origin allocation intact and visible in the review queue. This prevents accidental academic workload loss.

## Provenance and durable history schema

The original six-table academic design lacks allocation origin/support. The proposed migration adds:

1. `ucsc_activity_allocations.origin VARCHAR(16) ... NOT NULL DEFAULT 'legacy_unknown'` with a CHECK for `manual`, `imported`, `timetable`, or `legacy_unknown`. Existing rows receive only `legacy_unknown`; there is no inferred backfill. `manual_retained` and `source_ref` remain unchanged.
2. `ucsc_allocation_timetable_sources`, with `(allocation_id, requirement_id)` primary key, actor/time, and restrictive FKs to allocation and timetable requirement. Multiple requirements can support one allocation. Restricting requirement deletion while a live support exists provides a database backstop until the future route hook releases and archives support atomically.
3. `ucsc_timetable_mapping_history`, with term, source requirement ID, optional allocation ID, action, before/after JSON, reason, actor/time. Requirement/offering/allocation references are intentionally snapshots without FKs, so history survives deletion. Term FK is restrictive; actor deletion sets actor ID NULL. JSON payloads are checked with `JSON_VALID`.

The existing `ucsc_workload_events` audit stream is also written transactionally. It complements rather than replaces the mapping-history snapshots. No personal instructor names, spreadsheet rows, credentials, or SQL parameter values are placed in audit payloads.

The disposable migration added **2 tables, 15 columns, 8 indexes including primary keys, 5 foreign keys, and 4 CHECK constraints**. Runtime verification reported combined totals of **8 academic tables, 74 columns, 36 indexes, 19 foreign keys, and 16 CHECK constraints**. The migration inserted no academic allocations or course records.

### Referential safety

- Active source rows use `ON DELETE RESTRICT` for both requirement and allocation. Future deletion/remapping hooks must first append history and release the source row in the same transaction. If not, deletion fails safely.
- Mapping history has no FK to operational requirement IDs or allocation IDs, preserving source identity snapshots. It does not itself delete or restore workload.
- No migration creates timetable links or allocations; no course/instructor seed data is included.
- The legacy `finalized` correction is deliberately absent from these migration files.

## Transaction, concurrency and rollback safeguards

`UcscTimetableSyncRepository::atomically()` starts a MariaDB transaction with `REPEATABLE READ` when it owns the transaction, and checks transaction-control results. It never changes PDO error mode. For a caller-owned transaction it uses a unique savepoint; success releases only that savepoint, and ordinary failure rolls back to it. If savepoint recovery fails, it rolls back the outer transaction to prevent a caller committing partial synchronization writes. Unverifiable rollback state requires discarding the connection.

Within a transaction the service locks the selected draft term, offering, requirement, relevant timetable slots, mapping, roster rows, and allocation identity (`FOR UPDATE` on MySQL/MariaDB). It validates all explicit scope before writes. The unique allocation key and support primary key are database-level duplicate guards; repeated operations re-read and reuse identical rows. Mapping/history/event/roster/allocation/support writes are atomic. Any late failure rolls the operation back. No nested transaction is opened.

Production invocation must use one injected application PDO and an approved session actor/authorization adapter. No PDO connection is created by these classes. This milestone does not wire an adapter or route. Automatic staff assignment, requirement edit/delete, semester switching, and published-change hooks remain for later phases.

Normal rollback is to disable future callers and preserve academic data. The rollback SQL has no executable teardown. Destructive teardown is commented and only for a separately authorized disposable schema after backup and explicit confirmation. The synchronization migration was executed only in the disposable test database; no rollback was run. The separate `finalized` remediation remains unapplied.

## Role and permission boundary

Existing roles and IDs are established in `config/config.php`; the SQL seed supplies labels. The existing `canPerformAction()` currently lists general capabilities but no academic mapping/roster permissions. Suitable candidates are Instructor Coordinator for mapping and synchronization, Chief Instructor Coordinator for mapping review and roster confirmation, with Chief Coordinator as a possible mapping reviewer/alternate. These are **candidates, not permission grants**. Before Phase 6.3, project owner/UCSC must confirm:

- Which existing roles receive mapping-write, mapping-review, roster-confirm and sync-invocation capabilities.
- Whether mapping author and reviewer must be distinct.
- Whether a coordinator’s manual/automatic staffing request may trigger sync under that same authenticated actor.
- Whether pending-roster draft allocations are acceptable and which completeness state blocks publication.

Non-Academic Staff retain operational timetable editing only unless separately authorized; the new service’s authorization callback prevents accidental invocation without explicit policy injection.

## Automated tests and results

Offline suites were executed with XAMPP PHP **8.2.12**. The service contract tests use synthetic in-memory SQLite fixtures. Separately, the operator ran the Stage A MariaDB migration/runtime runner; the sanitized result is `/tmp/ucsc-stage-a-results-20261213-053149-4a71f3.json`.

| Suite | Passed | Failed | Skipped | Result |
|---|---:|---:|---:|---|
| Existing workload calculator tests | 32 | 0 | 0 | PASS |
| Existing workload integration tests | 29 | 0 | 0 | PASS |
| Existing MariaDB runner unit tests | 13 | 0 | 0 | PASS |
| New timetable synchronization service tests | 29 | 0 | 0 | PASS |
| New Stage A runner safety tests | 10 | 0 | 0 | PASS |
| **Total offline tests** | **113** | **0** | **0** | **PASS** |

New tests cover new mapping and timetable origin; repeated synchronization; duplicate source/allocation prevention; two requirements sharing one occurrence; duplicate slot rows; multiple instructors; requirement/slot period mismatch and published rejection; unsupported category/occurrence; conflicting remap; manual/imported/legacy-unknown and retained allocation preservation; pending roster and explicit confirmation; audit; distinct mapping/sync/roster authorization checks; caller transaction ownership and recovery failure; late-failure rollback; source support preservation; removed-instructor reconciliation; stale coverage reopening; last-support review without deletion; review queue. Runner safety tests cover escaped database grants, wildcard/global privilege rejection, the INDEX grant, 0600 temporary credential-file handling, and migration target guards.

PHP syntax checks passed for the synchronization service/repository and Stage A runner/test files. These offline results are distinct from the following runtime validation.

### Disposable MariaDB runtime validation

The sanitized result reports account `ucsc_test@localhost`, database `ucsc_workload_disposable_42`, MariaDB `10.4.32-MariaDB`, port `3307`, socket `/opt/lampp/var/mysql/mysql.sock`, and integrity enforcement enabled. Other database scopes were excluded by the exact grant check; the runner did not query another schema.

| Structural measure | Before | After |
|---|---:|---:|
| Total tables | 33 | 35 |
| Total foreign keys | 53 | 58 |
| UCSC academic tables | 6 | 8 |
| UCSC academic columns | 59 | 74 |
| UCSC academic indexes | 28 | 36 |
| UCSC academic foreign keys | 14 | 19 |
| UCSC academic CHECK constraints | 12 | 16 |

Migration execution passed. Existing operational table row counts were preserved, and synthetic fixture cleanup restored exact row counts.

| Executed synthetic MariaDB scenario | Result |
|---|---|
| Initial synchronization | PASS |
| Idempotent duplicate prevention | PASS |
| Multiple timetable requirements supporting one occurrence allocation | PASS |
| Instructor removal while another support remains | PASS |
| Last support release reopens roster coverage | PASS |
| Cross-period rejection | PASS |
| Published revision rejection | PASS |
| Caller-owned transaction preservation | PASS |

These results validate the disposable MariaDB environment only. The separate `finalized` correction was not run and was absent before migration. No production database was accessed; concurrent publication/locking races, HTTP authorization and CSRF integration, lifecycle hooks, and production schema compatibility remain unverified.

### Local validation commands

```bash
/opt/lampp/bin/php -l includes/ucsc/TimetableSync.php
/opt/lampp/bin/php -l includes/ucsc/TimetableSyncRepository.php
/opt/lampp/bin/php -l tests/ucsc_timetable_sync_test.php
/opt/lampp/bin/php tests/ucsc_workload_calculator_test.php
/opt/lampp/bin/php tests/ucsc_workload_integration_test.php
/opt/lampp/bin/php tests/ucsc_mariadb_runner_test.php
/opt/lampp/bin/php tests/ucsc_timetable_sync_test.php
/opt/lampp/bin/php tests/ucsc_stage_a_runner_test.php
```

The synchronization migration and read-only verifier were executed against the disposable target by the operator. The [`scripts/ucsc_stage_a_mariadb_runner.php`](../scripts/ucsc_stage_a_mariadb_runner.php) enforces the exact target, verifies the empty baseline and structural counts, and uses `/opt/lampp/bin/mysql` with a temporary mode-0600 client file and fail-fast SOURCE handling. Synthetic fixtures run in a rollback-only transaction, with row counts checked afterward. No other schema or production database was accessed.

The legacy `finalized` column remediation is separately prepared in `database/timetable_requirements_finalized_disposable_migration.sql`; it is not part of the academic extension. It requires its own explicit approval and confirmation. Its normal rollback guidance is application-level preservation in `database/timetable_requirements_finalized_disposable_rollback.sql`.

`UcscTimetableSync` now rejects ambiguous or mismatched requirement academic year/semester values. It releases obsolete timetable support when an assigned instructor is removed, preserves the academic allocation for review, and returns it to pending roster coverage only when the allocation has no remaining timetable support. If a support release fails to recover a caller savepoint, the repository rolls back the outer transaction; if rollback cannot be verified, it marks the connection for discard. MariaDB execution, migration and concurrency validation remain pending.

## Remaining decisions and limits

- Exact role assignment and separation of author/reviewer; no grant was made.
- UCSC approval of occurrence grouping conventions and opaque occurrence key usability.
- Who may confirm roster coverage and whether pending allocations may be stored in a draft.
- What course/roster completeness is required for publication, and who may publish/supersede. Publication is not implemented.
- Post-publication operational divergence versus blocking. Service refuses writes to published/superseded terms, but route behavior and history handling are not connected.
- `finalized` remediation remains separate; do not include it in this migration.
- Concurrent publication and synchronization races, production schema, route/lifecycle hooks, HTTP authorization and CSRF integration, and browser regression remain unverified. MariaDB migration and the eight listed disposable runtime scenarios passed.

## Readiness for Phase 6.3

**The disposable database runtime gate passed; production activation is not ready.** The service remains unwired and synchronization disabled. Role/capability assignments, occurrence-key workflow, pending-roster draft behavior, publication completeness and post-publication change policy still need confirmation. Phase 6.3 may proceed only within the approved disabled scope; mapping writes must remain disabled until Phase 6.4 lifecycle hooks preserve/reconcile link and support records transactionally. Production migration and activation require separate review and authorization.
