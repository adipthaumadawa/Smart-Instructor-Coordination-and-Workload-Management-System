# UCSC Milestone 6.1.1 — Schema Evidence and Allocation Provenance

## 1. Executive summary

**Phase 6.2 readiness: BLOCKED.** Repository and structure-only evidence now establishes considerably more of the operational timetable shape than the checked-in SQL export does. It still does not establish the current disposable database's complete runtime definitions, and it is not evidence of the current production schema. No database connection was made in this investigation. No records, credentials, or database backups containing rows were read.

The allocation ownership investigation found no production application code that creates, updates, deletes, or synchronizes `ucsc_activity_allocations` or `ucsc_timetable_links`. The PHP repository only reads these records. Current database fields `manual_retained` and `source_ref` cannot establish whether a row was manually entered, imported, or generated from timetable staffing. In particular, `manual_retained=0` must not be treated as schedule ownership. Automatic cleanup is unsafe until durable provenance is approved and implemented.

The local structure-only artifact shows that `timetables.requirement_id` is indexed and has an `ON DELETE SET NULL` FK, and that `student_year` exists in its `timetable_requirements`. The same artifact lacks `timetable_requirements.finalized`, although current coordinator PHP reads and writes it. It contains no UCSC academic tables. These are facts about the inspected artifact only; they do not prove current disposable or production definitions.

No implementation, migration, write, permission change, or source edit was made. The only deliverable is this report.

## 2. Scope and evidence method

Verified the current branch `feature/ucsc-workload-integration`; the working tree already contained untracked migration, calculator, integration, test, and report files. They were preserved and not modified.

Inspected relevant sections of:

- `database/smart_instructor_system.sql`
- `database/ucsc_workload_migration.sql`
- `includes/ucsc/WorkloadCalculator.php`
- `includes/ucsc/WorkloadRepository.php`
- `includes/ucsc/WorkloadService.php`
- `non_academic/timetable_records.php`
- `coordinator/timetable_requirements.php`
- `includes/functions.php`
- `scripts/ucsc_database_test.py`, `scripts/ucsc_mariadb_repository_test.php`
- `tests/ucsc_workload_calculator_test.php`, `tests/ucsc_workload_integration_test.php`, `tests/ucsc_mariadb_runner_test.php`
- Accepted Milestone 3, 4.1, 4.2, 4.3.3, 4.3.6, 5.1, 5.2, 6 and 6.1 reports.
- The structure-only SQL artifact at `~/DatabaseBackups/smart_instructor_system_structure_only.sql`; only DDL and metadata statements were inspected, not data records.

No SQL was executed. No database endpoint, including the production/working schema, was contacted. The restricted account password was not available through a secure interactive terminal in this execution context; it was not requested in chat, read from configuration, or placed in a command. Thus no new disposable runtime metadata was collected. Prior operator-reported runtime results are separately identified below.

Classification labels:

- **VERIFIED** — directly present in a named checked-in file or inspected structure-only artifact.
- **PARTIALLY VERIFIED** — limited approved evidence exists, but does not establish the complete/current definition or behavior.
- **UNVERIFIED** — evidence is absent or was not obtained; no runtime claim is made.
- **PROPOSED** — technical design recommendation, not implemented policy.
- **REQUIRES APPROVAL** — requires project owner or UCSC decision.

## 3. Database evidence inventory

| Evidence source | What it establishes | What it does not establish |
|---|---|---|
| **VERIFIED — checked-in baseline export**, `database/smart_instructor_system.sql` | Baseline table DDL, indexes and FKs as represented by the repository export. | Current local, disposable, staging, or production schema; differences introduced after export. |
| **VERIFIED — local structure-only artifact**, `~/DatabaseBackups/smart_instructor_system_structure_only.sql` | DDL/metadata included in that artifact, including operational timetable columns, keys, indexes, engines and collations. | Whether it was captured from the current live instance, whether it is current, or any later schema changes. No data rows were read. |
| **PARTIALLY VERIFIED — prior disposable runtime report**, `docs/UCSC_MILESTONE_04_03_DATABASE_TESTING.md` | Operator-reported MariaDB test results: migrated disposable schema had expected six academic tables/counts; prior synthetic constraint tests included FK, duplicate, roster, history, and requirement-delete behavior. | A complete DDL transcript for each operational and academic table, every column/index/FK expression, or any production schema. |
| **PARTIALLY VERIFIED — prior manual environment evidence**, `docs/UCSC_MILESTONE_04_03_MARIADB_COMPATIBILITY.md` | Operator-reported MariaDB 10.4.32 environment, parent key compatibility, `timetables.requirement_id` nullable INT, and `student_year` nullable TINYINT. | Complete timetable DDL, all indexes/FKs/actions, `finalized`, settings table definition, or current production shape. |
| **UNVERIFIED — current disposable metadata** | Not collected in this phase. | Current `SHOW CREATE TABLE`, `SHOW INDEX`, trigger inventory, and complete academic/operational metadata from `ucsc_workload_disposable_42`. |
| **UNVERIFIED — actual live production schema** | Not inspected; access was prohibited. | All runtime production structure and data. The disposable schema is never evidence of production structure. |

The structure-only artifact has `timetables`, `timetable_requirements`, `timetable_slots`, and `timetable_settings`, but no `ucsc_*` objects. This is consistent with a pre-academic-migration baseline. It is not the disposable database's post-migration schema.

## 4. Operational schema verification results

### 4.1 Checked-in export versus structure-only artifact

| Table/property | Checked-in export | Structure-only artifact | Finding |
|---|---|---|---|
| `timetables` | **VERIFIED:** signed `INT(11)` PK; subject/course/day/time/room; semester text; `academic_year INT(11)`. No `requirement_id` column in the export. | **VERIFIED:** same fields plus nullable `requirement_id INT(11) DEFAULT NULL`; InnoDB, `utf8mb4_unicode_ci`; PK and non-unique index `timetables_requirement_fk`; FK to requirements with `ON DELETE SET NULL`. | **VERIFIED artifact difference:** backlink/index/FK are absent from checked-in SQL. Current runtime still **UNVERIFIED**. Artifact DDL: lines 393–410, indexes 673–676, FK 980–981. |
| `timetable_requirements` | **VERIFIED:** signed `INT(11)` ID, subject/time/location, stream, required instructor count, semester/year, status, creator/time; stream and creator indexes/FKs. Does not include `student_year` in base CREATE; later ALTER adds `finalized`. | **VERIFIED:** includes nullable `student_year TINYINT(1) DEFAULT NULL`; InnoDB, `utf8mb4_unicode_ci`; PK, stream/creator indexes and SET NULL FKs. **No `finalized` column is present in the captured CREATE/ALTER definitions.** | **VERIFIED artifact difference:** `student_year` exists; `finalized` is not represented. `finalized` is nevertheless required by application code and checked-in export ALTER. Current disposable/live status **UNVERIFIED**. Artifact lines 412–430, indexes 680–683, FKs 986–988. |
| `timetable_slots` | **VERIFIED:** signed `INT(11)` ID/instructor/nullable requirement; time, copied subject/location/semester/year, auto flag and assigning actor. PK; separate indexes. Instructor and requirement FKs CASCADE; actor SET NULL. | **VERIFIED:** same DDL, InnoDB, `utf8mb4_unicode_ci`; same PK/indexes/FK actions. No unique constraint on `(requirement_id, instructor_id)` appears in artifact. | No difference found between the two files for represented DDL. Current runtime **UNVERIFIED**. Artifact lines 446–464, indexes 694–699, FKs 993–996. |
| `timetable_settings` | **VERIFIED:** `id INT PRIMARY KEY`, nullable `active_semester VARCHAR(20)`; engine/collation not declared; seed singleton `id=1`. | **VERIFIED:** `id INT(11) NOT NULL`, `active_semester VARCHAR(20) DEFAULT NULL`, InnoDB, `utf8mb4_general_ci`; PK on `id`. | **VERIFIED artifact detail:** inherited table collation is `utf8mb4_general_ci`, unlike the other timetable tables. Current runtime and actual row/uniqueness semantics **UNVERIFIED**. Artifact lines 432–440, index 688–690. |

All four tables are declared InnoDB in the structure-only artifact. No `CREATE TRIGGER` statement was found in that artifact. This does not prove no triggers exist in a later runtime schema.

### 4.2 Keys, constraints and deletion behavior in the artifact

- **VERIFIED:** `timetables.requirement_id` is a nullable indexed FK to `timetable_requirements.id`, with `ON DELETE SET NULL`. It is not unique in the captured artifact.
- **VERIFIED:** deleting a `timetable_requirements` row cascades to related `timetable_slots`; this removes operational instructor assignments for that requirement.
- **VERIFIED:** requirement `academic_stream_id` and `created_by` FKs use `ON DELETE SET NULL`.
- **VERIFIED:** deleting an instructor cascades to its timetable slot rows in the artifact.
- **VERIFIED:** the artifact contains no unique `(requirement_id,instructor_id)` key for slots; application queries are the only duplicate guard visible in inspected schema/source.
- **UNVERIFIED:** whether the current disposable runtime has added unique indexes, changed FK actions, triggers, or a `finalized` column.

### 4.3 Academic schema status

**VERIFIED — checked-in definitions:**

- `ucsc_workload_terms`: unsigned BIGINT identity; period/revision uniqueness; predecessor relationship; formula version/status; generated current-publication marker and conditional unique key. [`database/ucsc_workload_migration.sql:58–93`](../database/ucsc_workload_migration.sql#L58-L93)
- `ucsc_term_roster`: `(term_id,instructor_id)` primary key; confirmed/pending coverage; actor/time fields and instructor/user/term FKs. [#L126–142](../database/ucsc_workload_migration.sql#L126-L142)
- `ucsc_activity_allocations`: occurrence/instructor identity, mode/fraction/literal, `manual_retained`, `source_ref`, unique allocation tuple and same-term composite offering/roster FKs. [#L144–180](../database/ucsc_workload_migration.sql#L144-L180)
- `ucsc_timetable_links`: `requirement_id` PK/FK, offering/category/occurrence, actor/time; requirement FK cascades link deletion, offering/actor FK actions as defined. [#L182–199](../database/ucsc_workload_migration.sql#L182-L199)

**PARTIALLY VERIFIED — disposable runtime:** Milestone 4.3.6 operator-reported test results establish successful migration and 6 academic tables, 59 columns, 28 indexes, 14 FKs, 12 CHECK constraints, and synthetic constraint tests on `ucsc_workload_disposable_42`. The report documents link-only behavior on requirement deletion and allocation retention. It does not include all `SHOW CREATE TABLE` definitions or per-column/index metadata. No current runtime query was made in this phase.

**UNVERIFIED — live production:** no academic or timetable production structure was accessed or inferred.

The structure-only artifact contains no academic tables. It cannot establish their runtime definitions. Trigger presence in the disposable DB is also unverified.

## 5. Allocation creation and modification inventory

### Application code

| Operation | Inspected implementation | Result |
|---|---|---|
| Create academic allocation | Searched all non-vendor application PHP for `INSERT INTO ucsc_activity_allocations`. | **VERIFIED:** no application/runtime feature creates allocations. Existing allocation inserts are confined to synthetic tests/scripts. |
| Update academic allocation | Searched for `UPDATE ucsc_activity_allocations`. | **VERIFIED:** no application update path found. |
| Delete academic allocation | Searched for `DELETE FROM ucsc_activity_allocations`. | **VERIFIED:** no application delete path found. |
| Create/update/delete timetable link | Searched application PHP for writes to `ucsc_timetable_links`. | **VERIFIED:** no application mapping or synchronization feature found. The read-only repository only selects links. |
| Read allocation | `UcscWorkloadRepository::listInstructorAllocations()` selects lecture fields, `manual_retained`, and `source_ref`, then returns these fields. [`includes/ucsc/WorkloadRepository.php:134–164`](../includes/ucsc/WorkloadRepository.php#L134-L164) | **VERIFIED:** values are exposed to service consumers; repository has no write API. |
| Calculate allocation | `UcscWorkloadCalculator::calculateAllocation()` uses category, lecture mode/fraction/literal and offering inputs; `summarize()` deduplicates allocation identity. [`includes/ucsc/WorkloadCalculator.php:22–98,100–145`](../includes/ucsc/WorkloadCalculator.php#L22-L145) | **VERIFIED:** calculator does not inspect `manual_retained` or `source_ref` and does not persist. |
| Orchestrate academic workload | `UcscWorkloadService` calls repository reads and calculator within snapshot boundaries. [`includes/ucsc/WorkloadService.php:17–83`](../includes/ucsc/WorkloadService.php#L17-L83) | **VERIFIED:** service is read-only; no timetable reconciliation. |

### Test and migration code

- **VERIFIED:** `scripts/ucsc_database_test.py` inserts synthetic academic allocation/link rows for constraint tests and wraps ordinary fixtures in transactions with rollback; a publication race is separately tested. It is a test runner, not an application allocation source. Relevant test definitions are around lines 309–333 and 339–417.
- **VERIFIED:** `scripts/ucsc_mariadb_repository_test.php` inserts synthetic allocations with `manual_retained=0` and `source_ref=NULL` only in its rollback-only fixture, and synthetic links; it does not define ownership policy. Lines 116–166 and 192–245.
- **VERIFIED:** `tests/ucsc_workload_integration_test.php` has SQLite synthetic rows, including `manual_retained=0`, `source_ref=NULL`, and a link; these are fixtures, not production behavior (lines 159–166).
- **VERIFIED:** `database/ucsc_workload_migration.sql` defines the columns and constraints only; it inserts no academic records.

No actual allocation histories are present in the checked-in fixtures that could establish how future or prior real allocations originated. No tracked application importer was found among the inspected `scripts/` files.

## 6. Allocation provenance analysis

### Existing fields and behavior

- **VERIFIED:** `manual_retained` is a non-null one-bit flag defaulting to `0`, checked to be 0 or 1. No application branch reads or writes it except repository selection/normalization; no user-facing action sets it. [`migration:154,168`](../database/ucsc_workload_migration.sql#L154-L168), [`repository:141–160`](../includes/ucsc/WorkloadRepository.php#L141-L160).
- **VERIFIED:** `source_ref` is a nullable ASCII/binary-collated `VARCHAR(64)`. There is no FK or validation convention in SQL/application code. The accepted Milestone 3 proposal describes it as a spreadsheet source sheet/row/position, not a timetable origin (`docs/UCSC_MILESTONE_03_INTEGRATION_ARCHITECTURE.md:38`). That proposal is not implemented usage.
- **VERIFIED:** the workload events table has generic `entity_type`, nullable `entity_id`, action, reason, before/after JSON and actor/time, but no FK to allocation and no application event-writing service for allocation lifecycle. [`migration:201–220`](../database/ucsc_workload_migration.sql#L201-L220).
- **VERIFIED:** the event table and tests demonstrate audit payload constraints, not complete provenance behavior. Tests insert synthetic events; no allocation ownership is reconstructed from them.
- **CONCLUSION — VERIFIED from code/schema:** manual, imported, timetable-derived and protected allocation origin cannot currently be reliably distinguished. `manual_retained=0` means only that the flag is unset; it does not establish ownership. `source_ref` has no consistent populated values or source-type contract in application code. Link presence records a requirement-to-occurrence association, not who created the allocation row or whether it is safe to delete.

### Provenance design options

| Approach | Advantages | Disadvantages and schema/application work | Duplicate/history/recovery considerations | Assessment |
|---|---|---|---|---|
| **A. Explicit allocation-origin field** | Small, queryable distinction such as `manual`, `imported`, `timetable`, `legacy_unknown`; sync can limit automatic reconciliation to known timetable-origin rows. Preserves `manual_retained` as a separate explicit protection flag. | Requires additive column, validation/enum/check and updates to every create path. Existing rows cannot be truthfully backfilled; must remain `legacy_unknown`. Does not record all requirement supports by itself. | Keep existing unique allocation tuple. Do not delete unknown/manual/imported rows. For timetable-owned rows, inspect remaining same-occurrence links before removal. Rollback can disable sync without losing the origin value. | **PROPOSED minimal origin primitive**, but insufficient to model multi-requirement support and history alone. |
| **B. Structured `source_ref` convention** | Avoids a new column; a versioned opaque string can encode `timetable-occurrence:<stable-id>` or import coordinates. | Conflicts with accepted source-ref intent for workbook provenance; one string cannot represent multiple requirement supports or manual+schedule evidence. Length 64, syntax, casing, and old NULL values need strict convention/versioning. Text references are not FK-protected and can become stale. | Unique allocation tuple still prevents duplicate credit, but reference collision/parse errors can misclassify ownership and cause accidental deletion. Existing rows remain unknown. Recovery depends on parser versions and preserved mappings. | **Not recommended as the sole ownership source.** May remain a locator only with a separately approved typed scheme. |
| **C. Separate allocation-provenance/support table** | Models many support sources per one allocation (multiple requirement rows can support one occurrence), type/identity/actor/time per edge, and independent manual/import references. Can record support end/removal without overwriting the allocation. | Adds a table, FKs/indexes, a migration and transactional repository/service logic; requires lifecycle rules, retention policy and compatibility handling. Avoid cascading away provenance needed for history; potentially add active/ended state or immutable support events. | Unique `(allocation_id, source_type, source_key)` (or equivalent) prevents duplicate support edges while allowing multiple requirements. Existing allocations get no invented provenance and remain unknown. Recovery can restore support edges/audit without recalculating historical hours. | **PROPOSED strongest source-support model**, especially for shared occurrences, at higher implementation cost. |
| **D. Event-based ownership/reconciliation history only** | Append-only events provide actor, before/after context and chronological audit; existing event table can hold JSON. | Does not efficiently or safely describe current ownership unless every write is atomic, complete, ordered, versioned, and replayed. Current event table has no allocation FK and no implemented writer. Missing events or malformed/incomplete JSON make reconstruction ambiguous. | Replay/repair is complex; deleting an allocation can leave event IDs without a row. Events are valuable for audit but do not replace an explicit current ownership record. | **Not recommended as sole ownership control.** Use audit events to complement explicit provenance. |

### Recommendation

**PROPOSED:** combine an explicit allocation origin (`manual`, `imported`, `timetable`, `legacy_unknown`) with a small provenance/support relation for schedule-derived allocations, while retaining `manual_retained` unchanged as an explicit “protect from automatic timetable modification” override. Keep workbook coordinates in the already intended `source_ref` channel only if its exact convention is approved. Keep audit events append-only and transactional.

For old rows, use `legacy_unknown`; do not infer origin from `manual_retained`, `source_ref IS NULL`, or current links. A manual/imported row that matches a mapped occurrence remains manual/imported and is never replaced or removed by sync. A timetable-origin allocation can be reconciled only when it has durable provenance, is in a draft term, `manual_retained=0`, and no remaining support source requires it. An unknown row always requires review. This recommendation requires schema/application approval and is not implemented.

## 7. Timetable synchronization scenario analysis

The contract is one requirement link to exact `(term revision, offering, category, occurrence_key)`. Multiple requirements may share the same occurrence. Instructor allocation identity is unique per `(offering,category,occurrence_key,instructor)`. Rules below are safe technical proposals; they do not determine UCSC academic policy.

| Scenario | Safe expected behavior | Status / approval |
|---|---|---|
| 1. Multiple weekly requirements are one academic occurrence | Explicitly map each requirement to the same offering/category/key. Build the union of instructors across linked requirements and allocate one row per distinct instructor. Do not count slot rows/weekly meetings as separate activities. | **PROPOSED**; grouping convention **REQUIRES APPROVAL**. |
| 2. Different instructors staff different weekly meetings | Include each distinct instructor once for the shared occurrence; each legitimate non-lecture allocation receives full formula credit. For lecture credit use the explicitly reviewed Full/Fraction/Literal mode per instructor; never derive fractions from slot count or divide automatically. | Full non-lecture credit **VERIFIED** by accepted workbook rule; lecture mode per participant **REQUIRES APPROVAL** when mappings do not define contribution. |
| 3. Instructor removed from one requirement but remains on another linked requirement | Recompute distinct support across all remaining requirements. Keep the allocation while any confirmed active timetable support remains. If origin/support is unknown, preserve and request review. | Set-union approach **PROPOSED**; deletion requires approved provenance. |
| 4. Requirement is edited | Day/time/room-only changes do not change academic identity. A change to offering/category/occurrence/period reconciles old and new draft tuples in one transaction. Capture the old tuple before update. Published rows are never rewritten. | **PROPOSED**; operational year mismatch handling **REQUIRES APPROVAL**. |
| 5. Requirement is deleted before publication | Capture mapping and instructor set before cascades. After deletion, reconcile only known timetable-owned, non-retained allocations with no remaining support. Keep imported/manual/unknown rows. The link and slots cascade as defined by verified artifacts, but academic allocations remain. | FK actions **VERIFIED** in structure artifact and migration; safe cleanup **PROPOSED**, provenance prerequisite. |
| 6. Requirement is deleted after academic publication | Proposed safe default: preserve published term/allocations. Operational delete policy must be chosen separately: allow and record divergence, or block pending a successor draft. Never delete/recalculate published academic data. | Published immutability is an **accepted architectural constraint**, but no application writer currently enforces it; operational choice **REQUIRES APPROVAL**. |
| 7. Manual allocation exists for a mapped activity | Preserve its calculator inputs, mode and ownership. A link is association evidence only; do not convert the row into timetable-owned or overwrite it. Set/retain the explicit protection flag only through authorized manual action. | **PROPOSED**; provenance field/table approval needed. |
| 8. Instructor is added to/removed from a timetable slot | For a mapped draft, reconcile the distinct instructor set transactionally. Add pending roster membership only through an approved roster path; do not auto-confirm. Remove schedule-origin allocation only when no supporting requirement remains and origin is known. | **PROPOSED**; roster confirmation rights **REQUIRES APPROVAL**. |
| 9. Requirement has no academic mapping | Continue existing operational scheduling only. No course, activity, semester, or workload record is inferred from title/stream/time. | **PROPOSED** safe behavior consistent with accepted architecture; there is no sync implementation yet. |
| 10. Academic allocation has no timetable provenance | Leave it unchanged. It may be manual, imported, legacy, or not yet linked. Do not auto-link or delete. Offer a review queue only after an authorized workflow is designed. | **VERIFIED** current origin is indeterminate; preservation **PROPOSED**. |

## 8. Transaction and rollback requirements

### Existing source-code transaction boundaries

| Flow | Source behavior | Status |
|---|---|---|
| Non-Academic Staff add | Begins a transaction before creating the requirement and timetable master row; commits after both. [`non_academic/timetable_records.php:297–338`](../non_academic/timetable_records.php#L297-L338) | **VERIFIED source behavior** |
| Non-Academic Staff edit | Begins/commits a transaction around requirement/master update. Its current update does not visibly refresh copied `timetable_slots` values. [`non_academic/timetable_records.php:426–465`](../non_academic/timetable_records.php#L426-L465) | **VERIFIED source behavior** |
| Non-Academic Staff delete | Begins/commits transaction around master and linked requirement delete. Requirement deletion cascades to slots and academic link (per structure/migration DDL). [`non_academic/timetable_records.php:360–394`](../non_academic/timetable_records.php#L360-L394) | **VERIFIED source and artifact behavior** |
| Active semester switch | Begins transaction; locks `timetable_settings` row; if confirmed, deletes timetables by semester text (without academic-year predicate), linked requirements, then updates setting. [`non_academic/timetable_records.php:64–110`](../non_academic/timetable_records.php#L64-L110) | **VERIFIED source behavior**; unsafe as term-sync identity without scoped decision |
| Coordinator manual assign/remove | Inserts/deletes slots and refreshes status; no enclosing transaction visible in those action blocks. [`coordinator/timetable_requirements.php:120–231`](../coordinator/timetable_requirements.php#L120-L231) | **VERIFIED source behavior** |
| Coordinator auto-assign | `autoAssignTimetableRequirement()` inserts multiple slots and refreshes status; helper contains no transaction. [`includes/functions.php:832–880`](../includes/functions.php#L832-L880) | **VERIFIED source behavior** |
| Finalize/reopen/delete requirement | Status writes and requirement deletion have no surrounding transaction visible in coordinator action. [`coordinator/timetable_requirements.php:258–315`](../coordinator/timetable_requirements.php#L258-L315) | **VERIFIED source behavior** |

The coordinator route calls `csrf_verify()` for POST actions and role-checks Instructor Coordinator (`coordinator/timetable_requirements.php:29–35,116–118`). The non-academic route role-checks Non-Academic Staff (`non_academic/timetable_records.php:10–16`); no CSRF verification call was found in the inspected file. This is a source review observation, not a broader middleware conclusion.

### Future transaction requirements

- **PROPOSED:** use the same injected PDO and one transaction for each mapped operation touching operational slots/requirements, academic links/roster/allocations, status and audit. Do not open nested transactions or let a helper commit caller-owned work.
- Lock selected draft term first, then affected requirements in numeric order, then links/allocations/provenance in stable key order. Re-read slots and mapping after locks. Unique allocation key and requirement link PK are final duplicate guards; current operational duplicate checks are not backed by a unique requirement/instructor key in the artifacts.
- Capture old mapping before FK cascades. If any write, audit event, or reconciliation fails, rollback the complete operation. Do not run a second cleanup transaction that can leave only one side committed.
- Never call the read-only `withConsistentReadSnapshot()` as a substitute for write transaction ownership. Define whether route or sync service owns the write transaction and enforce the same ownership contract consistently.
- Published and superseded rows are immutable. A scheduling edit that conflicts with them must not change the published academic record. Its operational allow/block and divergence workflow requires approval.
- Rollback after release means disable sync and preserve all academic data. Dropping/recreating academic tables is not normal rollback.

## 9. Security and permission requirements

- **VERIFIED:** the existing coordinator route has role and CSRF checks; the existing non-academic timetable route has a role check. The `ucsc_test` account is disposable-only by prior evidence; no privilege change or connection was attempted here.
- **PROPOSED:** server-side authorization for mapping, occurrence creation, roster confirmation, allocation retention and any academic edit; CSRF protection for every state-changing route; prepared statements and exact term/revision ownership checks.
- Actor IDs must come from the authenticated session, never posted fields. Instructor summaries remain self-scoped; peer rosters/allocations and raw source data must not leak.
- Permission to map, confirm roster coverage, mark academic completeness, or publish is **REQUIRES APPROVAL**. Milestone 3 describes proposed application roles, not UCSC institutional policy. No new role is proposed here.
- Do not collect or log full SQL payloads, credentials, workbook rows or personal instructor details. Schema evidence shared for review should be structural only and sanitized.

## 10. Outstanding decisions and blockers

### Technical evidence blockers

1. **UNVERIFIED:** current `ucsc_workload_disposable_42` definitions for four operational and four academic tables, including engine, exact column/default/collation metadata, generated expressions, full index order, all FK actions, CHECK definitions and triggers. Obtain a sanitized metadata export from the restricted account through a secure local interactive prompt. Do not use the working/production database or root.
2. **UNVERIFIED:** whether `finalized` exists in the current disposable runtime. It is absent from the inspected structure-only artifact but referenced throughout coordinator PHP and present as a later ALTER in checked-in SQL.
3. **UNVERIFIED:** whether the local structure-only artifact's nullable `timetables.requirement_id` SET NULL FK and other timetable structures still match the disposable target. The prior runtime tests did not publish complete DDL in their accepted report.
4. **PARTIALLY VERIFIED:** actual disposable schema passed prior count/constraint/runtime tests, but these are operator-reported results rather than newly collected metadata in this milestone. Production remains wholly uninspected.

### Design/policy blockers

1. **REQUIRES APPROVAL:** allocation origin and support representation. Recommended: explicit origin with `legacy_unknown` for existing rows, provenance/support records for multiple timetable requirements, `manual_retained` unchanged, event log as audit complement.
2. **REQUIRES APPROVAL:** who may map requirements, create occurrence keys, confirm roster membership and mark course coverage complete.
3. **REQUIRES APPROVAL:** published-term operational edit policy (block, allow with divergence event, or successor-draft review).
4. **REQUIRES APPROVAL:** occurrence grouping convention and treatment of a requirement representing multiple academic categories.
5. **REQUIRES APPROVAL:** whether any permanent instructor replacement transfers academic attribution. Temporary leave/urgent cover remains operational-only without an approved rule.
6. **REQUIRES REVIEW:** existing timetable/requirement year mismatch and the active-semester delete scope. Do not expand sync into an unreviewed legacy data correction.

## 11. Phase 6.2 readiness

**Phase 6.2 cannot safely begin with write synchronization yet.** The checked-in academic DDL supports requirement-to-occurrence links and duplicate instructor allocations; the structure-only artifact supplies useful operational FK/index detail. But the current disposable runtime table definitions have not been independently collected in this phase, the `finalized` discrepancy is unresolved, and allocation origin is not represented in current data. Implementing cleanup or replacement now could delete valid manual/imported academic credit.

Safe next prerequisites are: obtain the disposable-only sanitized metadata using the already restricted account (no additional privileges), reconcile the `finalized` and structure-backup differences, approve an allocation-origin/support model, and decide the minimum role/publication/occurrence policies. Until those are satisfied, keep all synchronization disabled and preserve uncertain allocations. No database access, SQL execution, writes, schema changes, PHP changes, or synchronization implementation occurred in Milestone 6.1.1.
