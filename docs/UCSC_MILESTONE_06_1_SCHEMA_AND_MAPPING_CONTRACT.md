# UCSC Milestone 6.1 — Runtime Schema Verification and Mapping Contract

## Status and evidence boundary

Phase 6.1 is complete as a **static contract and evidence review**. It is **not a complete live timetable schema verification**: no database connection or SQL was used in this phase, and approved prior reports do not include sanitized runtime definitions for every timetable table, index, and FK. The precise missing evidence and the Phase 6.2 blocker are listed below. No application/database/schema/formula changes were made.

Evidence classifications in this report:

- **Checked-in verified**: directly present in the referenced repository SQL or PHP source.
- **Runtime evidence verified**: stated as manually/runtime verified in accepted Milestone 4 reports; not re-queried here.
- **Unverified**: not established by checked-in files or approved runtime evidence. No assumption is elevated to a deployed-schema fact.
- **Proposed contract**: design rule for future work, not an existing application or UCSC policy.

## 1. Timetable table structures

### Checked-in export

| Table | Checked-in columns and relationships | Keys/indexes in export | Classification |
|---|---|---|---|
| `timetables` | `id INT(11)`, `subject_name VARCHAR(100)`, `course VARCHAR(10)`, `day_name VARCHAR(20)`, `start_time`/`end_time TIME`, `room VARCHAR(50)`, `semester VARCHAR(20)`, `academic_year INT(11)`. | `PRIMARY KEY(id)` only. No `requirement_id` column or FK in this table in the export. | Checked-in verified: [`database/smart_instructor_system.sql`](../database/smart_instructor_system.sql#L246-L256), [#L460-L464](../database/smart_instructor_system.sql#L460-L464). |
| `timetable_requirements` | `id INT(11)`, weekday enum, `TIME` start/end, `subject VARCHAR(150)`, nullable location, nullable `academic_stream_id INT(11)`, `required_instructors INT(11) DEFAULT 1`, textual semester/year, status enum, nullable creator, timestamp. A later ALTER adds `finalized TINYINT(1) NOT NULL DEFAULT 0`. | PK `id`; indexes on `academic_stream_id` and `created_by`; both FKs have `ON DELETE SET NULL`. | Checked-in verified: [#L258-L272](../database/smart_instructor_system.sql#L258-L272), [#L468-L471](../database/smart_instructor_system.sql#L468-L471), [#L669-L673](../database/smart_instructor_system.sql#L669-L673), [#L721-L728](../database/smart_instructor_system.sql#L721-L728). |
| `timetable_slots` | `id INT(11)`, required instructor, nullable `requirement_id INT(11)`, weekday, `TIME` start/end, copied subject/location/textual semester/year, `auto_assigned`, nullable assigning user, timestamp. | PK `id`; separate indexes for instructor, requirement and assigning user. Instructor and requirement FKs cascade on delete; assigning-user FK sets NULL. No exported unique requirement/instructor constraint. | Checked-in verified: [#L274-L288](../database/smart_instructor_system.sql#L274-L288), [#L474-L480](../database/smart_instructor_system.sql#L474-L480), [#L676-L681](../database/smart_instructor_system.sql#L676-L681). |
| `timetable_settings` | Added later with `id INT PRIMARY KEY` and nullable `active_semester VARCHAR(20)`. Export does not explicitly select engine or charset/collation. | Singleton row `id=1` is inserted with `INSERT IGNORE`; no further index or FK. | Checked-in verified: [#L725-L731](../database/smart_instructor_system.sql#L725-L731). |

### Approved runtime evidence already on record

The Milestone 4.3.3 report records MariaDB 10.4.32 on XAMPP/LAMPP and manually verified `timetable_requirements.id` as a signed `INT(11) NOT NULL` primary key, InnoDB, `utf8mb4_unicode_ci`. It also records `timetables.requirement_id` as nullable `INT(11) DEFAULT NULL` and `timetable_requirements.student_year` as nullable `TINYINT(1) DEFAULT NULL`; both are present at runtime and absent from the checked-in export. Milestone 4.3.6 records successful pre/post migration verification (33 tables, 53 FKs, six academic tables) on the disposable schema and preservation of the legacy objects. Sources: [`docs/UCSC_MILESTONE_04_03_MARIADB_COMPATIBILITY.md`](UCSC_MILESTONE_04_03_MARIADB_COMPATIBILITY.md#L1-L22), [`docs/UCSC_MILESTONE_04_03_DATABASE_TESTING.md`](UCSC_MILESTONE_04_03_DATABASE_TESTING.md#L42-L68).

These reports do **not** provide complete sanitized runtime `SHOW CREATE TABLE` output or equivalent ordered metadata for the deployed timetable tables. Specifically, the following are unverified at runtime:

| Object/property | Existing approved evidence | Status for this phase |
|---|---|---|
| `timetables.requirement_id` | Nullable signed INT(11), default NULL. | Column type/null/default verified; whether it is indexed, unique, or FK-constrained and its delete/update actions are unverified. |
| `timetable_requirements` | Signed INT(11) PK; nullable `student_year` TINYINT(1). | PK and two columns verified; complete live columns, `finalized` definition, indexes and FK actions unverified. |
| `timetable_slots` | Checked-in table/index/FK definitions only. | Runtime columns, engine, PK, unique constraints, index order and FK delete/update behavior unverified. |
| `timetable_settings` | Checked-in definition and usage only. | Runtime existence, engine, charset/collation, singleton key and row constraint unverified. |
| `ucsc_timetable_links` | Successful M4.3.6 disposable migration and verifier reported the six-table manifest/counts; migration definition is checked in. | Runtime counts were verified in the disposable DB, but no full link table definition is reproduced in accepted runtime evidence. The exact expected DDL is checked-in and summarized below. |
| `ucsc_activity_allocations`, `ucsc_term_roster`, `ucsc_workload_terms` | Successful disposable migration/verifier and checked-in migration definitions. | Runtime manifest/count checks passed; details below describe approved checked-in DDL. No live production schema is claimed or inspected. |

No additional grant is requested or implied. The restricted `ucsc_test` account remains limited to the disposable database; its privileges must not be expanded to inspect another schema. Before write integration, obtain approved sanitized metadata from an authorized staging operator or an approved schema-only artifact. This report does not use `/tmp` artifacts or connect to any database.

The source also shows a period-field mismatch: `sync_timetable_requirement()` names its last argument `studentYear`, while add/edit callers pass `$academicYear`. Slash-separated academic-year text therefore becomes NULL for `student_year`. On requirement insert the helper writes `DEFAULT_ACADEMIC_YEAR` to `timetable_requirements.academic_year`, rather than the submitted value; on update it does not update that requirement year. The `timetables` row separately receives the submitted year. These rows can disagree. This is a code fact, not a runtime-data finding. Do not use `student_year` or either legacy year column alone to infer a UCSC term, and do not repair this legacy behavior within sync without separate review.

## 2. Academic schema contract relevant to synchronization

The checked-in migration and successful disposable validation define six academic InnoDB tables. The relevant structures are:

| Table | Verified checked-in contract | Source |
|---|---|---|
| `ucsc_workload_terms` | Unsigned BIGINT `id`; exact period `(academic_year, semester, revision)`; status and formula version; optional same-period predecessor; generated current-publication marker and unique period/current marker. | [`database/ucsc_workload_migration.sql`](../database/ucsc_workload_migration.sql#L58-L93) |
| `ucsc_course_offerings` | Unsigned BIGINT `id`, `term_id`, stable per-term `offering_key`, nullable course code and workload inputs/overrides. Term offering identity is unique; same-term composite parent key is available. | [#L95-L124](../database/ucsc_workload_migration.sql#L95-L124) |
| `ucsc_term_roster` | `(term_id, instructor_id)` primary key; signed INT instructor; `coverage` pending/confirmed; nullable confirmer/time; FK to term, instructor and user. Confirmed state requires timestamp. | [#L126-L142](../database/ucsc_workload_migration.sql#L126-L142) |
| `ucsc_activity_allocations` | Term/offering/instructor/category/occurrence identity, lecture mode/fraction/literal, `manual_retained`, optional `source_ref`. Unique `(offering_id, category, occurrence_key, instructor_id)`. Composite FKs require offering and roster membership to match the same term. | [#L144-L180](../database/ucsc_workload_migration.sql#L144-L180) |
| `ucsc_timetable_links` | Signed INT `requirement_id` is PK and FK to `timetable_requirements.id` with `ON DELETE CASCADE`; offering ID, category, occurrence key, nullable actor, timestamp. An index groups links by `(offering_id, category, occurrence_key)`. | [#L182-L199](../database/ucsc_workload_migration.sql#L182-L199) |

The academic FK to a requirement means requirement deletion removes its link. It does not delete the offering, roster, allocations or term. The timetable link has no explicit `term_id`; the associated offering determines its academic term. Service validation must therefore check the exact offering term/revision and separately verify that the operational requirement's resolved period is consistent. The DDL does not itself ensure that the requirement's textual year/semester and the offering's term agree.

## 3. Exact mapping contract

### Required mapping tuple

**Proposed contract:** a mapping is one row in `ucsc_timetable_links` connecting:

```text
timetable_requirements.id
  → exact ucsc_workload_terms (academic_year, semester, revision, id)
  → ucsc_course_offerings.id belonging to that term
  → one of the six supported activity categories
  → stable occurrence_key within that offering and category
```

The stored row has no `term_id` or `revision` column; these are resolved through `offering_id → ucsc_course_offerings.term_id → ucsc_workload_terms`. A write API must accept an explicitly selected term ID/revision and validate that the selected offering belongs to it. It must never choose a latest term or infer a revision. It must validate the timetable period independently against an approved operational-to-academic period mapping.

### Term selection

- Require an explicit exact academic year, numeric semester and revision selected from an authorized draft term. The term ID and revision are both checked; IDs alone do not authorize a mutable state.
- New links and schedule-derived allocation reconciliation may mutate only a draft revision. Published and superseded records are immutable. A published-period operational change must use a separately approved divergence/successor workflow and must not rewrite academic history.
- Existing schedule fields use textual semester values such as `Semester 1`, and year values are stored with inconsistent types/defaults in the export. The active-semester setting contains only a semester label and the existing switch deletes by label without year scoping. These fields are not sufficient to select an academic revision.
- A strict, reviewed normalization may parse known labels only after the operator selects/validates the exact academic period. Unknown or ambiguous values remain unmapped and operational scheduling continues.

### Course offering selection

- `timetables.course` is used by current code as an `academic_streams.code` lookup, while `subject_name`/`timetable_requirements.subject` are free text. Neither is a verified UCSC course identifier.
- `ucsc_course_offerings.course_code` is nullable; `offering_key` is the stable per-term internal key. Therefore require a user with mapping permission to select a specific offering from the exact term's offering list. Use stream/title/course-code only as search hints.
- Do not auto-create a course, merge offerings by title, or infer a course offering from room, year-of-study, student count, course stream, or schedule duration.

### Activity and occurrence identity

- Require explicit category selection from `lecture`, `practical`, `tutorial`, `assignment_marking`, `lecture_coordination`, or `project_coordination`. No timetable field currently identifies any of these categories reliably.
- One `timetable_requirements` row maps to one category/occurrence. Since `requirement_id` is the link PK, it cannot simultaneously stand for multiple categories or occurrences. If a requirement represents multiple academic categories, it must be split operationally or the data contract/schema must be revisited; do not create multiple link rows for the same requirement.
- Multiple weekly requirement rows may link to the exact same `(offering_id, category, occurrence_key)` when they are meetings of one academic activity. A timetable slot row is instructor staffing for its requirement, not a separate occurrence.
- A genuinely separate same-category activity requires a different occurrence key entered/selected through an explicit mapping action. Do not derive identity from day/time, subject text, slot ID, staffing row ID, weekly meeting count, `required_instructors`, or `finalized`.
- Recommended key behavior: create an opaque, stable, ASCII key once when an authorized coordinator explicitly creates an occurrence; store and reuse it for each linked requirement. The occurrence key is not a display label and is not regenerated on edit. The schema has no occurrence registry table; available occurrence keys must be discovered from existing links/allocations for the same offering/category. If no persisted evidence exists, creation and first requirement link must be one atomic action. Key length/character validation must match `VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin`.
- `uq_ucsc_allocation_identity` prevents duplicate instructor credit for one offering/category/occurrence, and `ucsc_timetable_links` primary key prevents mapping a requirement twice. Neither constraint prevents an operator from accidentally assigning two different keys to what was actually one activity; review and explicit confirmation remain necessary.

## 4. Instructor roster lifecycle and allocation ownership

### Roster membership

- Each academic allocation requires a matching `(term_id, instructor_id)` roster row; the composite FK enforces membership. Term membership must be created in the selected revision before allocation reconciliation.
- Instructors observed on `timetable_slots` may be proposed as roster members, but schedule presence alone does not establish that the roster is complete. New or unreviewed membership should be `pending`, with no confirmation actor/time.
- Confirmation requires an authorized reviewer and explicit action; persist `coverage='confirmed'`, `confirmed_by` and UTC `confirmed_at` in one transaction. The schema CHECK requires timestamp with confirmed state but does not require a non-NULL actor. Application authorization must enforce the actor.
- Pending membership permits draft review but cannot mean confirmed zero. Publication must not treat pending coverage as complete. A confirmed instructor with no allocation is a deliberate reviewed zero; absent or pending roster coverage is unknown.
- A roster row persists independently from timetable links. Removing an assignment must not automatically delete roster membership or confirm its absence.

### Allocation ownership and `manual_retained`

The schema contains `manual_retained TINYINT(1)` default 0 and nullable `source_ref`, but it does **not** contain an explicit allocation-origin enum/column. `manual_retained` is a retention signal, not evidence that an allocation was created by the timetable synchronizer. A false value cannot safely distinguish a timetable-derived allocation from a manual or imported allocation. `source_ref` is an opaque optional string and has no defined source type or enforced relation. The event table can record changes, but there is no guaranteed row-level origin contract in the existing allocation DDL.

**Safe contract until ownership is resolved:** never delete or overwrite an allocation solely because `manual_retained=0` or because its timetable link disappeared. Reconciliation may propose changes; ambiguous allocations require review. Preserve full workload inputs, lecture mode/fraction/literal and non-schedule source evidence. Define a durable origin/provenance convention (or approve a schema addition) before automatic cleanup. `manual_retained=1` should mean an authorized person explicitly protected that row from timetable-driven removal; it must not be set or cleared by an automatic staffing sync.

## 5. Foreign keys, deletion and history

| Relationship | Checked-in behavior | Consequence for planned sync |
|---|---|---|
| `timetable_slots.requirement_id → timetable_requirements.id` | `ON DELETE CASCADE`. | Deleting a requirement removes its assigned slot rows. Capture occurrence and instructor set before deletion if reconciliation is planned. |
| `ucsc_timetable_links.requirement_id → timetable_requirements.id` | `ON DELETE CASCADE`. | Link is removed with requirement; capture old map before cascade. Academic allocations remain and need provenance-aware review/reconciliation. |
| `ucsc_activity_allocations.(term_id,offering_id) → ucsc_course_offerings` | Composite FK. | Prevents allocation from referring to an offering under a different term. |
| `ucsc_activity_allocations.(term_id,instructor_id) → ucsc_term_roster` | Composite FK. | Prevents allocation without same-term roster membership. |
| `ucsc_term_roster.instructor_id → instructors.id` | Restrict/default FK action in academic DDL (no cascade specified). | Academic roster history can block instructor deletion; preserve history and use deactivation/archive workflow as already designed. |
| `ucsc_timetable_links.offering_id → ucsc_course_offerings.id` | FK; no cascade specified. | A linked offering cannot be removed while a link depends on it; do not cascade away academic evidence. |

Runtime FK/index definitions for the four operational tables remain unverified beyond the limited facts in §1. In particular, do not assume `timetables.requirement_id` itself has an FK merely because the application uses it as a backlink.

## 6. Existing transaction boundaries and future ownership

The following is a **source-code observation**, not a claim about runtime DDL or transaction isolation:

| Workflow | Existing transaction evidence | Future sync requirement |
|---|---|---|
| Non-Academic Staff add timetable | Begins transaction before creating requirement and timetable row; commits after both writes ([`non_academic/timetable_records.php`](../non_academic/timetable_records.php#L297-L338)). | Integrate link/reconcile only after explicit mapping; use this route-owned transaction and do not open/commit a nested transaction. |
| Non-Academic Staff edit | Begins before requirement/master row updates and commits after; linked slots are not visibly refreshed in this flow ([#L426-L465](../non_academic/timetable_records.php#L426-L465)). | Preserve route ownership; update/reconcile old and new mapping in the same transaction when relevant. Resolve copied slot field behavior for touched paths. |
| Non-Academic Staff delete | Begins transaction, deletes master timetable row and linked requirement, commits ([#L360-L394](../non_academic/timetable_records.php#L360-L394)). | Read and retain mapping/staffing before cascade; reconcile only provenance-confirmed draft allocations; preserve academic history. |
| Active semester change | Begins transaction, locks settings row, can delete records by prior semester label without academic-year predicate, updates setting and commits ([#L64-L110](../non_academic/timetable_records.php#L64-L110)). | Do not wire current bulk delete to academic sync until year scope, confirmation and historical policy are resolved. |
| Manual coordinator assignment/removal | Slot inserts/deletes, status refresh and audit occur without a visible surrounding transaction ([`coordinator/timetable_requirements.php`](../coordinator/timetable_requirements.php#L120-L231)). | Introduce one route/service-owned transaction around slot and academic reconciliation; keep nonmapped action operational-only. |
| Auto-assignment | `autoAssignTimetableRequirement()` inserts selected slots and refreshes status; no visible transaction in the function ([`includes/functions.php`](../includes/functions.php#L832-L880)); route calls it directly. | Route/service owns transaction; all selected inserts and reconciliation succeed or roll back together. |
| Finalize, reopen, delete requirement | Status toggles or requirement deletion have no visible transaction in coordinator action ([`coordinator/timetable_requirements.php`](../coordinator/timetable_requirements.php#L258-L315)). | Do not equate finalization with academic publication/completeness. Scope transaction changes to sync-touched operations and preserve current behavior otherwise. |

`UcscWorkloadRepository::withConsistentReadSnapshot()` is a read-snapshot API, not a nested write transaction. Its `beginConsistentReadTransaction()` begins a caller-owned REPEATABLE READ transaction for reads; it is not appropriate for taking over route writes. A future sync path must have a clearly named transaction owner (route or service), receive the same injected PDO, never commit a caller-owned transaction, lock/re-read after start, and rollback both operational and academic writes on any failure. It must not assume a transaction boundary exists merely because one page currently wraps its own work.

## 7. Security and permission contract

- Keep the `ucsc_test` account disposable-only; do not request additional grants. Any future live schema evidence must come from a separately authorized operator-provided sanitized structure artifact or an already approved read-only metadata channel.
- Mapping and occurrence creation should be restricted to an explicitly approved academic coordinator role. Non-Academic Staff may continue entering schedule facts but should not select academic offerings, categories, contribution fractions, or roster confirmation state by implication.
- Derive `linked_by`, `confirmed_by`, and audit actor from the authenticated server-side session, not POST values. Enforce CSRF, parameterized SQL, positive IDs, exact term/revision scope and server-side role checks.
- Instructor pages must remain self-scoped; do not expose peer instructor allocations or source workbook rows. Do not log personal identifiers or confidential workbook data.
- Role assignments here are proposed application controls from accepted architecture, not a statement of UCSC institutional policy. Publication and confirmation permissions remain pending institutional confirmation.

## 8. Unresolved decisions and Phase 6.2 blockers

### Evidence needed before sync writes

1. Approved sanitized runtime definition for `timetables`, `timetable_requirements`, `timetable_slots`, `timetable_settings`, including engine, columns/defaults/nullability, `finalized`, all ordered indexes/unique keys, FK columns/actions and charset/collation. Current evidence does not establish these completely.
2. Confirmed deployed `ucsc_timetable_links`, allocations, roster and terms definitions from the disposable database's approved structure artifact or sanitized metadata, including exact FKs and indexes. Milestone 4.3.6 validates counts and tests behavior, but the accepted report is not a full per-column/per-index runtime transcript.
3. Confirmed operational-to-academic period mapping for legacy year and semester values; active-semester setting alone is insufficient.
4. Approved allocation provenance semantics. Current `manual_retained` and `source_ref` do not reliably identify sync ownership, so automatic deletion/replacement is unsafe.

### Business decisions

- Who may create mapping/occurrences, confirm roster coverage, and mark course allocation coverage complete?
- What is a distinct academic occurrence, and how should multiple weekly requirement rows be grouped?
- How should schedule edits/deletions be handled when the linked term is published: reject operational edit, allow it with divergence audit, or require successor-draft approval?
- Does any permanent replacement transfer academic credit? Temporary leave and urgent cover remain operational-only absent explicit approval.
- What is the recovery policy for deleting a requirement that is the last schedule link but has a manual/imported or provenance-unknown allocation?
- How should the existing helper/master year mismatch be handled on the sync path without broadening into a legacy data repair?

These choices cannot be derived from the workbook or current code. No implicit course completion, academic cap, lecture fraction, or schedule-duration formula is introduced.

## Readiness for Phase 6.2

The **mapping contract is precise enough for review**, and the checked-in academic schema supports one requirement-to-occurrence link, multiple linked requirements per occurrence, term-bound offering/allocation membership, and duplicate instructor-allocation prevention. Phase 6.2 **is not ready for write implementation** until the four evidence items above are supplied or explicitly accepted as blockers and allocation-origin handling is decided. The live timetable schema has not been fully verified in this phase; do not claim otherwise. No database writes, SQL, migrations, synchronization code, or application changes were made.
