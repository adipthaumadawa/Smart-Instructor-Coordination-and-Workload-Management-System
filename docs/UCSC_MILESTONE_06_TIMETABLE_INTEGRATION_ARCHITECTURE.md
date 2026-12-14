# UCSC Milestone 6 — Timetable Integration Architecture and Plan

## Status and scope

This document records a read-only architecture investigation for integrating timetable staffing with UCSC academic workload allocations. It proposes an implementation approach; **no code, schema, database, or timetable workflow was changed**. No SQL was executed. Operational weekly workload formulas and UCSC `ucsc-v1` academic formulas remain independent.

The current branch is `feature/ucsc-workload-integration`. The working tree contains untracked milestone artifacts and reports; this investigation did not alter them.

## 1. Existing architecture assessment

### Timetable data model

The checked-in SQL export defines two operational timetable representations and an instructor slot table:

| Object | Relevant fields and role | Source |
|---|---|---|
| `timetables` | Posted schedule record: `subject_name`, `course`, day/time, room, textual semester, numeric `academic_year`. In the checked-in export, `requirement_id` is absent. | [`database/smart_instructor_system.sql`](../database/smart_instructor_system.sql#L246-L256) |
| `timetable_requirements` | Requirement offered to coordinators: subject, day/time, location, optional `academic_stream_id`, required instructor count, textual semester/year, staffing status, author. | [`database/smart_instructor_system.sql`](../database/smart_instructor_system.sql#L258-L272) |
| `timetable_slots` | One instructor assignment to a requirement; includes copied subject/time/location/term fields, `auto_assigned`, assigning user. Multiple instructor rows may refer to one requirement. | [`database/smart_instructor_system.sql`](../database/smart_instructor_system.sql#L274-L288) |

The live local schema was previously reported to contain `timetables.requirement_id`, `timetable_requirements.student_year`, `finalized`, and other objects absent from the checked-in dump. Milestone 4 verified the legacy discrepancy objects, but this report does not re-query the database. Before a sync implementation, confirm current deployed definitions, indexes, FK actions, and `finalized`/`timetable_settings` fields from an approved staging snapshot. The checked-in SQL is not a complete representation of the runtime schema.

The non-academic timetable page creates a `timetable_requirements` row and a corresponding `timetables` record in one transaction ([`non_academic/timetable_records.php`](../non_academic/timetable_records.php#L297-L338)); `sync_timetable_requirement()` tries to associate `course` with `academic_streams.code` and writes requirement metadata ([same file](../non_academic/timetable_records.php#L146-L195)). This association indicates stream, not UCSC course offering identity. The `course` form value therefore cannot safely identify `ucsc_course_offerings.course_code` or `offering_key`.

There is also an apparent field-contract mismatch requiring review: the helper parameter is named `studentYear`, but add/edit callers pass `$academicYear`; it is converted to an integer only when the entire string is digits. Values such as `2025/2026` therefore become NULL for `student_year`, while `academic_year` is separately written. Do not rely on `student_year` to identify the course's academic term or fix this unrelated legacy behavior as part of sync without a scoped decision.

Requirements are staffed separately. Manual assignment inserts one `timetable_slots` row per selected instructor and refreshes requirement status ([`coordinator/timetable_requirements.php`](../coordinator/timetable_requirements.php#L145-L231)); auto-fill delegates to `autoAssignTimetableRequirement()` ([same file](../coordinator/timetable_requirements.php#L234-L255), [`includes/functions.php`](../includes/functions.php#L832-L880)). `finalized` is a workflow marker, not proof of complete academic allocation coverage. Current manual/automatic paths check duplicates and schedule conflicts, but multi-row writes are not consistently enclosed in one transaction.

Requirement edits in the non-academic page update the requirement and master timetable row ([`non_academic/timetable_records.php`](../non_academic/timetable_records.php#L403-L472)); instructor slots contain copied time/subject/location values, so existing code can leave these copies stale. Requirement deletion cascades to its `timetable_slots` by the legacy FK ([export constraints](../database/smart_instructor_system.sql#L676-L681)); the non-academic delete flow also explicitly deletes the associated requirement ([`non_academic/timetable_records.php`](../non_academic/timetable_records.php#L360-L394)). Semester switching currently deletes records by semester label without scoping the academic year ([same file](../non_academic/timetable_records.php#L64-L103)). These behaviors must be addressed or gated in the sync change set; they are not reasons to rewrite unrelated scheduling behavior.

### Operational workload boundary

`getInstructorWeeklyHours()` sums durations from `timetable_slots` and supports optional textual semester/year filters ([`includes/functions.php`](../includes/functions.php#L632-L665)). Candidate eligibility uses active instructor status, optional stream equality, existing assignment, weekly time conflict, and `max_weekly_hours` ([same file](../includes/functions.php#L723-L788)). This is weekly operational capacity and must continue to drive scheduling eligibility. UCSC academic semester hours must not be compared with `max_weekly_hours` or used to change operational totals.

### UCSC architecture already implemented

The academic migration defines six InnoDB tables and no seed data. `ucsc_timetable_links` has `requirement_id INT` as its primary/foreign key with `ON DELETE CASCADE`, plus offering, activity category, occurrence key and audit actor/time ([`database/ucsc_workload_migration.sql`](../database/ucsc_workload_migration.sql#L182-L199)). Thus, one requirement can map to at most one academic occurrence. Multiple requirements can map to the same offering/category/occurrence because the occurrence lookup index is non-unique. The link FK makes requirement deletion remove the link only; it does not cascade into allocations.

`ucsc_activity_allocations` enforces unique `(offering_id, category, occurrence_key, instructor_id)` identity and same-term offering and roster membership through composite FKs ([migration](../database/ucsc_workload_migration.sql#L144-L180)). A given instructor gets one allocation for one occurrence, while legitimate multiple instructors and distinct occurrences remain supported. Non-lecture allocations each receive full formula credit, per verified architecture and workbook analysis ([`docs/UCSC_MILESTONE_03_INTEGRATION_ARCHITECTURE.md`](UCSC_MILESTONE_03_INTEGRATION_ARCHITECTURE.md#L80-L97)).

`UcscWorkloadCalculator` is pure and versioned (`ucsc-v1`), and checks duplicate allocation identities ([`includes/ucsc/WorkloadCalculator.php`](../includes/ucsc/WorkloadCalculator.php#L4-L13), [#L100-L145](../includes/ucsc/WorkloadCalculator.php#L100-L145)). `UcscWorkloadRepository` is injected-PDO, parameterized and read-only; it loads links only for an explicit term/revision ([`includes/ucsc/WorkloadRepository.php`](../includes/ucsc/WorkloadRepository.php#L81-L101), [#L182-L200](../includes/ucsc/WorkloadRepository.php#L182-L200)). `UcscWorkloadService` calculates within a consistent read snapshot and deliberately marks course coverage unverified ([`includes/ucsc/WorkloadService.php`](../includes/ucsc/WorkloadService.php#L25-L83)). None of these components currently writes or synchronizes timetable data.

## 2. Timetable-to-academic mapping proposal

### Mapping unit

Map a **`timetable_requirements` row** to one explicitly selected tuple:

`(academic term revision, course offering, activity category, occurrence_key)`

Do not map each `timetable_slots` row separately. Those rows represent instructors assigned to a recurring requirement, not distinct UCSC activities. Where several weekly requirements represent meetings of one academic activity, each requirement receives a link to the same tuple. If the course has two real distinct activities of the same category, the coordinator selects two distinct occurrence keys. A different key must be deliberate and reviewable; the system cannot infer it from day, time, room, subject text, slot ID, or assignment row count.

The migration's `ucsc_timetable_links` primary key supports this one-link-per-requirement model. Before implementation, verify that the live table definition matches the approved migration and that existing `requirement_id` values are present and valid.

### Identification and entry responsibilities

| Value | Recommended source | Confidence / requirement |
|---|---|---|
| UCSC academic year and semester | Explicit selection of an existing `ucsc_workload_terms` revision; the selection is fixed for the transaction. | Required. Parse legacy labels only for display or candidate filtering; never silently choose a latest term. |
| Course offering | Manual, authorized coordinator selection from offerings belonging to the selected exact term revision. | Required. `academic_streams.code`, `timetables.course`, and `subject_name` are not sufficient keys. Course code may be NULL, so stable `offering_key` is the internal identity. |
| Activity category | Manual coordinator selection among the six supported UCSC categories. | Required. Timetable metadata has no activity-type field. Do not infer lecture/practical/tutorial from title, duration, or room. |
| Academic occurrence | Manual selection or creation of a stable occurrence key within an offering/category. | Required when multiple occurrences are possible. Grouping several requirements under one key needs human confirmation. |
| Instructors | Derive distinct instructor IDs from `timetable_slots` for all requirements currently linked to that occurrence. | Derived operational participants, not automatic confirmation that the term roster is complete. Add/retain roster membership in `ucsc_term_roster`; new membership should remain `pending` until authorized review. |
| Academic workload inputs and overrides | Existing offering inputs and explicit lecture mode/fraction/literal on academic allocation records, entered/reviewed through academic workload workflow. | Do not derive from scheduled slot duration, number of weekly meetings, `required_instructors`, or operational task duration. NULL remains missing; zero remains explicit zero. |
| Author and action time | Authenticated application user and server UTC timestamp. | Derived only from verified session identity; never trust posted actor IDs. |

Term consistency requires a reviewed normalization from operational strings such as `Semester 1` and year forms to the exact academic year and numeric semester already selected. The operational active-semester setting is only a string and currently has a deletion path by label. It is not an adequate academic term selector on its own.

### Proposed workflow

```mermaid
flowchart TD
    A[Requirement created or existing requirement selected] --> B{Explicit academic mapping present?}
    B -- No --> C[Continue operational scheduling only]
    B -- Yes --> D[Coordinator selects exact term revision]
    D --> E[Select course offering, category, occurrence]
    E --> F[Validate term, requirement and offering scope]
    F --> G[Inspect all requirement links for the occurrence]
    G --> H[Derive distinct assigned instructor IDs from timetable_slots]
    H --> I[Reconcile draft allocation tuples idempotently]
    I --> J[Keep new roster membership pending]
    J --> K[Show linked requirements, participants and unresolved inputs]
    K --> L[Coordinator reviews course completeness separately]
    B -- Yes; published term --> M[Keep academic revision immutable; operational edit follows approved divergence path]
```

Course allocation completeness has no currently supported database field or service workflow. Until approved, course summaries must retain `coverage_status=unverified`/`unavailable`, NULL confirmed course totals, and known allocated amounts separately, as required by Milestone 5.2. Neither a finalized timetable requirement nor a complete staffing count may be used to mark a course academically complete.

## 3. Synchronization architecture

### Proposed component boundary

Add `includes/ucsc/TimetableSync.php` as a narrow application service, with write methods in a separate academic repository or in a deliberately write-capable extension of the repository. Keep the pure calculator unchanged. Inject the same PDO used by the operational timetable route; do not open a second implicit connection.

```mermaid
flowchart LR
    UI[Coordinator mapping and allocation actions] --> Route[Timetable route / transactional entry point]
    Staff[Non-Academic timetable create, edit, delete] --> Route
    Route --> Op[(timetable_requirements + timetable_slots + timetables)]
    Route --> Sync[TimetableSync service]
    Sync --> Validate[Exact draft term + offering + category + occurrence validation]
    Validate --> Academic[(ucsc_timetable_links + ucsc_term_roster + ucsc_activity_allocations + ucsc_workload_events)]
    Academic --> Read[WorkloadRepository / WorkloadService]
    Op --> Read
    Read --> Calculator[Pure ucsc-v1 calculator]
    Calculator --> Output[Academic summaries; separate from weekly operational views]
```

The read repository stays read-only. The sync writer validates link ownership, exact `term_id`/`revision`, offering membership, draft status and roster FK requirements before writes. All records remain in the same database transaction; the calculator only receives normalized academic data and is never invoked to mutate schedules.

### Hooks to plan for

1. **Mapping action:** add an explicit coordinator action on a requirement to link/unlink its academic occurrence. Existing non-academic posting must remain usable without a map.
2. **Manual staffing:** after a successful `timetable_slots` insert/delete, reconcile that requirement's mapped occurrence using distinct instructor IDs across every linked requirement.
3. **Automatic staffing:** route each successful auto-assignment through the same reconcile method; do not create academic credit separately in a second algorithm.
4. **Requirement/master record edit:** room/day/time-only edits do not change academic attribution. Course, term, offering, category, or occurrence remaps require reconciliation of both old and new identity. Review copied `timetable_slots` fields because current edit code updates the requirement but not all assigned slot copies.
5. **Removal:** capture the link and affected allocation identities before requirement deletion cascades the link. Remove only schedule-derived draft attribution with no remaining linked staffing support and no `manual_retained` marker. Preserve independent/imported/manual academic allocations and emit a review event where a choice cannot be derived safely.
6. **Instructor replacement:** ordinary permanent staffing changes may reconcile draft membership for explicitly mapped occurrences. Leave cover, urgent replacement and dated-task replacement remain operational and must not transfer semester academic credit unless UCSC approves that rule.
7. **Semester/revision change:** select a new exact draft revision; do not rewrite or reuse old links across terms. Do not infer migration by toggling the existing operational active semester. Historical revisions and allocations remain preserved.

## 4. Consistency, idempotence and rollback

### Duplicate and concurrency strategy

- Treat `(offering_id, category, occurrence_key, instructor_id)` as the canonical academic allocation identity already protected by `uq_ucsc_allocation_identity`.
- Treat `requirement_id` as the idempotent link key already protected by `ucsc_timetable_links` primary key. Validate that a requirement cannot point into an offering from another term/revision; the current FK only directly binds offering ID, so service validation must confirm the selected term and that the offering belongs to it.
- Derive a **set** of instructor IDs from all `timetable_slots` joined to every requirement linked to the same occurrence. Multiple requirements and repeated slots for the same instructor must yield one allocation tuple. A different instructor gets its own tuple. A genuine separate activity gets a different `occurrence_key`.
- Lock the selected requirement and draft term/revision before reconciliation, use a deterministic lock order (term, requirement IDs in ascending order, then relevant links/allocations), and re-read the current slot/link set after acquiring locks. Unique constraints remain the final duplicate guard.
- Use explicit idempotent insert/update decisions, not blind replacement. Do not overwrite manual/imported rows or instructor lecture modes with values derived from operational staffing. Preserve `manual_retained`; review collisions rather than silently changing academic inputs.
- Service writes should check statement results, use prepared parameters, and fail closed on missing requirements, unknown links, unsupported categories, published/superseded terms, missing roster membership, or inconsistent term selection.

### Transaction boundary

Any operation that changes operational staffing and its draft academic attribution should use one PDO transaction on InnoDB. The transaction should cover the operational slot insert/delete/update, requirement status refresh, roster reconciliation, allocation reconciliation, links as applicable, and append-only event records. Failure at any stage rolls all changes back. Existing code paths that do not use a mapped occurrence retain their current operational path; synchronization is opt-in.

Do not call `UcscWorkloadRepository::withConsistentReadSnapshot()` inside a write transaction as a substitute for write transaction orchestration. For a caller-owned MariaDB transaction, `beginConsistentReadTransaction()` is a read snapshot helper that sets the next transaction to REPEATABLE READ; it is not a generic write transaction manager. The sync service should begin a normal transaction before reads/writes and enforce its write isolation/locking policy explicitly. Never commit a transaction owned by the route or caller.

Deleting operational records is reversible only until commit. Before deletion, persist the identity needed to reconcile the draft allocation and audit event. Requirement deletion will cascade its timetable slots and academic link, but academic allocations are intentionally independent and historical records remain. If sync fails, rollback the deletion. For edits affecting a published occurrence, do not mutate published academic rows; present and record an operational divergence or block the edit according to a UCSC-approved rule.

Feature disablement should stop new sync writes while preserving all academic links, allocations and event history. Normal rollback is application-level disablement/reversion, not dropping tables or deleting historical academic data.

## 5. Security and permission requirements

The accepted Milestone 3 role design assigns academic draft maintenance and mapping to the Instructor Coordinator, with Chief Instructor Coordinator oversight/review subject to confirmed capability rules; Non-Academic Staff continue posting schedule facts but do not choose course offering/category or publish academic workload. Instructors receive only their own authorized academic output. Admin, Director and Project Coordinator do not gain raw workbook or write access by implication. These are proposed application permissions, not confirmed UCSC institutional policy.

Implementation should enforce authorization server-side for every mapping/reconciliation action, CSRF protection on existing POST workflows, positive identifier validation, prepared statements, same-term checks, and audit actor from the session. Do not return peer instructor details to instructor views. Do not log workbook rows, personal data, credentials, or full SQL payloads. Apply existing role middleware and keep academic permissions separate from existing timetable posting permissions. Confirm whether Chief Instructor Coordinator review/publish rights are approved before enabling them.

## 6. Testing and acceptance strategy

Use synthetic identities and a disposable MariaDB schema with the approved six-table migration; never use production instructor records as fixtures. Add deterministic service tests and transaction-level MariaDB integration tests.

| Area | Acceptance tests |
|---|---|
| Opt-in mapping | Unmapped requirement create/edit/staff/delete remains operational-only and behaviorally unchanged; mapping requires explicit term, offering, category and occurrence. |
| Term/course identity | Exact term revision and same-term offering enforced; reject published/superseded target; reject ambiguous legacy semester/year; no fallback to latest revision. |
| Multiple requirements | Two requirements linked to one occurrence with same instructor produce one allocation; distinct instructors produce separate full-credit allocations; a separate occurrence remains separately counted. |
| Manual/automatic staffing | Both routes call one reconciliation function; duplicate assignment remains prevented; auto/manual origin and actor audit are retained; schedule conflicts and weekly caps remain operationally evaluated. |
| Edits | Room/time-only change preserves mapping and membership; instructor/course/term/occurrence change reconciles old and new tuples; stale copied slot metadata is either synchronized transactionally or explicitly excluded from academic identity. |
| Removal/replacement | Deleting one of several linked requirements preserves instructor credit supported by another; deleting the last removes only eligible schedule-derived draft allocations; retained/imported rows survive; temporary leave cover does not transfer academic credit. |
| Incomplete coverage | Finalized requirement and filled required seats do not mark course complete; missing inputs stay incomplete; NULL and explicit zero remain distinct; known partial amount remains separate from confirmed total. |
| Publication/history | Published rows never change after operational edit/removal; new semester/revision uses new links; old reports remain stable after timetable cascade deletion. |
| Atomicity/concurrency | Inject failure after operational and after academic writes; assert full rollback. Concurrent duplicate mapping/assignment serializes to one tuple. Confirm deterministic lock order and deadlock retry policy, if approved. |
| Security/regression | Role denial, CSRF, ID tampering, audit actor, no personal-data leakage; run existing timetable, availability, operational workload, leave/replacement, dashboards, assignment and status tests. |

Acceptance should compare operational row counts/values before and after unmapped workflows and confirm academic output remains separate from weekly `getInstructorWeeklyHours()` and `max_weekly_hours` decisions.

## 7. Risks and unresolved decisions

### Risks grounded in code/schema

1. **No trustworthy course/activity key in timetable records.** `course` is used as a stream code, and title is free text. Auto-mapping would create false academic links.
2. **Term inconsistency.** Operational semester is textual; `timetables` year and requirement year are strings with different defaults; the active-semester switch does not include year in its delete filter. Never infer academic period from that global setting alone.
3. **Legacy schema drift.** The checked-in dump omits fields/tables used by current pages, including the requirement link. Confirm staging shape before preparing compatibility changes.
4. **Requirement year field mismatch.** The current helper call passes the academic year to a `student_year` parameter, which becomes NULL for slash-separated academic-year values. Do not treat `student_year` as term identity.
5. **Duplicate slot-copy state.** Requirement edit paths can update master/requirement data without refreshing all copied slot columns; academic identity must be read from a canonical row and mapping, not copies.
6. **Cascade/reconciliation gap.** Link deletion cascades from requirement deletion while allocation rows remain. Reconciliation must capture affected occurrence before cascade and preserve independent/manual allocations.
7. **Transactions are uneven.** Add/manual/auto paths do not all wrap each multi-row staffing action in one transaction, so sync cannot safely be implemented as an after-the-fact best-effort write.
8. **Coverage semantics.** `finalized` and `required_instructors` concern staffing only. Course-level academic completeness remains unsupported, so complete course totals must stay unavailable/unverified.

### Decisions requiring confirmation

| Decision | Classification | Blocking effect |
|---|---|---|
| Which UCSC period corresponds to each legacy semester/year value, including historical records and rollover? | Pending UCSC/owner confirmation | Blocks automatic linking; manual exact term selection can proceed in a draft. |
| Who is authorized to map requirements, create occurrences, confirm roster coverage, mark course allocation complete, and publish? | Pending UCSC policy | Blocks production permissions and publication. |
| Does an operational staffing change on a published academic term proceed with an audit-only divergence, or must it be blocked pending a successor draft? | Pending policy | Blocks automatic sync on published terms; safe default is no academic mutation and require review. |
| Does permanent staffing replacement transfer academic credit, and what exactly distinguishes it from temporary leave/urgent cover? | Pending UCSC policy | Blocks automatic credit transfer; keep temporary replacement operational-only. |
| How are recurring weekly requirements grouped as one occurrence, and what identifies a genuine second activity? | Pending coordinator/UCSC convention | Blocks bulk/automatic grouping; require explicit occurrence mapping. |
| When should a course be considered allocation-complete, including courses with no recorded allocations? | Pending UCSC workflow/policy | Blocks confirmed course totals and any use of course absence as confirmed zero. |
| What should happen when timetable master record is deleted but other requirements or manually retained academic allocations remain? | Technical workflow plus policy review | Blocks destructive reconciliation; preserve academic rows and require review where evidence is insufficient. |

Pending business rules must remain disabled or explicit workflow choices. No semester workload maximum, implicit lecture fraction, timetable-duration formula, or new instructor eligibility rule is proposed.

## 8. Proposed Milestone 6 implementation phases

| Phase | Planned files / work | Dependencies and acceptance |
|---|---|---|
| **6.1 — Runtime schema and mapping contract** | Read-only confirm staging `SHOW CREATE TABLE` equivalents for `timetables`, `timetable_requirements`, `timetable_slots`, `timetable_settings`, `finalized`, FK actions and indexes. Finalize exact term normalization and requirements-to-occurrence contract. | Must reconcile live/export drift first. Acceptance: schema evidence, no ambiguous term conversion, explicit occurrence rules, decisions recorded. |
| **6.2 — Sync service and repository writes** | Add `includes/ucsc/TimetableSync.php`; add narrowly scoped write methods to a new `includes/ucsc/TimetableSyncRepository.php` (preferred) while leaving `WorkloadRepository.php` read-only. | Depends on M4 migration and M5.2 MariaDB validation. Acceptance: draft-only checks, same-term validation, idempotent link/reconcile, audit, no formula/operational changes. |
| **6.3 — Explicit coordinator mapping** | Modify `coordinator/timetable_requirements.php`; add a focused mapping form/handler or partial using existing design. | Requires approved mapping permissions and explicit offering/category/occurrence selection. Acceptance: unmapped workflows unchanged; no inference from stream/title. |
| **6.4 — Atomic staffing and schedule hooks** | Refactor only touched write entry points in `coordinator/timetable_requirements.php`, `non_academic/timetable_records.php`, and `includes/functions.php` to share transactional reconciliation for manual/automatic slot insert/delete and selected edits. | Depends on 6.2–6.3. Acceptance: operational and draft academic updates commit/rollback together, assignment uniqueness remains, requirement delete preserves history. Correct stale copied fields only where necessary to keep the touched path consistent. |
| **6.5 — Reconciliation, retirement and preview** | Add a review/report endpoint or service command for mapped/unmapped requirements, linked occurrence participant differences, pending roster membership and stale mappings. Feature flag gates writes; no bulk auto-link/import. | Requires an authorized coordinator review process. Acceptance: dry-run reconciliation, no silent changes, safe disablement, stable published history. |
| **6.6 — Validation and activation review** | Add `tests/ucsc_timetable_sync_test.php`, sanitized acceptance fixtures and update milestone documentation. Run PHP 8.2 tests and disposable MariaDB transactional tests. | Requires all earlier phases; production sync stays off until decisions and regression evidence are accepted. Acceptance includes matrix in §6, row-count comparison, rollback evidence and permission review. |

## Readiness assessment

The schema and service can support explicit requirement-to-occurrence links, and the unique allocation key is suitable for duplicate-safe idempotent reconciliation. Existing timetable data cannot safely auto-identify offerings or academic occurrences. The next implementation step should therefore begin with schema-shape confirmation and an explicit coordinator mapping contract, followed by a draft-only transactional sync service. Automatic mapping, course completion, publication behavior on schedule changes, and any transfer of academic credit remain blocked pending the decisions above.

### Primary code references

- Operational timetable schema: `database/smart_instructor_system.sql:246–288,676–681`.
- Academic mapping/allocation constraints: `database/ucsc_workload_migration.sql:144–199`.
- Operational schedule posting/edit/delete/semester behavior: `non_academic/timetable_records.php:64–103,146–195,297–338,360–394,403–472`.
- Manual/auto coordinator staffing: `coordinator/timetable_requirements.php:120–231,234–315`.
- Operational weekly hours/conflicts/eligibility/status/auto-fill: `includes/functions.php:632–880`.
- Pure calculator: `includes/ucsc/WorkloadCalculator.php:4–13,22–98,100–145`.
- Read-only repository and exact term-scoped links: `includes/ucsc/WorkloadRepository.php:81–101,104–164,166–200`.
- Service snapshots and conservative course coverage: `includes/ucsc/WorkloadService.php:17–83`.
- Accepted architecture and workflow assumptions: `docs/UCSC_MILESTONE_03_INTEGRATION_ARCHITECTURE.md:86–109,117–132,146–162,183–186`.
- Accepted database testing status and unresolved course coverage: `docs/UCSC_MILESTONE_05_02_INTEGRATION_VALIDATION.md:55–97`.
