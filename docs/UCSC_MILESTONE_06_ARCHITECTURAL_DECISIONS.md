# UCSC Milestone 6 — Architectural Decision Review

## Purpose and evidence standard

This document records the six architectural decisions, subsequent project-owner approvals, and remaining implementation/release gates. It follows the accepted Milestone 3 integration architecture, the Milestone 6 timetable plan, and the disposable-schema evidence in [Milestone 6.1.2](UCSC_MILESTONE_06_1_2_DISPOSABLE_SCHEMA_VERIFICATION.md). Project-owner approval establishes application requirements only; it does not establish UCSC institutional policy.

Evidence labels used below:

- **VERIFIED** — established by checked-in source/schema or the recorded read-only metadata from `ucsc_workload_disposable_42`.
- **ASSUMPTION** — a plausible interpretation that source/schema does not establish.
- **PROPOSED** — recommended technical design, not implemented or approved.
- **REQUIRES APPROVAL** — approval is still needed before the affected behavior can be enabled. Later dated approval entries supersede earlier pending labels where applicable.

Runtime schema statements refer only to the disposable database. **Production was never accessed; its schema remains unverified.** The no-change statement records the scope of the original architecture review; subsequent approved application work is recorded in the dated approval section below.

## Decision 1 — `timetable_requirements.finalized` schema discrepancy

### Existing situation

- **VERIFIED:** The checked-in base definition of `timetable_requirements` omits `finalized` ([`database/smart_instructor_system.sql:258–272`](../database/smart_instructor_system.sql#L258-L272)); a later ALTER adds `finalized TINYINT(1) NOT NULL DEFAULT 0` ([same file:721–722](../database/smart_instructor_system.sql#L721-L722)).
- **VERIFIED:** Read-only disposable runtime metadata confirms the column is absent there, while `student_year` is present. This establishes schema drift in that disposable snapshot only; it does not prove production has the same drift.
- **VERIFIED:** `coordinator/timetable_requirements.php` documents the dependency at lines 22–27, checks it after `SELECT *` at 152–167, explicitly selects it for auto-fill at 238–250, writes it for complete/reopen at 267–287, and uses it to split pending/completed views at 362–370.
- **UNVERIFIED:** Why the disposable snapshot lacks it. Plausible explanations include a structure export from before the ALTER or an import that omitted the standalone ALTER. No migration history proves which occurred.

### Risks and approaches

| Approach | Benefits | Risks/data effect |
|---|---|---|
| A. Keep the column in the checked-in export only | No immediate action. | **Not recommended:** coordinator auto-fill and complete/reopen SQL can fail; missing keys in `empty()` checks may make existing rows appear pending. Timetable workflow behavior is inconsistent with the intended UI. |
| B. Remove application dependency and infer completion from staffing | Avoids schema dependency. | Changes a deliberate coordinator workflow: source comments state completion is an explicit decision, not simply reaching `required_instructors`. It could reopen/close records incorrectly and cannot recover prior explicit state. |
| C. Reconcile the operational schema using the documented ALTER in a separately reviewed, additive upgrade | Aligns the intended source contract and existing application behavior; default `0` makes existing rows behave as pending. | Existing rows in a schema without the field have no recoverable explicit completed value. Setting all to `0` is a policy/data-semantic choice; do not infer completed from slot counts. Production must first be inspected and backed up through its authorized release process. |

### Recommendation and approval

**PROPOSED:** Choose C as a separate legacy operational schema remediation, not as part of the UCSC academic migration. First verify each deployment’s actual schema and migration history. On an approved disposable clone, rehearse the additive ALTER, verify coordinator list/assign/auto-fill/complete/reopen behavior, and document that preexisting rows default to pending because no trustworthy prior completion value exists. Update the checked-in baseline/migration process only after that rehearsal. Keep existing application behavior unchanged until the remediation is approved and deployed.

**Existing data impact:** No timetable, slot, or workload rows need deletion or replacement. Adding the non-null default column represents existing rows as not finalized; there is no safe automatic backfill from staffing count. Academic workload records are unaffected. **APPROVED APPROACH:** keep this as a separate additive legacy-schema remediation. Execution, production inspection, release timing and the handling of existing pending states remain separately gated.

## Decision 2 — Academic allocation provenance and ownership

### Existing situation

- **VERIFIED:** `ucsc_activity_allocations` has `manual_retained` (0/1, default 0) and nullable `source_ref`, but no origin discriminator or support table ([`database/ucsc_workload_migration.sql:144–180`](../database/ucsc_workload_migration.sql#L144-L180)).
- **VERIFIED:** `WorkloadRepository::listInstructorAllocations()` reads both fields ([`includes/ucsc/WorkloadRepository.php:134–164`](../includes/ucsc/WorkloadRepository.php#L134-L164)); the calculator and service do not use them to decide ownership. The application currently has no academic allocation writer/synchronizer.
- **VERIFIED:** `ucsc_timetable_links` identifies a requirement-to-occurrence mapping; it does not say that a matching allocation was created by that link. Removing a requirement cascades the link but does not cascade allocations.
- **ASSUMPTION to reject:** `manual_retained=0` is not proof that an allocation is timetable-owned. `source_ref=NULL` is not proof of manual ownership. Neither can safely drive deletion.

### Approaches

| Approach | Benefits | Risks/data effect |
|---|---|---|
| A. Add an explicit allocation origin (`manual`, `imported`, `timetable`, `legacy_unknown`) | Simple current ownership filter; preserves `manual_retained` as a separate safeguard. | Does not express that several requirements support one shared occurrence. Existing rows cannot be truthfully classified from current fields and must remain unknown. |
| B. Encode origin in `source_ref` | Avoids a new column. | Conflicts with its intended spreadsheet source-coordinate use; is untyped/unconstrained text and cannot represent multiple supports. Parser drift could cause wrong ownership decisions. |
| C. Add a provenance/support relation for each source, optionally with explicit origin on the allocation | Models multiple requirement supports, imported/manual origins, actor/time and active/ended support. Unique source identity can prevent duplicate support edges. | Requires additive schema and transactional writers; legacy allocations remain unclassified. More implementation and recovery work. |
| D. Use `ucsc_workload_events` as the sole provenance log | Append-oriented and already available. | Events have no allocation FK and no allocation lifecycle writer; missing/incomplete events make current ownership ambiguous and event replay is unsafe as a deletion guard. |

### Recommendation and approval

**PROPOSED:** Use C with a small explicit origin plus a provenance/support relation if schedule reconciliation must handle multiple requirements per occurrence. Mark all preexisting rows `legacy_unknown` (or the equivalent explicit unknown state) unless independent evidence supports a classification. Preserve `manual_retained` as a protection flag; do not change its current meaning by assumption. Keep `source_ref` for a separately documented source reference, not an implicit ownership protocol. Record lifecycle events as an audit complement, never as the only ownership source. Automatic deletion/replacement is allowed only for positively identified timetable-owned draft allocations after checking all remaining supports.

**Existing data impact:** No row may be backfilled to manual/imported/timetable based solely on current `manual_retained` or `source_ref`. Additive columns/relations leave old allocations intact and unknown. Sync-off rollback preserves both allocations and provenance. **APPROVED APPROACH:** explicit origin plus source/support history, legacy-unknown preservation, separate `manual_retained`, and no silent deletion. Exact migration execution and exceptional reconciliation procedures remain implementation gates.

## Decision 3 — Timetable-to-offering mapping permissions

### Existing situation

- **VERIFIED:** Timetable requirements have subject, optional stream, term strings and staffing state; they do not identify a UCSC course offering or one of the six academic categories. `timetables.course` maps to `academic_streams.code` in `sync_timetable_requirement()`, not to `ucsc_course_offerings.course_code` or `offering_key` ([`non_academic/timetable_records.php:146–195`](../non_academic/timetable_records.php#L146-L195)).
- **VERIFIED:** Academic links require one explicit offering/category/occurrence tuple and an exact term revision. `WorkloadRepository` uses exact term ID/revision and does not choose “latest” ([`includes/ucsc/WorkloadRepository.php:81–101,182–200`](../includes/ucsc/WorkloadRepository.php#L81-L101)).
- **VERIFIED:** Coordinator routes enforce `ROLE_COORDINATOR` and POST CSRF validation ([`coordinator/timetable_requirements.php:29–35,116–118`](../coordinator/timetable_requirements.php#L29-L35)); non-academic schedule entry has its own existing role gate. These facts do not establish authority to make academic mappings.
- **UNVERIFIED:** Which UCSC role/office is institutionally authorized to select terms, offerings, categories, and occurrences or approve mappings.

### Approaches

| Approach | Benefits | Risks/data effect |
|---|---|---|
| A. Let all timetable editors map | Convenient and close to schedule entry. | Broadens non-academic staff authority into academic workload decisions without an approved policy. |
| B. Let the existing Instructor Coordinator map | Reuses coordinator workflow and existing role checks. | The current role is authorized for operational instructor assignments only; academic mapping authority is not established. |
| C. Use an explicit allow-list among existing roles, with separate map/review actions | Reuses roles and server-side authorization while allowing least privilege; no new role is required. | Requires the owner to assign the capabilities; a mapping may still be wrong and needs review/audit. |
| D. Permit mapping only to an academic workload administrator | Strong separation of duties. | There is no verified existing role named for this purpose; adding a role is outside the current approved model. |

### Recommendation and approval

**PROPOSED:** C. Keep operational timetable creation/editing available when unmapped. Present only offerings belonging to the explicitly selected term revision. Authenticate actor IDs from the session, enforce CSRF, authorize every read/write server-side, and audit map/unmap/change actions. A second review step for changing an existing mapping can be introduced only if approved; do not imply it is current UCSC policy.

**Existing data impact:** Existing requirements remain unmapped and operational. Do not bulk-match using title, stream, course shorthand, year, or subject. **APPROVED APPROACH:** retain current roles and introduce narrow capabilities, separating operational editing from academic mapping. The approved role-to-capability assignment is recorded in the approval section below; remapping must use the same explicit review and audit safeguards.

## Decision 4 — Occurrence grouping and identity

### Existing situation

- **VERIFIED:** `ucsc_timetable_links` uses `requirement_id` as its PK, so a requirement has at most one academic link; multiple requirements can share an offering/category/occurrence tuple because the occurrence index is non-unique ([migration:182–199](../database/ucsc_workload_migration.sql#L182-L199)).
- **VERIFIED:** Allocations are unique by `(offering_id, category, occurrence_key, instructor_id)`, allowing multiple instructors and distinct occurrences while preventing duplicate allocation identity ([migration:144–180](../database/ucsc_workload_migration.sql#L144-L180)).
- **VERIFIED:** Operational slots represent staff assignments to recurring requirements and contain copied schedule details. No schema field says whether two weekly requirements are one academic occurrence or distinct occurrences.
- **UNVERIFIED:** UCSC’s intended definition of “occurrence” for each activity category and how to group teaching teams or meeting patterns.

### Approaches

| Approach | Benefits | Risks/data effect |
|---|---|---|
| A. Derive occurrence from subject/course/day/time/slot IDs | Little manual entry. | Unreliable: edits change keys, multiple meetings may be one activity, and different activities can share labels/times. Can duplicate or merge workload incorrectly. |
| B. Treat every requirement or timetable slot as an occurrence | Easy one-to-one synchronization. | Overcounts recurring weekly meetings and staffing rows as distinct semester activities. |
| C. Explicitly select an existing occurrence or create a distinct opaque occurrence key; allow several requirements to link to it | Matches current relation design and makes grouping intentional/reviewable. | Requires a deliberate coordinator decision and stable key lifecycle. Current schema has no human-readable occurrence label or separate occurrence entity. |
| D. Add a first-class academic occurrence table | Gives stable identity, label, lifecycle and explicit references. | Additional schema/UI complexity; not required by current migration and would need a focused design and migration decision. |

### Recommendation and approval

**PROPOSED:** Begin with C as accepted in the Milestone 6 architecture: one requirement maps to one explicit tuple `(term revision, offering, category, occurrence_key)`; several weekly requirements can deliberately reuse the same key. Create keys as opaque stable identifiers, never from timetable details. Keep offering/category/key immutable once published. If users need named occurrences or complex lifecycle before rollout, pause and approve D rather than overloading `source_ref` or changing the allocation formula.

**Existing data impact:** Existing timetable requirements stay unmapped; no UCSC allocation is created or merged automatically. A remap in a draft must capture old and new tuple and reconcile only allocations with known ownership. **APPROVED APPROACH:** explicit stable occurrence identity and intentional reuse across requirements. The mapping role is approved below; labels and input guidance may be refined without deriving identity from timetable details.

## Decision 5 — Instructor roster confirmation

### Existing situation

- **VERIFIED:** `ucsc_term_roster` records `pending` or `confirmed`, actor and confirmation time ([migration:126–142](../database/ucsc_workload_migration.sql#L126-L142)). Allocations use composite foreign keys to ensure an instructor belongs to the same term as the offering ([migration:144–164](../database/ucsc_workload_migration.sql#L144-L164)).
- **Important schema detail — VERIFIED:** the composite FK requires roster membership, but does **not** require `coverage='confirmed'`. The database CHECK only aligns pending/confirmed with `confirmed_at`. A service must decide whether allocations may be created for pending members.
- **VERIFIED:** current service reports incomplete/partial coverage conservatively; it does not implement roster creation, confirmation, or publication. The schedule’s assigned staff list cannot establish that the term roster is complete.
- **UNVERIFIED:** which UCSC office confirms instructor participation and whether an allocation may be drafted before confirmation.

### Approaches

| Approach | Benefits | Risks/data effect |
|---|---|---|
| A. Auto-confirm every instructor found in timetable slots | No extra workflow. | Treats operational assignment as academic confirmation and hides missing roster review. It is an unsupported policy. |
| B. Require confirmed roster membership before any allocation write | Strong integrity and clear authority boundary. | A pending confirmation blocks draft data capture and may make timetable-to-academic reconciliation awkward; could delay otherwise known partial allocations. |
| C. Create/retain a pending roster member and allow a draft allocation, but keep its workload/coverage explicitly incomplete; require confirmation before confirmed reporting/publication as separately approved | Preserves known partial work while distinguishing it from confirmed totals. | Requires robust service/UI states; publication gate is a policy choice not encoded by the current FK. |
| D. Do not synchronize instructor attribution until the roster is confirmed | Simple first release and low risk. | Requires manual academic allocations/confirmation workflow; timetable information remains informational only. |

### Recommendation and approval

**PROPOSED:** C best preserves known data and the calculator/service’s incomplete-coverage semantics, while the service must never present pending participants as confirmed zero or complete workload. Synchronization may create pending membership only through an authorized action. A confirmed allocation total or published term should be gated on an explicit, approved completeness rule. If that review workflow cannot be delivered in the first phase, use D temporarily; do not auto-confirm.

**Existing data impact:** Existing roster rows retain their status. Do not change pending to confirmed based on timetable slots. Existing allocations are untouched. **APPROVED APPROACH:** pending membership remains visible; explicit confirmation is separate; draft allocations may remain incomplete. The confirmer role and publication completeness gate are approved below; no confirmation is inferred from timetable staffing.

## Decision 6 — Changes after publication

### Existing situation

- **VERIFIED:** term status, revision, predecessor, publication timestamps and a unique current-published marker exist in `ucsc_workload_terms` ([migration:58–93](../database/ucsc_workload_migration.sql#L58-L93)). The database does not by itself make all child rows immutable.
- **VERIFIED:** `ucsc_timetable_links.requirement_id` has `ON DELETE CASCADE`; deleting a requirement removes its link. Allocation FKs do not cascade, so allocations remain ([migration:182–199](../database/ucsc_workload_migration.sql#L182-L199); disposable metadata confirms this). Thus deletion after publication can erase mapping provenance even though academic allocation rows survive.
- **VERIFIED:** non-academic timetable creation/edit/delete and semester switching have transactions; the switch removes records by semester label without an academic-year predicate ([`non_academic/timetable_records.php:64–110,297–348,360–394,426–472`](../non_academic/timetable_records.php#L64-L110)). Coordinator staffing/finalize/delete paths are not consistently transaction-wrapped ([`coordinator/timetable_requirements.php:120–315`](../coordinator/timetable_requirements.php#L120-L315)).
- **UNVERIFIED:** UCSC policy for operational timetable changes after academic publication, including whether to block or permit divergence.

### Approaches

| Approach | Benefits | Risks/data effect |
|---|---|---|
| A. Block operational timetable edits/deletes whenever a published mapping exists | Protects published mapping consistency. | Could prevent existing operational timetable maintenance; broad effect on current users and potentially urgent changes. |
| B. Allow changes and mutate published allocations/links to match current timetable | Always mirrors the schedule. | Violates historical snapshot integrity and can silently change semester workload; not recommended. |
| C. Allow operational change, preserve the published academic snapshot, and record divergence/change evidence; corrections go into a successor draft revision | Preserves timetable functionality and academic history. | Requires durable history before FK cascade, a review queue, and decisions about when/if to create the successor revision. |
| D. Allow operation but let the FK cascade delete the academic link | No new guard work. | Loses the relationship needed to explain published allocation provenance. It is not a sufficient historical policy even though allocations survive. |

### Recommendation and approval

**PROPOSED:** C, with one essential safeguard: capture/retain the old requirement-to-occurrence association before any requirement deletion or remap. Options include a non-cascading/tombstone mapping model or an append-only mapping-history/provenance record written in the same transaction before deletion. Keep published/superseded terms and allocations immutable; put any approved correction in a new draft revision linked as predecessor. Operational changes remain possible unless UCSC chooses a block policy. The history representation is a schema-level follow-up because the current cascade erases link rows.

**Existing data impact:** Published allocations remain unchanged. Existing link rows remain as they are until an approved transition; no link or allocation cleanup is automatic. Existing terms are not rewritten. **APPROVED APPROACH:** preserve the published snapshot and use durable mapping history with successor drafts for corrections; keep operational timetable editing separate. Operational changes may diverge from the published snapshot; academic corrections must use a successor revision and pass the approved completeness/publication controls. Production schema must be checked in its authorized pre-deployment process.

## Recommended sequence after approval

The accepted Milestone 6 roadmap defines Phase 6.2 as the sync service and write repository; 6.3 adds explicit coordinator mapping; 6.4 hooks staffing and schedule transactions; 6.5 provides reconciliation preview; 6.6 validates and reviews activation ([`docs/UCSC_MILESTONE_06_TIMETABLE_INTEGRATION_ARCHITECTURE.md:198–210`](UCSC_MILESTONE_06_TIMETABLE_INTEGRATION_ARCHITECTURE.md#L198-L210)). The broader Milestone 3 roadmap places frontend/dashboard, smart allocation, test/release review and PR afterward ([`docs/UCSC_MILESTONE_03_INTEGRATION_ARCHITECTURE.md:199–211`](UCSC_MILESTONE_03_INTEGRATION_ARCHITECTURE.md#L199-L211)).

1. Implement the six approved architectural directions. Keep the `finalized` remediation separate; the deployment/release owner must inspect production schema before any future production deployment.
2. Resolve the application/data contracts required by those decisions: allocation origin/support and treatment of legacy unknown rows; explicit term/offering/category/occurrence mapping; roster confirmation lifecycle; published-change history. Any additional schema must be reviewed and migrated only in its own approved step.
3. **Phase 6.2:** implement injected-PDO `TimetableSync` and a separate write repository, leaving `WorkloadRepository` read-only and `WorkloadCalculator`/verified formulas unchanged. Require exact term/revision, draft-state checks, same-term relationships, idempotent keys, explicit provenance, audit, and caller-owned transaction/rollback. Never delete or overwrite unknown/manual/imported allocations.
4. **Phase 6.3:** add coordinator mapping/review UI behind approved existing-role permissions. Keep unmapped operational workflows intact.
5. **Phase 6.4:** connect manual and automatic staffing, requirement edits/deletes and term changes one path at a time. Preserve transaction atomicity; account for existing coordinator non-transactional flows and semester/year scope defect only with scoped approval.
6. **Phases 6.5–6.6:** provide dry-run reconciliation, synthetic disposable tests, history/rollback checks and an activation review. Then continue the accepted later milestones. Operational weekly hours, capacity, conflicts and availability remain independent of UCSC semester workload.

## Final decision table

| Decision | Recommended approach | Risk | Approval required | Implementation dependency |
|---|---|---|---|---|
| `timetable_requirements.finalized` discrepancy | Reconcile via a separately reviewed additive legacy-schema upgrade matching the checked-in intended `TINYINT(1) NOT NULL DEFAULT 0`; no inferred backfill. | Existing rows default to pending; actual production drift is unknown. | **Approach approved**; execution and production rollout separately gated. | Resolve and rehearse before relying on existing coordinator finalize/auto-fill workflows in the target environment. |
| Allocation provenance/ownership | Add explicit origin plus source-support history; classify old rows as unknown; preserve `manual_retained`; do not overload `source_ref`. | Additional schema/service complexity; unknown rows cannot be automatically reconciled. | **Approved**; implementation must preserve unknown rows. | Required before any automated allocation reconciliation. |
| Mapping permissions | Server-side capability allow-list using existing roles; separate operational edit from academic mapping; audit actions. | Unauthorized mapping can assign academic workload incorrectly. | **Approved**; coordinator write/sync and chief review/roster confirmation mappings recorded below. | Implement capability mapping before coordinator UI. |
| Occurrence grouping/identity | Coordinator explicitly reuses or creates stable opaque occurrence keys; never infer from schedule fields; exact term/offering/category. | Incorrect grouping can under/over-attribute workload; schema lacks human-readable occurrence entity. | **Approved**; explicit stable keys required. | Required for mapping UI and every mapping write. |
| Instructor roster confirmation | Keep timetable-added participants pending; require chief coordinator confirmation; incomplete coverage remains explicit. | Pending data may be mistaken for confirmed workload if service/UI gates are weak. | **Approved**; no automatic confirmation. | Confirmation UI and publication completeness guard precede publication. |
| Post-publication change management | Preserve published snapshot; allow operational divergence; corrections use a successor draft and durable mapping history. Never mutate published allocations. | Current link cascade risks provenance loss without lifecycle handling. | **Approved**; no published revision mutation. | Lifecycle hooks must preserve history before any delete or edit. |

## Project owner approval status

**APPROVED by the project owner on 2026-12-13 for application integration:** the six architectural approaches above and the five application policies covering role permissions, occurrence identity/grouping, roster confirmation, publication requirements, and post-publication protection. Implementation must retain existing role identifiers, use narrowly scoped capabilities, preserve operational editing as a separate workflow, keep instructors limited to their own published workload, keep pending roster coverage explicit, require explicit stable occurrence keys, prevent publication of incomplete academic coverage, and preserve published revisions through successor revisions. No automatic synchronization or publication is authorized by this approval.

The approved application capability mapping is recorded in the same role inventory below. It uses existing application role identifiers only. This policy approval does not authorize database migration execution, production database access, or production activation. The separate `timetable_requirements.finalized` correction remains a legacy-schema remediation and must not be bypassed by application changes.

The source role inventory is [`config/config.php:61–67`](../config/config.php#L61-L67), role descriptions are in [`database/smart_instructor_system.sql:544–552`](../database/smart_instructor_system.sql#L544-L552), and existing application action permissions are centralized in [`includes/role_check.php:42–56`](../includes/role_check.php#L42-L56). The approved existing-role mapping is:

| Capability | Approved existing role | Application boundary |
|---|---|---|
| Academic mapping | Instructor Coordinator (`ROLE_COORDINATOR`) | **APPROVED:** operational instructor assignment experience is the nearest existing workflow; academic mapping remains separately authorized from timetable editing. |
| Mapping review | Chief Instructor Coordinator (`ROLE_CHIEF_COORDINATOR`) | **APPROVED:** review capability is separate from the coordinator's mapping write capability. |
| Instructor roster confirmation | Chief Instructor Coordinator (`ROLE_CHIEF_COORDINATOR`) | **APPROVED:** confirmation remains an explicit action and is never inferred from staffing. |
| Synchronization authorization | Instructor Coordinator (`ROLE_COORDINATOR`) with a distinct `ucsc_sync_execute` capability | **APPROVED:** synchronization is a separately checked capability and only follows an explicit authorized mapping action; automatic synchronization remains disabled. |
| Own published workload | Instructor (`ROLE_INSTRUCTOR`) | **APPROVED:** derive identity from the authenticated instructor profile; never accept an instructor ID from the request. |
| Workload distribution read | Chief Instructor Coordinator and Director (`ROLE_CHIEF_COORDINATOR`, `ROLE_DIRECTOR`) | **APPROVED:** read-only role mapping; no publication or edit authority follows from viewing. |

**Implementation status:** The project owner has approved these role/capability assignments and the five application policies. The application must still enforce server-side action checks and CSRF on writes. The current Phase 6.3 instructor view is read-only; coordinator mapping and synchronization remain inactive until the separate timetable lifecycle integration is implemented and validated. Production schema and migration approval remain separate release gates.
