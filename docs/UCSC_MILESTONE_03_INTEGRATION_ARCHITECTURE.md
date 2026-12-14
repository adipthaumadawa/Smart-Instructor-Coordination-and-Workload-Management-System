# UCSC Milestone 3 — Integration Architecture and Implementation Plan

## 1. Architecture

Add an academic workload module to the existing PHP/PDO application. Preserve operational scheduling and link it to academic workload only through an explicitly identified course activity. Publish academic workload as immutable term revisions. Use a published term to rank instructors only after checking operational eligibility and coverage.

Baseline is `feature/ucsc-workload-integration` at `ff350bd`. The [system analysis](UCSC_MILESTONE_01_SYSTEM_ANALYSIS.md) establishes source behavior and the [spreadsheet analysis](UCSC_MILESTONE_02_SPREADSHEET_ANALYSIS.md) establishes formula behavior. The reference patch archive listing and migration SQL were inspected in place. Its three-table proposal and unique course/instructor/category combination do not model legitimate repeated contributions, explicit lecture mode, synchronized activity identity or immutable publication history. No patch files were applied.

| Measurement | Source, grain and purpose |
|---|---|
| Operational workload | Recurring `timetable_slots` and dated `task_assignments` provide scheduled hours. Preserve the distinction between recurring capacity and dated tasks. Use relevant period, overlap rules, approved leave and personal weekly limits for scheduling and retain operational availability, leave cover and replacements. Attendance remains separate. |
| UCSC academic workload | Term revision × offering × category × occurrence × instructor. Calculate six semester activity estimates, category counts, offering and instructor totals, and distribution. Academic hours are a ranking input only, never a comparison against operational limits or an academic overload threshold. |

~~~mermaid
flowchart LR
    UI[Existing PHP pages and academic views] --> OP[Operational eligibility and staffing]
    UI --> AQ[Academic workload service]
    OP --> OD[(Timetables, tasks, leave and capacity)]
    OP --> SY[Mapped timetable reconciliation]
    SY --> AD[(Academic terms, offerings and allocations)]
    AQ --> AD
    AQ --> CALC[Versioned pure PHP calculator]
    R[Recommendation ranking] --> OP
    R --> AQ
    IMP[Private workbook import and review] --> AQ
~~~

PHP page controllers reuse session guards, sidebar, shared styles and rendering components. Prepared PDO queries and transactions belong in a repository/service layer. Keep the calculator independent of PDO, sessions and UI. No separate web service or background infrastructure is required.

## 2. Database architecture

Proposed schema uses InnoDB and compatible encoding. Use `BIGINT UNSIGNED` primary keys for new entity IDs, `DATETIME` UTC audit timestamps, and exactly the deployed type/signedness for existing user, instructor and requirement IDs (signed `INT` in the export). Normalize period and internal keys before validation, and compare internal keys with an explicit ASCII/binary collation.

| Proposed table | Columns, relationships and indexes |
|---|---|
| `ucsc_workload_terms` | `id` PK, `academic_year VARCHAR(9)` canonical start/end label, `semester SMALLINT UNSIGNED`, `revision SMALLINT UNSIGNED`, `status VARCHAR(12)` (draft/published/superseded), `formula_version VARCHAR(32)`, `predecessor_id` nullable self FK RESTRICT, `source_sha256 CHAR(64) NULL`, `source_policy VARCHAR(24)`, `review_note VARCHAR(500) NULL`, `created_by` and nullable `published_by` user FKs, `created_at`, `published_at NULL`. Unique `(academic_year,semester,revision)`, index `(academic_year,semester,status,revision)`. Version selects an immutable in-code rule, so no formula table is needed. |
| `ucsc_course_offerings` | `id` PK, `term_id` FK RESTRICT, `offering_key VARCHAR(64)`, `course_code VARCHAR(64) NULL`, `title VARCHAR(200)`, `weekly_lecture_hours DECIMAL(12,6) NULL`, `weekly_coursework_hours DECIMAL(12,6) NULL`, `student_count INT UNSIGNED NULL`, `lecture_semester_override`, `coursework_semester_override` and `marking_semester_override` each `DECIMAL(18,6) NULL`, `source_row SMALLINT UNSIGNED NULL`. Unique `(term_id,offering_key)` and `(term_id,source_row)` for imported rows. Index `(term_id,course_code)`. Code is optional and repeats only under a deliberate distinct offering key. |
| `ucsc_activity_allocations` | `id` PK, `offering_id` FK RESTRICT, `instructor_id` FK RESTRICT, `category VARCHAR(24)` six-value allowlist, `occurrence_key VARCHAR(64)`, `lecture_mode VARCHAR(10) NULL` (full/fraction/literal), `lecture_fraction DECIMAL(9,8) NULL`, `lecture_literal_hours DECIMAL(18,6) NULL`, `manual_retained TINYINT(1)`, `source_ref VARCHAR(64) NULL` (sheet/row/position only). Unique `(offering_id,category,occurrence_key,instructor_id)`, index `(instructor_id,offering_id)`. The same tuple is retry-safe. An explicitly distinct occurrence permits a legitimate second contribution. |
| `ucsc_term_roster` | `term_id` and `instructor_id` FKs RESTRICT and composite PK, `coverage VARCHAR(12)` (pending/confirmed), `confirmed_by` nullable user FK, `confirmed_at NULL`. Index `(instructor_id,term_id)`. Confirmed with no allocations means reviewed zero. Missing or pending means unknown. |
| `ucsc_timetable_links` | `requirement_id` PK and existing requirement FK ON DELETE CASCADE, `offering_id` FK RESTRICT, `category VARCHAR(24)`, `occurrence_key VARCHAR(64)`, `linked_by` user FK, `linked_at`. Index `(offering_id,category,occurrence_key)`. Several requirements can share that tuple. Existing slots supply participation evidence, so no per-slot link table is needed. |
| `ucsc_workload_events` | Append-only `id` PK, `term_id` FK RESTRICT, `actor_user_id` user FK, `entity_type VARCHAR(24)`, `entity_id BIGINT UNSIGNED NULL`, `action VARCHAR(24)`, `reason VARCHAR(500) NULL`, `before_values TEXT NULL`, `after_values TEXT NULL` (validated structured JSON), `occurred_at`. Index `(term_id,occurred_at,id)` and `(entity_type,entity_id,id)`. Store override field, old/new values, actor, reason and source cell when applicable. Record imports and publication reconciliation. No original tokens, names, contact data or workbook payloads. |

Use nullable actor FKs with ON DELETE SET NULL where existing account deletion must remain possible. Verify account deletion and deactivation before choosing the final FK policy. Restrict deletion of academically referenced instructors and use existing deactivation where available to preserve history.

~~~mermaid
erDiagram
    UCSC_WORKLOAD_TERMS ||--o{ UCSC_COURSE_OFFERINGS : contains
    UCSC_WORKLOAD_TERMS ||--o{ UCSC_TERM_ROSTER : reviews
    UCSC_WORKLOAD_TERMS ||--o{ UCSC_WORKLOAD_EVENTS : records
    UCSC_WORKLOAD_TERMS o|--o{ UCSC_WORKLOAD_TERMS : precedes
    UCSC_COURSE_OFFERINGS ||--o{ UCSC_ACTIVITY_ALLOCATIONS : attributes
    UCSC_COURSE_OFFERINGS ||--o{ UCSC_TIMETABLE_LINKS : maps
    INSTRUCTORS ||--o{ UCSC_ACTIVITY_ALLOCATIONS : contributes
    INSTRUCTORS ||--o{ UCSC_TERM_ROSTER : belongs_to
    INSTRUCTORS ||--o{ TIMETABLE_SLOTS : staffs
    TIMETABLE_REQUIREMENTS ||--o{ TIMETABLE_SLOTS : contains
    TIMETABLE_REQUIREMENTS ||--o| UCSC_TIMETABLE_LINKS : links
    USERS o|--o{ UCSC_WORKLOAD_EVENTS : acts
~~~

- Validate finite nonnegative hours and integer enrolment with storage/precision bounds, preserving NULL separately from zero. Enforce feasible SQL checks after staging verifies CHECK behavior, and validate cross-table invariants in PHP. Category, offering, occurrence and term are explicit. For lectures, full requires F and ignores any recorded fraction, fraction requires F and a share (proposed domain 0–1), and literal requires non-NULL hours and provenance. Non-lecture rows carry no lecture fields. Pending draft lectures may be incomplete. Course intermediate overrides require per-field reasons even at zero.
- Lock the term before academic edits, confirm a current draft and reject stale form writes using an event/version token. Publish only after roster coverage, resolution of outstanding inputs and reconciliation of linked staffing. Freeze offering, roster, allocation and exception records. Reports run the pinned immutable calculator against those rows. Save aggregate count and reconciliation digest in the publication event. Corrections create a successor draft and retain the prior published revision. Serialize promotion by locking period revision rows in order, checking the latest revision, and superseding and publishing atomically. The unique period/revision key protects simultaneous draft creation with a retry.
- Mapped staffing writers lock affected terms, requirements and instructor rows in a consistent ascending-ID order within each group, recheck capacity, duplicate membership and link/term state, then commit timetable, draft reconciliation and audit together. Retry deadlocks through a fresh read. Unmapped writes need no academic term lock. Recheck old and new keys on edits. Unique academic tuples protect retries. Concurrent copies of an academic identity must not be created as new occurrences without explicit authorization.

### Preflight and recovery

1. Before DDL, compare the checked-in export, a clean restore and sanitized `SHOW CREATE TABLE`/scoped `information_schema` from staging or deployment. Verify `timetables.requirement_id`, `timetable_requirements.student_year`, `leave_records.duration_type`, `leave_records.half_day_session` and `leave_task_reassignments`, including the four fields used to log task transfers. Check `finalized` and `timetable_settings.active_semester`, which are declared near the end of the export. Evidence is in `non_academic/timetable_records.php:146–199,297–326,427–466`, `instructor/leave.php:188–199`, `instructor/replacement_request.php:68–87`, `includes/functions.php:522–540,1063–1086` and SQL lines 721–731. Verify signedness, FK cascades, engine/version, collation, SQL mode, time zone, duplicate/orphan counts and deployed supplemental migrations. Exercise timetable writes and leave acceptance/reversal on the restore. Record drift and separately scope baseline fixes rather than guessing them in the academic migration.
2. Take and rehearse a backup, apply versioned additive DDL in dependency order, and verify exact structural postconditions. MariaDB/MySQL can implicitly commit DDL, so record progress and fail on unexpected or partial shapes. Use a no-op rerun only when the existing schema matches expectations. Never reimport the baseline dump over real data. Do not infer academic assignments from existing durations or backfill automatically.
3. Deploy flags off for import, academic views, synchronization and ranking until their respective gates pass. Rollback first disables readers/writers and reverts application release. Preserve academic tables and published history. A separately approved staging reset or teardown requires verified export, reverse dependency order and backup restore if DDL failed. Check that operational records remain intact.

## 3. Centralized calculator and service

| Proposed file and contract | Responsibility |
|---|---|
| `includes/ucsc/WorkloadCalculator.php`, `calculateAllocation()`, `summarize()` | Pure functions/methods receive version, normalized offering, allocation category/occurrence, lecture mode, decimal strings and nullable inputs. Return status, hours as decimal string, count per attributable occurrence, category and applied rule/input evidence. Aggregate per-category and semester hours/counts by instructor and by offering. Incomplete totals stay incomplete even if a draft UI shows a labelled sum of known hours. |
| `includes/ucsc/WorkloadRepository.php` | Batch PDO reads for term/roster/offering/allocation data and revision-scoped reports. Persist with prepared statements and explicit term ownership checks. Return published/draft/missing states independently of hours. |
| `includes/ucsc/WorkloadService.php` | Orchestrate validation, authorization context, audit and publication; expose identical calculation outputs to instructor and management views. Validate required inputs only for used dependencies. |
| `includes/ucsc/TimetableSync.php`, `includes/ucsc/WorkloadRanking.php` | Reconcile draft assignments and compare already-eligible candidates respectively. Keep writes out of the calculator and rank comparison. |

For immutable rule version 1 use `G=15×F`, `J=15×I`, `L=ROUND(2×K/30,0)`, with reviewed non-NULL G/J/L overrides applied first. F and I are weekly lecture and coursework hours and K is student count. Lecture hours are `45×F` (full), `45×F×fraction` (fraction), or reviewed literal hours. G override does not change lecture hours. Practicals use J, tutorials use 2×J, assignment marking uses L, and lecture and project coordination each use G. Every instructor credited for a non-lecture occurrence receives the full category estimate. Count once for each valid attribution. An offering sum across instructors can exceed its operational hours.

Perform exact decimal operations with checked bounds and no new runtime dependency unless an existing compatible decimal extension is established. Prefer small decimal-string operations or safe scaled integers after verifying platform width. Retain the six input and eight fraction decimal places through multiplication and sum unrounded outputs. Apply Excel half-up marking rounding via nonnegative quotient/remainder arithmetic. Display precision is a UI choice. Invalid inputs, overflow, unsupported versions and missing dependent values return structured errors. A reviewed literal can meet its dependency even when the corresponding raw input is missing. Explicit zero is honored; missing/unresolved input never becomes a valid zero.

Historical workbook replay is an offline validation path, with source checksum, version and two separately labelled comparison aggregates. Original cache and literal formulas both total 6,416 hours. Same-row attribution totals 6,412 hours, pending UCSC approval, both with 147 activities. Do not implement the wrong cross-row references as a production formula mode. Review the source attribution before historical publication. Preserve numeric exceptions as explicit approved inputs. H25/H46 retain full mode even if the recorded fractions are kept as source evidence.

## 4. Timetable synchronization

The current code has separate timetable input and staffing tables, textual terms, and no reliable activity key. Requirement edits can leave copied fields in assigned slots, and the existing semester switch can delete rows by label across years. See `non_academic/timetable_records.php:64–103,146–199,446–466`, `coordinator/timetable_requirements.php:147–213,234–313` and `includes/functions.php:679–876`.

| Workflow | Design |
|---|---|
| Post/identify | Staff posts operational schedule as today. Coordinator selects the canonical term, offering, category and stable activity occurrence. Existing subject, stream and term text can narrow the choices but cannot establish them. A student-year field is not academic term identity. Manual inputs also include enrolment, weekly academic inputs, lecture mode/fraction and exceptions. System derives instructor IDs and membership from mapped timetable staffing, and hours from offering inputs. |
| Manual or automatic staffing | Use the same operational write path and preserve `auto_assigned` and audit behavior. For a mapped draft, reconcile distinct instructors over every requirement linked to the same offering/category/occurrence. Upsert only the missing unique tuple. Reuse matching manual/imported allocations and preserve manual retention. Unmapped staffing continues without academic writes. For a derived lecture with unconfirmed mode, show a draft review item. |
| Multiple weekly meetings | Link requirements for the same occurrence to the same key. Credit once per instructor even when multiple slots are staffed. A real second contribution uses an explicitly distinct key. Never count recurring slot rows as workload activities. |
| Change or remove | A room/time edit updates copied operational fields consistently but leaves academic membership unchanged. On offering, occurrence or instructor changes reconcile both the old and new keys in the same transaction. On removal, delete a schedule-derived draft allocation only if no remaining mapped slot supports the instructor and the row is not manually retained. Flag manually retained/imported rows for review. Capture affected links before requirement or timetable deletions cascade. |
| Replace | Permanent timetable staffing changes can move draft credit for explicitly mapped activities. Temporary leave cover and dated tasks/urgent replacements do not change academic attribution absent an approved connecting rule. |
| Close or change semester | Published data is immutable. A conflicting operational edit records an auditable difference and may proceed. A coordinator opens a successor draft, then verifies and relinks the relevant offerings and roster before publication. A new period needs its own links. Academic history survives timetable deletions, and term switch handling must be scoped to the actual year/semester and verified with staging before synchronization is on. |

~~~mermaid
flowchart TD
    A[Post timetable requirement] --> B{Explicit offering and activity link?}
    B -- No --> C[Write operational staffing only]
    B -- Yes --> D[Validate operational rules and write slot]
    D --> E{Academic revision is draft?}
    E -- Yes --> F[Reconcile distinct instructors across mapped slots]
    F --> G[Upsert once per activity and instructor]
    G --> H[Review inputs and publish immutable revision]
    E -- No --> I[Preserve published rows and audit staffing difference]
~~~

## 5. Role and page integration

These are proposed application capabilities and require UCSC approval before deployment. Reuse `includes/role_check.php`, CSRF helpers, shared page chrome, existing nav and scoped session identity. Enforce read and write permissions server-side for each object and avoid assuming every management role can read every department. Mutations require POST, CSRF and explicit authorization.

| Role | Pages and information | Actions, responsibilities and preserved behavior |
|---|---|---|
| Admin | `admin/dashboard.php` can show approved academic aggregates. Existing `admin/settings.php` can expose feature state. No new role-specific page. | Manage rollout, existing users and weekly caps. No assumed rights to publish or inspect raw imports. Preserve system settings and account management. |
| Instructor | `instructor/workload.php` adds own published term and category detail alongside separate weekly/monthly operational sections. `instructor/dashboard.php` links to own published view. | Scope to session-linked instructor. No academic write or peer data. Preserve tasks, timetable, leave, replacements and notifications. |
| Instructor Coordinator | Shared new `workload/index.php` draft workspace plus coordinator dashboard, `timetable_requirements.php` maps, and `smart_suggestions.php` term selection. | Maintain drafts, offerings, lecture inputs, overrides and occurrence links. Validate private mappings where authorized and submit for review. Preserve operational scaffolding and scheduling. No presumed publication rights. |
| Chief Instructor Coordinator | Shared workspace in review mode plus `chief_coordinator/dashboard.php`, `workload_monitoring.php` and `reports.php` with published totals, coverage and audit evidence. | Review and publish if authorized, propose a successor for corrections. Keep current allocations, leave views and weekly alerts. |
| Project Coordinator | `project_coordinator/coordinator_dashboard.php`, `sessions.php`, `panel.php` and `panels.php` retain operational information. No new academic page. | Keep venues, booking checks, memberships, panel ranking and notifications. A panel does not create project coordination credit. |
| Director | `director/dashboard.php`, `workload_distribution.php` and `reports.php` show authorized published distributions and term provenance. | Read-only, no instructor mapping, override or publish authority. Preserve operational allocation and leave monitoring. |
| Non-Academic Staff | `non_academic/timetable_records.php` posts schedule with verified period context and optionally shows mapping status. Dashboard/attendance remain operational. | Maintain schedule metadata, while Coordinator confirms academic course and activity identity. No academic input or publish action. Preserve rooms, attendance and leave notification workflows. |

Always name the measurement and period in reports. Missing or unpublished academic coverage renders as unavailable. Maintain historical term selection and avoid defaulting recommendations to an unrelated latest period.

## 6. Smart allocation

1. Build an operationally eligible shortlist first. Preserve active profile and any applicable strict stream rule. Use same-term recurring overlap and weekly capacity for recurring staffing, keeping strict time overlap so back-to-back slots remain valid. Surface ambiguous legacy term values and review them conservatively. For dated suggestions check approved leave on the actual date, period-appropriate timetable overlap, and Assigned/Accepted dated task conflicts. Keep recurring capacity rules intact and avoid applying a new cap to dated tasks.
2. Recurring date checks require an approved horizon and recurrence dates. If known, evaluate each applicable occurrence for approved leave and dated conflicts, with block versus flag-for-cover policy subject to approval. Without trustworthy dates, preserve recurring checks and state that term-wide dated coverage is unknown. Half-day leave requires verified schema and duration policy. Existing panel conflict coverage is incomplete and should remain an explicitly documented operational issue unless an equivalent scoped check is approved.
3. Load the academic ranking signal in bulk from the exact matching published term or user-selected period for dated suggestions. With approved policy and confirmed coverage for every eligible candidate, sort by ascending academic hours, then by the existing operational ranking basis, then numeric instructor ID. Confirmed no-allocation coverage compares as zero. For missing/unreviewed terms or any missing candidate coverage, sort the entire shortlist by operational workload then instructor ID and explain the fallback. Do not filter out incomplete candidates or mix unlike ranking values.
4. Auto-fill open seats greedily in that order. Recheck mapping, same-requirement membership, clashes and capacity under locks. Skip candidates no longer eligible and report shortages. Use current committed and in-transaction slot information for capacity, and the pinned publication for academic rank until a new revision is approved. Reuse the same operational checks on touched manual and dated write routes and label authorized overrides. Align coordinator timetable/additional-task handlers with their own shortlist rules without expanding the work to unrelated workflows. Legacy writers can still race until they adopt equivalent locking. Preserve operational leave, panel and urgent replacement ranking.

~~~mermaid
flowchart TD
    A[Date or identified recurring requirement] --> B[Apply operational eligibility]
    B --> C{Matching publication and comparable coverage?}
    C -- Yes --> D[Sort by academic hours, operational hours, then ID]
    C -- No --> E[Sort by operational hours then ID]
    D --> F[Label suggestions or recheck before assigning]
    E --> F
~~~

## 7. Import and existing data

- Start with empty academic tables. Provide a private local `scripts/ucsc_workload_import.php` with dry-run default. Select revision, exact period, formula version and source interpretation before any draft write. Restrict workbook and mapping artifacts to approved local storage outside tracked paths. Logs and fixtures contain only synthetic keys, source coordinates and safe aggregates. No hidden-sheet contact data or workbook uploads.
- Resolve workbook identifiers privately to existing instructor IDs by human review. Never infer identity from initials or create users. Detect ambiguous and unmatched tokens, duplicate mappings, missing course joins and draft roster gaps. Leave missing course code NULL with an explicitly chosen internal key. Retain row identities unless authorized to group split offerings. Unresolved identities or interpretation choices block publication.
- Preview normalized inputs, lecture calculation modes, exceptional literals, category counts and variances from both baselines. Audit the source hash, differing lines and review outcomes. Detect reimport on checksum/term plus stable source coordinates, and converge on the same draft tuples under a lock. A differing workbook requires preview of changes and explicit draft resolution. Never overwrite a published period. No legacy data is rewritten or converted from timetable or task duration. Verify imported manual allocations and approved occurrence links before staffing sync.

## 8. Acceptance and testing

| Area | Acceptance cases |
|---|---|
| Workbook replay | Check all 721 formula cells (198 course, 5 row counts, 518 allocation), 37 instructor records, 147 activity allocations and 6,416 hours. Independently check 6,412 as the pending same-row result and J8/P8 as the only changed numeric outputs. |
| Category arithmetic | With F=2, I=4, K=230, expect 90/60/120/15/30/30 and 345 hours, six counts. Fraction 0.30 yields 27. Full with fraction recorded still yields 90. Literal 27 yields 27. |
| Overrides and rounding | Marking K=7/8/230 gives 0/1/15. G=60 override gives 60 in both coordination categories and leaves lecture unchanged. J=0 override gives zero practical/tutorial hours. L=0 at K=25 stays zero. Missing necessary data blocks official totals, unused blanks do not. Test precision, invalid modes and overflow. |
| Duplicate and concurrency | Two participants receive full same-activity credit. Replayed or concurrent same-tuple writes give one allocation. A distinct occurrence credits the same instructor again. Contested seat writes do not overfill, and locks/rollback preserve both ledgers. |
| Timetable lifecycle | Mapped/unmapped manual and auto staffing, multi-slot shared key, room/time edits, removal of first/last supporting slot, instructor transfer, leave cover, deletion and semester change. Frozen totals remain unchanged. |
| History/reporting | Publish and supersede revisions with pinned formula, query both and verify category totals, zero vs unknown and period labels. Instructor sees only own data. Scope management reports correctly and preserve operational views with flags disabled. |
| Smart suggestions | Test stream, term, approved leave, recurring and dated overlap, back-to-back slots, cap, published completeness, fallback and stable ties. The lower academic total never bypasses operational eligibility. |
| Privacy and security | Test all seven role permissions plus direct URL/POST attempts, cross-instructor and cross-period IDs, CSRF, unapproved publish, and safe draft/error displays. Validate logs, fixtures and the Git diff for confidential data. |
| Migration and regression | Verify clean and representative sanitized restores, idempotent rerun, partial DDL recovery, FK/delete behavior and flags-off rollback. Exercise login, room booking, presentation panels, attendance, task CRUD, timetable, leave and urgent replacements, dashboards and weekly alerts. |

## 9. Decision register

| Classification | Decision or observation | Gate |
|---|---|---|
| Verified from workbook | Standard factors, six categories, rounding, full credit per non-lecture position, literal exceptions and different lecture formula modes. | Implement as versioned calculation behavior. |
| Verified from workbook | Five uneven marking references, unused seventh instructor column, no academic cap, no unique term or panel rule. | Preserve the original baseline and keep the alternative pending. |
| Verified from existing application code | Separate task/timetable sources, personal weekly limit, stream rules, inconsistent term/date filtering, operational replacements and schema/export drift. | Preflight and regression gate. |
| Proposed technical design | Additive schema, immutable revisions, explicit occurrence identity and audit, optional sync, reviewed coverage and all-candidate fallback. | Architecture approval. Implement safely behind flags. |
| Pending UCSC confirmation | Historical period, identity/roster mapping, missing codes, course splits and genuine repeated activity identity. | Blocks production import/academic linking; draft previews can proceed. |
| Pending UCSC confirmation | Marking reference disposition, H25/H46, literal exception reasons, contribution normalization, seventh position and changing formula factors. | Blocks declaring corrected historical totals official or generalizing exceptions. Explicit modes and rule versions can be implemented safely. |
| Pending UCSC confirmation | Who can review/publish, approved audience and department scope, meaning of confirmed zero, use in ranking, and whether panels/other work qualify. | Blocks production visibility, publication and academic ranking. Preserve six-category scope pending evidence. |
| Pending UCSC confirmation | Recurrence dates and temporary conflict/cover policy, eligibility of permanent staffing edits, semester rollover retention. | Blocks automatic date-wide eligibility changes or propagation of cover to academic credit. Existing schedules can continue and mappings can be reviewed in draft. |

## 10. File-by-file roadmap

| Milestone | Planned files and work | Dependencies, risks, deliverables and acceptance |
|---|---|---|
| **4 — Database integration** | New `database/ucsc_workload_migration.sql`, `database/ucsc_workload_rollback.sql`, `docs/UCSC_SCHEMA_PREFLIGHT.md`. Preserve baseline `database/smart_instructor_system.sql` and document the additive order. | Requires architecture approval and sanitized schema comparison. Risk is FK mismatch or partial DDL. Deliver schema and staged migration/rollback evidence. Accept exact constraints, preserved legacy records and rehearsed recovery. |
| **5 — Calculator** | New `includes/ucsc/WorkloadCalculator.php`, `includes/ucsc/WorkloadRepository.php`, `includes/ucsc/WorkloadService.php`, `scripts/ucsc_workload_import.php` and calculator tests. | Requires M4 and M2 formula baseline. Risks are lost zeros, unapproved attribution and decimal drift. Accept formula tests, reviewed import preview, audit and reproducible revision reports. |
| **6 — Timetable sync** | New `includes/ucsc/TimetableSync.php`. Modify `coordinator/timetable_requirements.php` for mapping and staffing writes, `non_academic/timetable_records.php` for scoped edits/deletes and term handling, and `includes/functions.php` for transactional timetable entry points. | Requires M4/M5 and verified operational schema. Risks are slot drift, duplicate assignment and term rollover. Accept mapped and unmapped paths, edit/removal reconciliation and frozen history. |
| **7 — Frontend** | New `workload/index.php`. Update `includes/role_check.php`, `includes/sidebar.php`, `includes/dashboard_ui.php`, `instructor/workload.php`, `chief_coordinator/workload_monitoring.php`, `chief_coordinator/reports.php`, `director/workload_distribution.php` and `director/reports.php`. Reuse existing role-dashboard callers. | Requires M5, M6 for staffing evidence and agreed role capabilities before exposure. Risks are leakage and mixed units. Accept role-scoped, labelled output and preserved navigation and operational views. |
| **8 — Smart allocation** | New `includes/ucsc/WorkloadRanking.php`. Update `includes/functions.php`, `coordinator/smart_suggestions.php`, `coordinator/additional_tasks.php` and `coordinator/timetable_requirements.php` to reuse eligibility and add exact-period ranking. | Requires M5–M7 and approval before activation. Risks are unintended eligibility changes and stale ranking. Accept completeness fallback, deterministic ordering, capacity/conflict tests and preserved replacement flows. |
| **9 — Tests and validation** | Proposed `tests/ucsc_workload_calculator_test.php`, `tests/fixtures/ucsc_workload_anonymized.json`, `tests/ucsc_timetable_sync_test.php` and `tests/ucsc_workload_acceptance.md`. Rerun the private import/replay on authorized local data. | Requires M4–M8. Risk is treating policy decisions as passing tests. Deliver full acceptance matrix, reconciliation, recovery evidence and documented remaining gaps. |
| **10 — Documentation and review** | Proposed `docs/UCSC_WORKLOAD_OPERATIONS.md` and `docs/UCSC_WORKLOAD_RELEASE_CHECKLIST.md`. Update existing documentation entry point if present. Keep accepted M1/M2 reports intact. | Requires M9 and decision register disposition. Accept sign-off on terminology, formula behavior, permissions, operations and rollback before production activation. |
| **11 — GitHub PR** | Review aggregate diff on the feature branch and later prepare PR description with test, schema and rollout evidence. No new tracked file required solely for a PR. | Requires M10 and later authorization to publish. Risk is confidential fixture leakage or premature activation. Accept a reviewable PR against the intended base with checks, deployment gates and outstanding decisions identified. |

Milestone 3 delivers the architecture only. Database status, institutional policy and runtime behavior are to be verified through the described milestones.
