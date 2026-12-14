# UCSC Milestone 6.1.2 — Disposable Schema Verification

## Executive summary

**Status: disposable runtime metadata inspection completed successfully.** The PHP inspection runner authenticated as the restricted `ucsc_test@localhost` account and collected the allowlisted metadata from `ucsc_workload_disposable_42` on MariaDB 10.4.32 through the configured XAMPP endpoint. It verified endpoint, identity, schema scope and constraint enforcement before collection. The captured operational and academic table definitions, keys, referential actions, checks and triggers are recorded below. **Production and `smart_instructor_system` were never accessed.**

This document distinguishes checked-in SQL, the structure-only artifact findings recorded in Milestone 6.1.1, disposable runtime metadata collected in this milestone, and actual live production schema. Production was never accessed. No application rows, migrations, database writes, credentials, or backup contents were read.

## Scope and evidence classifications

- **VERIFIED** — directly established by checked-in SQL/source or by actual metadata collected in this milestone; runtime facts are limited to the disposable schema.
- **PARTIALLY VERIFIED** — prior operator-reported test evidence or a structure-only artifact exists, but does not establish a complete/current runtime definition.
- **DISCREPANCY** — structural differences verified between the checked-in export and either the prior structure-only artifact or this disposable runtime; never a production claim.
- **UNVERIFIED** — no evidence or no current runtime metadata collection.
- **REQUIRES APPROVAL** — policy or design choice not established by code/schema.

Current branch verified from repository: `feature/ucsc-workload-integration`. Existing untracked milestone files were preserved.

## Inspection runner

Created [`scripts/ucsc_disposable_schema_inspect.php`](../scripts/ucsc_disposable_schema_inspect.php).

Security and scope controls:

- Fixed account `ucsc_test@localhost`, database `ucsc_workload_disposable_42`, XAMPP socket `/opt/lampp/var/mysql/mysql.sock`, port `3307`, and expected MariaDB 10.4.32 version prefix.
- Password is read from `/dev/tty` with echo disabled and terminal state restored in `finally` and on shutdown. It is not taken from arguments, environment variables, config files, or this conversation.
- Checks `CURRENT_USER()`, `DATABASE()`, server version, port/socket, and all three constraint enforcement flags before metadata collection. Checks exact global USAGE plus the approved database grant set and rejects other scopes/privileges.
- The script has a fixed SQL registry for environment, grant and `information_schema` reads. `SHOW CREATE TABLE` only accepts table names from a hard-coded allowlist. No request argument or arbitrary SQL input is accepted.
- Scope includes the ten operational/academic objects `timetables`, `timetable_requirements`, `timetable_slots`, `timetable_settings`, `ucsc_workload_terms`, `ucsc_course_offerings`, `ucsc_term_roster`, `ucsc_activity_allocations`, `ucsc_timetable_links`, `ucsc_workload_events`, plus the three FK parents `users`, `instructors`, and `academic_streams` for referenced-key compatibility. No other application tables or rows are queried.
- Queries retrieve only schema metadata: table engine/collation, columns, generated expressions, indexes, constraints, referential actions, CHECK clauses, trigger names/events/timing, and `SHOW CREATE TABLE`. No application table records or instructor data are selected.
- The script strips table `AUTO_INCREMENT` values from emitted DDL and does not emit grant text or authentication hashes. Errors are sanitized.
- On successful execution the script appends or refreshes a delimited runtime metadata section in this report. On a runtime stop it refreshes that section with an explicit incomplete/UNVERIFIED status without presenting partial metadata as verified. Existing static analysis is preserved.

Static validation performed with `/opt/lampp/bin/php -l scripts/ucsc_disposable_schema_inspect.php`: **passed, no syntax errors**. Runtime execution also completed successfully using the hidden local password prompt; actual results follow.

## Database evidence inventory

| Source | Evidence | Status |
|---|---|---|
| `database/smart_instructor_system.sql` | Checked-in operational schema and FKs, including the absence of `timetables.requirement_id` and `timetable_requirements.student_year` from its base table definitions; includes a later `finalized` ALTER and a `timetable_settings` definition without explicit engine/collation. | **VERIFIED** as checked-in file contents; not a live schema claim. |
| `database/ucsc_workload_migration.sql` | Definitions for six academic tables, including five inspected here and `ucsc_workload_events`. | **VERIFIED** as migration source; not proof of deployed runtime definitions. |
| `docs/UCSC_MILESTONE_06_1_1_SCHEMA_AND_MAPPING_CONTRACT.md` | Records prior inspection of the local structure-only artifact and distinguishes it from live runtime. | **PARTIALLY VERIFIED** as prior artifact analysis; not re-inspected in this milestone. |
| `docs/UCSC_MILESTONE_04_03_DATABASE_TESTING.md` | Operator-reported successful migration, post-migration manifest/counts and synthetic constraint tests on the disposable database. | **PARTIALLY VERIFIED** as prior test report; it does not contain full per-column/index DDL. |
| `docs/UCSC_MILESTONE_05_02_INTEGRATION_VALIDATION.md` | Operator-reported restricted-account runtime repository/service checks against the disposable database. | **PARTIALLY VERIFIED**; this report is not a metadata dump. |
| Actual `ucsc_workload_disposable_42` metadata in this milestone | Collected by the fixed read-only runner; complete output is recorded below. | **VERIFIED** for this disposable database at the recorded collection time. |
| Actual production/working database | Prohibited and not accessed. | **UNVERIFIED**. Production was never accessed; disposable evidence is not production evidence. |

## Checked-in schema comparison

### Operational tables

| Object | Checked-in SQL evidence | Prior structure-only artifact evidence (as recorded in M6.1.1) | Current disposable runtime |
|---|---|---|---|
| `timetables` | **VERIFIED:** signed `INT(11)` PK; schedule fields; `academic_year INT(11)`; no `requirement_id` in the base CREATE. | **PARTIALLY VERIFIED / DISCREPANCY:** nullable `requirement_id INT(11)`, indexed and FK to requirements `ON DELETE SET NULL`; InnoDB/`utf8mb4_unicode_ci`. | **VERIFIED / DISCREPANCY:** runtime has the same nullable `requirement_id` and SET NULL FK; InnoDB/`utf8mb4_unicode_ci`. |
| `timetable_requirements` | **VERIFIED:** signed INT PK, schedule fields, stream/creator indexes/FKs; base CREATE lacks `student_year`; later checked-in ALTER adds `finalized TINYINT(1) NOT NULL DEFAULT 0`. | **PARTIALLY VERIFIED / DISCREPANCY:** nullable `student_year TINYINT(1)` exists; `finalized` absent from that captured structure-only artifact. InnoDB/`utf8mb4_unicode_ci`. | **VERIFIED / DISCREPANCY:** runtime has nullable `student_year`, but no `finalized`; InnoDB/`utf8mb4_unicode_ci`. |
| `timetable_slots` | **VERIFIED:** signed INT PK/instructor/requirement, copied schedule fields; indexes on instructor, requirement, assigned actor; instructor and requirement FKs cascade; actor FK SET NULL. | **PARTIALLY VERIFIED:** structure artifact reportedly matched these definitions; no unique `(requirement_id,instructor_id)` key was found there. | **VERIFIED:** runtime confirms these relationships and no unique `(requirement_id,instructor_id)` key; InnoDB/`utf8mb4_unicode_ci`. |
| `timetable_settings` | **VERIFIED:** integer PK, nullable active semester; export does not specify engine/collation. | **PARTIALLY VERIFIED / DISCREPANCY:** InnoDB, `utf8mb4_general_ci`, `id` PK in artifact. | **VERIFIED:** runtime confirms InnoDB, `id` PK, nullable active semester and `utf8mb4_general_ci`. |

The runtime confirms that `finalized` is absent. This is a disposable runtime discrepancy, not merely an artifact omission. See “Finalized discrepancy and application impact” below. No database change is made as part of this analysis; reconcile the schema through a separately approved remediation before relying on the affected coordinator actions in this environment.

### UCSC academic tables

| Table | Checked-in contract | Prior disposable runtime evidence | Current runtime |
|---|---|---|---|
| `ucsc_workload_terms` | **VERIFIED:** unsigned BIGINT ID; unique period/revision; same-period predecessor; formula version/status; generated current-publication marker and unique current-period key. [`database/ucsc_workload_migration.sql:58–93`](../database/ucsc_workload_migration.sql#L58-L93) | **PARTIALLY VERIFIED:** successful prior migration/verifier and term/revision/uniqueness tests were reported. | **VERIFIED:** runtime definition captured; matches the reviewed academic migration structure. |
| `ucsc_course_offerings` | **VERIFIED:** unsigned BIGINT ID/term, stable `offering_key`, nullable course code and nullable workload inputs/overrides; unique offering key and composite term/id key. [#L95–124](../database/ucsc_workload_migration.sql#L95-L124) | **PARTIALLY VERIFIED:** included in successful six-table runtime test schema. | **VERIFIED:** runtime definition captured; matches the reviewed academic migration structure. |
| `ucsc_term_roster` | **VERIFIED:** composite term/instructor PK; signed INT instructor; pending/confirmed state, actor/time; term, instructor and actor FKs. [#L126–142](../database/ucsc_workload_migration.sql#L126-L142) | **PARTIALLY VERIFIED:** prior same-term roster and deletion behavior tests reported passed. | **VERIFIED:** runtime definition captured; matches the reviewed academic migration structure. |
| `ucsc_activity_allocations` | **VERIFIED:** unique `(offering_id,category,occurrence_key,instructor_id)`; same-term offering and roster FKs; lecture fields; `manual_retained`, nullable `source_ref`. [#L144–180](../database/ucsc_workload_migration.sql#L144-L180) | **PARTIALLY VERIFIED:** prior duplicate, cross-term, roster, lecture-mode and historical allocation tests reported passed. | **VERIFIED:** runtime definition captured; matches the reviewed academic migration structure. |
| `ucsc_timetable_links` | **VERIFIED:** requirement PK/FK with CASCADE, offering/category/occurrence, actor/time and occurrence index. [#L182–199](../database/ucsc_workload_migration.sql#L182-L199) | **PARTIALLY VERIFIED:** prior link-only cascade behavior test reported passed. | **VERIFIED:** runtime definition captured; matches reviewed migration and confirms requirement-delete cascade removes the link only. |

The inspected structure-only artifact analyzed in Milestone 6.1.1 had no `ucsc_*` tables. It was a pre-academic schema artifact and cannot establish the disposable database's migrated definitions.

## Allocation provenance and application usage

- **VERIFIED:** `WorkloadRepository::listInstructorAllocations()` reads and normalizes `manual_retained` and `source_ref`; there are no academic allocation insert/update/delete methods in `WorkloadRepository.php`.
- **VERIFIED:** `WorkloadCalculator` does not use ownership fields in its arithmetic. `WorkloadService` is read-only and does not synchronize timetable records.
- **VERIFIED:** repository search found synthetic academic writes in tests/scripts only; no application `INSERT`, `UPDATE`, or `DELETE` path for `ucsc_activity_allocations` or `ucsc_timetable_links` exists at this stage.
- **VERIFIED:** migration defines `manual_retained` default 0 and nullable `source_ref`; prior architecture intended `source_ref` for spreadsheet source coordinates. No implemented convention connects either to timetable ownership.
- **VERIFIED:** runtime metadata confirms both columns exist with the migration-defined types. No allocation data values were queried or read.
- **Conclusion:** neither `manual_retained=0` nor a NULL `source_ref` identifies a schedule-generated allocation. Never delete an allocation because a timetable link disappears. The M6.1.1 recommendation—explicit origin plus provenance/support records, with legacy rows classified as unknown—remains a proposal requiring approval.

## Prior runtime test results and current metadata capture

The following test counts remain prior operator-reported executions; this milestone independently collected schema metadata but did not rerun those tests:

- **PARTIALLY VERIFIED:** Milestone 4.3.6 reported 33 total tables, 53 database FKs, six UCSC tables, 59 UCSC columns, 28 UCSC indexes, 14 UCSC FKs, 12 CHECK constraints, and successful synthetic tests on the disposable database.
- **PARTIALLY VERIFIED:** Milestone 5.2 reported 20 synthetic repository/service runtime checks passed against the migrated disposable schema.
- **VERIFIED in this milestone:** exact metadata for the thirteen allowlisted tables, including column definitions, index sequence/uniqueness, FK actions, generated expressions, CHECK clauses and trigger inventory.
- **UNVERIFIED:** production schema. Production was never accessed.

## Runtime collection status

**VERIFIED:** the read-only runner completed successfully. It authenticated as `ucsc_test@localhost`, selected only `ucsc_workload_disposable_42`, verified MariaDB 10.4.32, port 3307, XAMPP socket `/opt/lampp/var/mysql/mysql.sock`, exact restricted grant scope and enabled foreign-key/unique/CHECK enforcement. It returned all thirteen allowlisted tables and emitted sanitized metadata at the timestamp recorded in the generated section below. It did not read application records.

**Production was never accessed.** No connection was attempted to `smart_instructor_system`, no root account was used, and no database writes or migrations were executed.

## Readiness assessment

**Phase 6.1.2 is complete for disposable schema evidence.** The runtime definitions are now available for the four operational tables, six academic tables and three FK parents. They confirm the migration tables and link/allocation key structure while exposing the `finalized` mismatch. This evidence does not establish production schema.

**Write synchronization is not ready to activate.** First resolve the `finalized` discrepancy through a separately reviewed baseline-schema change process and deployment planning; approve allocation-origin/support semantics and the authority for occurrence mapping, roster confirmation and publication. Until then preserve all allocation rows of uncertain ownership and do not let timetable link deletion trigger allocation deletion.

## Finalized discrepancy and application impact

- **VERIFIED — checked-in definition:** the base `timetable_requirements` CREATE TABLE at [`database/smart_instructor_system.sql:258–272`](../database/smart_instructor_system.sql#L258-L272) omits `finalized`. A later checked-in ALTER at [`database/smart_instructor_system.sql:721–722`](../database/smart_instructor_system.sql#L721-L722) adds `TINYINT(1) NOT NULL DEFAULT 0 AFTER status`.
- **VERIFIED — runtime definition:** disposable `SHOW CREATE TABLE` and column metadata show no `finalized` column. The captured base table has 14 columns, ending at `created_at`; `student_year` is present.
- **VERIFIED — application dependencies:** [`coordinator/timetable_requirements.php:22–27`](../coordinator/timetable_requirements.php#L22-L27) explicitly documents that the column is required. At lines [152–167](../coordinator/timetable_requirements.php#L152-L167), the route fetches requirements and gates assignment based on `finalized`; lines [238–250](../coordinator/timetable_requirements.php#L238-L250) explicitly selects it before auto-fill; [267–287](../coordinator/timetable_requirements.php#L267-L287) sets and clears it for complete/reopen actions; [362–370](../coordinator/timetable_requirements.php#L362-L370) splits the page into pending/completed lists. Repository-wide search found no other application reference; SQL/report references document the schema discrepancy.
- **VERIFIED — likely consequences:** the explicit auto-fill SELECT and complete/reopen UPDATE statements fail with an unknown-column database error. Queries selecting `*` can still run, but the missing array key behaves as false under `empty()`, causing requirements to be treated as pending and bypassing the intended finalized guard. Writes to `finalized` fail. Exact user-visible error handling depends on the route’s runtime exception/PDO mode; no application request was exercised here.
- **UNVERIFIED — cause:** the disposable database is structure-only imported and its runtime lacks the column, while the repository export contains a later standalone ALTER. The metadata proves the mismatch but cannot determine whether the structure export was captured before that ALTER, the ALTER was omitted during import, or the database was otherwise created from a different schema revision. No migration history/evidence establishes which explanation is correct.
- **REQUIRES APPROVAL:** treat this as a legacy operational schema remediation, separate from UCSC integration. Do not add the column or change coordinator behavior in this milestone. Confirm the intended baseline/upgrade process and test it in the disposable environment before any operational deployment.

## Synchronization safety review

### Verified relationship and deletion behavior

Runtime metadata confirms all inspected tables use InnoDB. Operational links are: `timetables.requirement_id` is nullable and indexed with `ON DELETE SET NULL`; `timetable_slots.requirement_id` is nullable, indexed, and `ON DELETE CASCADE`; `timetable_slots.instructor_id` also cascades on instructor deletion, while `assigned_by` is set NULL. Requirements reference stream/creator with SET NULL. There is no unique `(requirement_id,instructor_id)` slot key, so the application’s checks are not backed by a database uniqueness constraint.

Academic runtime metadata matches the reviewed migration structure: `ucsc_timetable_links.requirement_id` is its PK and FK to the requirement with `ON DELETE CASCADE`; the offering and linking actor FKs do not cascade (actor deletion sets NULL). Deleting a requirement therefore removes its timetable slots and its link. It does **not** cascade into academic allocations. Academic allocations have a unique `(offering_id, category, occurrence_key, instructor_id)` key, and composite FKs require the offering and instructor roster membership to belong to the same term. Allocation FKs to offering/roster and offering FK to term are restrictive. Term predecessor is same-period constrained; historical academic rows are not configured for cascading deletion. Runtime FK actions are listed above in “Referential actions.”

### Mapping and ownership safety

The safe mapping remains one requirement to one explicitly selected tuple `(exact term revision, course offering, category, occurrence_key)`. The requirement PK in `ucsc_timetable_links` prevents duplicate links for one requirement; its non-unique occurrence index permits multiple weekly requirements to refer to the same occurrence. The allocation unique key prevents a second allocation for the same occurrence/instructor while allowing distinct instructors and distinct occurrence keys. Slot rows are staffing records, not academic occurrences; do not derive occurrence identity from slot IDs, schedule times, subject text, meeting count, or `required_instructors`. Select an exact existing term ID and revision, then an offering inside that revision; no implicit “latest” term resolution.

Roster membership is keyed by `(term_id,instructor_id)` and must be confirmed explicitly before allocation due the composite allocation FK. A slot participant can be a source for a roster candidate, but does not establish academic roster confirmation. `finalized` is only an operational allocation-complete flag and cannot prove academic allocation or course coverage is complete.

**VERIFIED:** [`WorkloadRepository::listInstructorAllocations()`](../includes/ucsc/WorkloadRepository.php#L134-L164) returns `manual_retained` and `source_ref`, but the calculator/service are read-only and no application allocation writer currently exists. The migration defines `manual_retained` as a 0/1 flag defaulting to 0 and `source_ref` as nullable text; neither has an implemented timetable ownership convention. The accepted architecture previously described source references for workbook provenance. Therefore `manual_retained=0`, NULL `source_ref`, or the existence/removal of a timetable link cannot establish that an allocation is safe to replace/delete. Link deletion only removes link metadata; an implementation that additionally deletes allocations could destroy manual, imported, or legacy credit. Preserve unknown allocations.

**PROPOSED:** before any automatic reconciliation, approve durable allocation origin and multi-requirement support/provenance. An explicit origin including `legacy_unknown` plus a support relation is safer than overloading `source_ref`; keep `manual_retained` unchanged as a user protection flag and use workload events as audit supplements, not as sole ownership reconstruction.

### Existing transaction boundaries and sync implications

- **VERIFIED:** non-academic timetable creation, edit, delete and semester switch use transactions in [`non_academic/timetable_records.php:64–110,297–348,360–394,426–472`](../non_academic/timetable_records.php#L64-L110). The switch deletes by semester label without an academic-year condition; it is not a safe academic term selector.
- **VERIFIED:** coordinator manual slot assignment/removal, auto-fill, complete/reopen and requirement deletion are not enclosed in a single transaction in [`coordinator/timetable_requirements.php:120–315`](../coordinator/timetable_requirements.php#L120-L315) and [`includes/functions.php:832–880`](../includes/functions.php#L832-L880).
- **VERIFIED:** `sync_timetable_requirement()` maps the posted `course` value to `academic_streams.code`, not to a UCSC course offering; the `studentYear` parameter receives `$academicYear`, converts non-digit academic-year strings to NULL, and creates rows with `DEFAULT_ACADEMIC_YEAR` ([`non_academic/timetable_records.php:146–195,297–304,446–454`](../non_academic/timetable_records.php#L146-L195)). This is an existing operational contract mismatch, not a basis for UCSC term inference.
- **PROPOSED:** future mapped writes should use one caller-owned transaction on the same PDO for operational changes, link/roster/allocation support and audit. Lock and validate the exact draft term/revision and affected requirements, re-read links/slots, rely on unique keys as final duplicate guards, and rollback all sides together. Capture old mapping before FK cascades. Published/superseded terms remain unchanged.

## Decisions requiring approval before integration

1. **REQUIRES APPROVAL — baseline remediation:** how to reconcile missing `finalized` in the disposable schema and ensure operational upgrade history is reproducible.
2. **REQUIRES APPROVAL — provenance:** add explicit allocation origin and multi-source support history; keep legacy allocations `unknown`; confirm `manual_retained` meaning remains protection-only and define whether `source_ref` is reserved for spreadsheet coordinates.
3. **REQUIRES APPROVAL — mapping authority:** which existing role may select the exact academic term revision, offering, activity category and occurrence key; who may confirm roster membership and review course coverage. Do not create new roles without approval.
4. **REQUIRES APPROVAL — occurrence grouping:** rules for when multiple requirements represent one occurrence versus distinct activities; no automatic inference from timetable metadata.
5. **REQUIRES APPROVAL — changes after publication:** whether operational edits/deletions are blocked, allowed with recorded divergence, or require a successor draft. No published academic allocation is to be mutated.
6. **REQUIRES APPROVAL — instructor attribution:** how lecture contribution mode/fraction is reviewed when distinct staff cover linked weekly meetings; do not derive fractions. Confirm permanent replacement policy. Leave/urgent cover remains operational only absent an approved UCSC rule.
7. **REQUIRES APPROVAL — course coverage:** define an explicit academic completeness workflow; operational `finalized` and staff counts are not substitutes.
8. **REQUIRES REVIEW — legacy term consistency:** resolve operational year/semester representation and semester-switch deletion scope before using those fields to scope synchronization.

## Recommended implementation sequence

Follow the accepted staged roadmap in [`docs/UCSC_MILESTONE_03_INTEGRATION_ARCHITECTURE.md`](UCSC_MILESTONE_03_INTEGRATION_ARCHITECTURE.md) and the Milestone 6 architecture, without activating unsafe cleanup:

1. Close evidence blockers: reconcile `finalized`; verify the disposable schema against migration (completed here); document that production remains unverified and requires the deployment owner’s authorized pre-deployment check.
2. Obtain the approvals above that affect data ownership and user actions. Phase 6.2 is the approved sync-service/repository-write phase; do not substitute extra implementation scope or begin writes before its ownership, mapping, and publication decisions are approved.
3. Implement a narrow injected-PDO synchronization service and write repository using exact term ID/revision, draft-only validation, explicit link mapping, confirmed roster requirements, idempotent unique identities, audit events, and caller-owned transaction boundaries. Do not delete or overwrite allocation rows with unknown/manual/imported ownership; no implicit cleanup.
4. Add coordinator mapping/review UI while leaving existing operational scheduling usable when unmapped. Apply existing role/CSRF checks and server-side authorization; approval is needed for the exact mapping permissions.
5. Integrate manual and automatic staffing, requirement edit/delete, and semester-switch paths one at a time. Capture prior state; reconciliation must be reversible and transactionally coupled. Address existing non-transactional coordinator paths and term-scope defect only with separately scoped changes.
6. Test on the disposable database with synthetic data: multiple requirements per occurrence, multiple instructors, add/remove/reassign, duplicate requests, deleted requirements, published/superseded revisions, unknown/manual retention, rollback and concurrent attempts. Compare operational results before/after to prove no change to weekly calculations.
7. Stage feature activation behind explicit opt-in/disabled default until validation and approvals; then continue with existing roadmap milestones for frontend/dashboard integration, smart allocation, regression/validation, final docs and pull request. Do not compare semester workload to weekly operational capacity.

**Recommended next step:** project owner reviews and decides the approval items above, beginning with the `finalized` baseline remediation path and allocation provenance/support model. Once approved, proceed with the existing roadmap’s Phase 6.2 sync service and write repository, keeping it draft-only and idempotent; defer UI and route hooks to Phases 6.3–6.4. Do not delete/rewrite allocations with unknown ownership.

<!-- BEGIN GENERATED DISPOSABLE RUNTIME METADATA -->
## Actual disposable runtime metadata — VERIFIED

- **VERIFIED:** Account `ucsc_test@localhost`; database `ucsc_workload_disposable_42`; MariaDB `10.4.32-MariaDB`; port `3307`; XAMPP socket `/opt/lampp/var/mysql/mysql.sock`.
- **VERIFIED:** Account `ucsc_test@localhost`; database `ucsc_workload_disposable_42`; MariaDB `10.4.32-MariaDB`; port `3307`; XAMPP socket `/opt/lampp/var/mysql/mysql.sock`.
- **VERIFIED:** Foreign-key, unique and CHECK enforcement enabled. Grant parser accepted only global USAGE and the exact approved disposable-schema privilege set.
- **VERIFIED:** Metadata query allowlist returned all thirteen expected operational, academic, and FK-parent tables. No application rows were queried.
- Collected at `2026-12-13 06:58:17 UTC`. Disposable schema evidence only; this is not evidence about `smart_instructor_system` or production.

## Comparison with checked-in SQL and accepted architecture

- **DISCREPANCY:** `timetables.requirement_id` exists at runtime but is absent from the checked-in base export.
- **DISCREPANCY:** `timetable_requirements.student_year` exists at runtime but is absent from the checked-in base table definition.
- **DISCREPANCY:** `timetable_requirements.finalized` is missing at runtime despite the checked-in ALTER and current coordinator code dependency.
- **VERIFIED:** `ucsc_workload_terms` exists in the disposable runtime; its exact observed structure is listed in this report and should be checked against `database/ucsc_workload_migration.sql`.
- **VERIFIED:** `ucsc_course_offerings` exists in the disposable runtime; its exact observed structure is listed in this report and should be checked against `database/ucsc_workload_migration.sql`.
- **VERIFIED:** `ucsc_activity_allocations` exists in the disposable runtime; its exact observed structure is listed in this report and should be checked against `database/ucsc_workload_migration.sql`.
- **VERIFIED:** `ucsc_term_roster` exists in the disposable runtime; its exact observed structure is listed in this report and should be checked against `database/ucsc_workload_migration.sql`.
- **VERIFIED:** `ucsc_timetable_links` exists in the disposable runtime; its exact observed structure is listed in this report and should be checked against `database/ucsc_workload_migration.sql`.
- **VERIFIED:** `ucsc_workload_events` exists in the disposable runtime; its exact observed structure is listed in this report and should be checked against `database/ucsc_workload_migration.sql`.
- **VERIFIED:** allocation provenance columns in runtime: `manual_retained` present; `source_ref` present. Neither column alone proves timetable ownership.

## Table engines and collations

| TABLE_NAME | TABLE_TYPE | ENGINE | TABLE_COLLATION |
|---|---|---|---|
| `academic_streams` | `BASE TABLE` | `InnoDB` | `utf8mb4_unicode_ci` |
| `instructors` | `BASE TABLE` | `InnoDB` | `utf8mb4_unicode_ci` |
| `timetables` | `BASE TABLE` | `InnoDB` | `utf8mb4_unicode_ci` |
| `timetable_requirements` | `BASE TABLE` | `InnoDB` | `utf8mb4_unicode_ci` |
| `timetable_settings` | `BASE TABLE` | `InnoDB` | `utf8mb4_general_ci` |
| `timetable_slots` | `BASE TABLE` | `InnoDB` | `utf8mb4_unicode_ci` |
| `ucsc_activity_allocations` | `BASE TABLE` | `InnoDB` | `utf8mb4_unicode_ci` |
| `ucsc_course_offerings` | `BASE TABLE` | `InnoDB` | `utf8mb4_unicode_ci` |
| `ucsc_term_roster` | `BASE TABLE` | `InnoDB` | `utf8mb4_unicode_ci` |
| `ucsc_timetable_links` | `BASE TABLE` | `InnoDB` | `utf8mb4_unicode_ci` |
| `ucsc_workload_events` | `BASE TABLE` | `InnoDB` | `utf8mb4_unicode_ci` |
| `ucsc_workload_terms` | `BASE TABLE` | `InnoDB` | `utf8mb4_unicode_ci` |
| `users` | `BASE TABLE` | `InnoDB` | `utf8mb4_unicode_ci` |

## Column definitions

| TABLE_NAME | ORDINAL_POSITION | COLUMN_NAME | COLUMN_TYPE | IS_NULLABLE | COLUMN_DEFAULT | EXTRA | GENERATION_EXPRESSION | CHARACTER_SET_NAME | COLLATION_NAME | DATA_TYPE |
|---|---|---|---|---|---|---|---|---|---|---|
| `academic_streams` | `1` | `id` | `int(11)` | `NO` | `NULL` | `auto_increment` | `NULL` | `NULL` | `NULL` | `int` |
| `academic_streams` | `2` | `name` | `varchar(100)` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `academic_streams` | `3` | `code` | `varchar(20)` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `academic_streams` | `4` | `description` | `text` | `YES` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `text` |
| `academic_streams` | `5` | `created_at` | `timestamp` | `NO` | `current_timestamp()` | `` | `NULL` | `NULL` | `NULL` | `timestamp` |
| `instructors` | `1` | `id` | `int(11)` | `NO` | `NULL` | `auto_increment` | `NULL` | `NULL` | `NULL` | `int` |
| `instructors` | `2` | `user_id` | `int(11)` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `instructors` | `3` | `employee_id` | `varchar(50)` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `instructors` | `4` | `first_name` | `varchar(100)` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `instructors` | `5` | `last_name` | `varchar(100)` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `instructors` | `6` | `department_id` | `int(11)` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `instructors` | `7` | `academic_stream_id` | `int(11)` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `instructors` | `8` | `designation` | `varchar(100)` | `YES` | `'Lecturer'` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `instructors` | `9` | `max_weekly_hours` | `decimal(5,2)` | `YES` | `40.00` | `` | `NULL` | `NULL` | `NULL` | `decimal` |
| `instructors` | `10` | `status` | `enum('active','on_leave','inactive')` | `YES` | `'active'` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `enum` |
| `instructors` | `11` | `created_at` | `timestamp` | `NO` | `current_timestamp()` | `` | `NULL` | `NULL` | `NULL` | `timestamp` |
| `instructors` | `12` | `updated_at` | `timestamp` | `NO` | `current_timestamp()` | `on update current_timestamp()` | `NULL` | `NULL` | `NULL` | `timestamp` |
| `timetables` | `1` | `id` | `int(11)` | `NO` | `NULL` | `auto_increment` | `NULL` | `NULL` | `NULL` | `int` |
| `timetables` | `2` | `requirement_id` | `int(11)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `timetables` | `3` | `subject_name` | `varchar(100)` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `timetables` | `4` | `course` | `varchar(10)` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `timetables` | `5` | `day_name` | `varchar(20)` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `timetables` | `6` | `start_time` | `time` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `time` |
| `timetables` | `7` | `end_time` | `time` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `time` |
| `timetables` | `8` | `room` | `varchar(50)` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `timetables` | `9` | `semester` | `varchar(20)` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `timetables` | `10` | `academic_year` | `int(11)` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `timetable_requirements` | `1` | `id` | `int(11)` | `NO` | `NULL` | `auto_increment` | `NULL` | `NULL` | `NULL` | `int` |
| `timetable_requirements` | `2` | `day_of_week` | `enum('Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday')` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `enum` |
| `timetable_requirements` | `3` | `start_time` | `time` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `time` |
| `timetable_requirements` | `4` | `end_time` | `time` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `time` |
| `timetable_requirements` | `5` | `subject` | `varchar(150)` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `timetable_requirements` | `6` | `location` | `varchar(100)` | `YES` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `timetable_requirements` | `7` | `academic_stream_id` | `int(11)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `timetable_requirements` | `8` | `student_year` | `tinyint(1)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `tinyint` |
| `timetable_requirements` | `9` | `required_instructors` | `int(11)` | `NO` | `1` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `timetable_requirements` | `10` | `semester` | `varchar(20)` | `YES` | `'Semester 1'` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `timetable_requirements` | `11` | `academic_year` | `varchar(10)` | `YES` | `'2025/2026'` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `timetable_requirements` | `12` | `status` | `enum('Open','Partially Staffed','Fully Staffed')` | `YES` | `'Open'` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `enum` |
| `timetable_requirements` | `13` | `created_by` | `int(11)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `timetable_requirements` | `14` | `created_at` | `timestamp` | `NO` | `current_timestamp()` | `` | `NULL` | `NULL` | `NULL` | `timestamp` |
| `timetable_settings` | `1` | `id` | `int(11)` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `timetable_settings` | `2` | `active_semester` | `varchar(20)` | `YES` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_general_ci` | `varchar` |
| `timetable_slots` | `1` | `id` | `int(11)` | `NO` | `NULL` | `auto_increment` | `NULL` | `NULL` | `NULL` | `int` |
| `timetable_slots` | `2` | `instructor_id` | `int(11)` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `timetable_slots` | `3` | `requirement_id` | `int(11)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `timetable_slots` | `4` | `day_of_week` | `enum('Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday')` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `enum` |
| `timetable_slots` | `5` | `start_time` | `time` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `time` |
| `timetable_slots` | `6` | `end_time` | `time` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `time` |
| `timetable_slots` | `7` | `subject` | `varchar(150)` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `timetable_slots` | `8` | `location` | `varchar(100)` | `YES` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `timetable_slots` | `9` | `semester` | `varchar(20)` | `YES` | `'Semester 1'` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `timetable_slots` | `10` | `academic_year` | `varchar(10)` | `YES` | `'2025/2026'` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `timetable_slots` | `11` | `auto_assigned` | `tinyint(1)` | `YES` | `0` | `` | `NULL` | `NULL` | `NULL` | `tinyint` |
| `timetable_slots` | `12` | `assigned_by` | `int(11)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `timetable_slots` | `13` | `created_at` | `timestamp` | `NO` | `current_timestamp()` | `` | `NULL` | `NULL` | `NULL` | `timestamp` |
| `ucsc_activity_allocations` | `1` | `id` | `bigint(20) unsigned` | `NO` | `NULL` | `auto_increment` | `NULL` | `NULL` | `NULL` | `bigint` |
| `ucsc_activity_allocations` | `2` | `term_id` | `bigint(20) unsigned` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `bigint` |
| `ucsc_activity_allocations` | `3` | `offering_id` | `bigint(20) unsigned` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `bigint` |
| `ucsc_activity_allocations` | `4` | `instructor_id` | `int(11)` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `ucsc_activity_allocations` | `5` | `category` | `varchar(24)` | `NO` | `NULL` | `` | `NULL` | `ascii` | `ascii_bin` | `varchar` |
| `ucsc_activity_allocations` | `6` | `occurrence_key` | `varchar(64)` | `NO` | `NULL` | `` | `NULL` | `ascii` | `ascii_bin` | `varchar` |
| `ucsc_activity_allocations` | `7` | `lecture_mode` | `varchar(10)` | `YES` | `NULL` | `` | `NULL` | `ascii` | `ascii_bin` | `varchar` |
| `ucsc_activity_allocations` | `8` | `lecture_fraction` | `decimal(9,8)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `decimal` |
| `ucsc_activity_allocations` | `9` | `lecture_literal_hours` | `decimal(18,6)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `decimal` |
| `ucsc_activity_allocations` | `10` | `manual_retained` | `tinyint(3) unsigned` | `NO` | `0` | `` | `NULL` | `NULL` | `NULL` | `tinyint` |
| `ucsc_activity_allocations` | `11` | `origin` | `varchar(16)` | `NO` | `'legacy_unknown'` | `` | `NULL` | `ascii` | `ascii_bin` | `varchar` |
| `ucsc_activity_allocations` | `12` | `source_ref` | `varchar(64)` | `YES` | `NULL` | `` | `NULL` | `ascii` | `ascii_bin` | `varchar` |
| `ucsc_course_offerings` | `1` | `id` | `bigint(20) unsigned` | `NO` | `NULL` | `auto_increment` | `NULL` | `NULL` | `NULL` | `bigint` |
| `ucsc_course_offerings` | `2` | `term_id` | `bigint(20) unsigned` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `bigint` |
| `ucsc_course_offerings` | `3` | `offering_key` | `varchar(64)` | `NO` | `NULL` | `` | `NULL` | `ascii` | `ascii_bin` | `varchar` |
| `ucsc_course_offerings` | `4` | `course_code` | `varchar(64)` | `YES` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `ucsc_course_offerings` | `5` | `title` | `varchar(200)` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `ucsc_course_offerings` | `6` | `weekly_lecture_hours` | `decimal(12,6)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `decimal` |
| `ucsc_course_offerings` | `7` | `weekly_coursework_hours` | `decimal(12,6)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `decimal` |
| `ucsc_course_offerings` | `8` | `student_count` | `int(10) unsigned` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `ucsc_course_offerings` | `9` | `lecture_semester_override` | `decimal(18,6)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `decimal` |
| `ucsc_course_offerings` | `10` | `coursework_semester_override` | `decimal(18,6)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `decimal` |
| `ucsc_course_offerings` | `11` | `marking_semester_override` | `decimal(18,6)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `decimal` |
| `ucsc_course_offerings` | `12` | `source_row` | `smallint(5) unsigned` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `smallint` |
| `ucsc_term_roster` | `1` | `term_id` | `bigint(20) unsigned` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `bigint` |
| `ucsc_term_roster` | `2` | `instructor_id` | `int(11)` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `ucsc_term_roster` | `3` | `coverage` | `varchar(12)` | `NO` | `'pending'` | `` | `NULL` | `ascii` | `ascii_bin` | `varchar` |
| `ucsc_term_roster` | `4` | `confirmed_by` | `int(11)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `ucsc_term_roster` | `5` | `confirmed_at` | `datetime(6)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `datetime` |
| `ucsc_timetable_links` | `1` | `requirement_id` | `int(11)` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `ucsc_timetable_links` | `2` | `offering_id` | `bigint(20) unsigned` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `bigint` |
| `ucsc_timetable_links` | `3` | `category` | `varchar(24)` | `NO` | `NULL` | `` | `NULL` | `ascii` | `ascii_bin` | `varchar` |
| `ucsc_timetable_links` | `4` | `occurrence_key` | `varchar(64)` | `NO` | `NULL` | `` | `NULL` | `ascii` | `ascii_bin` | `varchar` |
| `ucsc_timetable_links` | `5` | `linked_by` | `int(11)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `ucsc_timetable_links` | `6` | `linked_at` | `datetime(6)` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `datetime` |
| `ucsc_workload_events` | `1` | `id` | `bigint(20) unsigned` | `NO` | `NULL` | `auto_increment` | `NULL` | `NULL` | `NULL` | `bigint` |
| `ucsc_workload_events` | `2` | `term_id` | `bigint(20) unsigned` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `bigint` |
| `ucsc_workload_events` | `3` | `actor_user_id` | `int(11)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `ucsc_workload_events` | `4` | `entity_type` | `varchar(24)` | `NO` | `NULL` | `` | `NULL` | `ascii` | `ascii_bin` | `varchar` |
| `ucsc_workload_events` | `5` | `entity_id` | `bigint(20) unsigned` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `bigint` |
| `ucsc_workload_events` | `6` | `action` | `varchar(24)` | `NO` | `NULL` | `` | `NULL` | `ascii` | `ascii_bin` | `varchar` |
| `ucsc_workload_events` | `7` | `reason` | `varchar(500)` | `YES` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `ucsc_workload_events` | `8` | `before_values` | `longtext` | `YES` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_bin` | `longtext` |
| `ucsc_workload_events` | `9` | `after_values` | `longtext` | `YES` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_bin` | `longtext` |
| `ucsc_workload_events` | `10` | `occurred_at` | `datetime(6)` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `datetime` |
| `ucsc_workload_terms` | `1` | `id` | `bigint(20) unsigned` | `NO` | `NULL` | `auto_increment` | `NULL` | `NULL` | `NULL` | `bigint` |
| `ucsc_workload_terms` | `2` | `academic_year` | `varchar(9)` | `NO` | `NULL` | `` | `NULL` | `ascii` | `ascii_bin` | `varchar` |
| `ucsc_workload_terms` | `3` | `semester` | `smallint(5) unsigned` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `smallint` |
| `ucsc_workload_terms` | `4` | `revision` | `smallint(5) unsigned` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `smallint` |
| `ucsc_workload_terms` | `5` | `status` | `varchar(12)` | `NO` | `'draft'` | `` | `NULL` | `ascii` | `ascii_bin` | `varchar` |
| `ucsc_workload_terms` | `6` | `formula_version` | `varchar(32)` | `NO` | `NULL` | `` | `NULL` | `ascii` | `ascii_bin` | `varchar` |
| `ucsc_workload_terms` | `7` | `predecessor_id` | `bigint(20) unsigned` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `bigint` |
| `ucsc_workload_terms` | `8` | `source_sha256` | `char(64)` | `YES` | `NULL` | `` | `NULL` | `ascii` | `ascii_bin` | `char` |
| `ucsc_workload_terms` | `9` | `source_policy` | `varchar(24)` | `NO` | `NULL` | `` | `NULL` | `ascii` | `ascii_bin` | `varchar` |
| `ucsc_workload_terms` | `10` | `review_note` | `varchar(500)` | `YES` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `ucsc_workload_terms` | `11` | `created_by` | `int(11)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `ucsc_workload_terms` | `12` | `published_by` | `int(11)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `ucsc_workload_terms` | `13` | `created_at` | `datetime(6)` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `datetime` |
| `ucsc_workload_terms` | `14` | `published_at` | `datetime(6)` | `YES` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `datetime` |
| `ucsc_workload_terms` | `15` | `current_publication_marker` | `tinyint(3) unsigned` | `YES` | `NULL` | `STORED GENERATED` | `case when `status` = 'published' then 1 else NULL end` | `NULL` | `NULL` | `tinyint` |
| `users` | `1` | `id` | `int(11)` | `NO` | `NULL` | `auto_increment` | `NULL` | `NULL` | `NULL` | `int` |
| `users` | `2` | `username` | `varchar(50)` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `users` | `3` | `email` | `varchar(100)` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `users` | `4` | `password` | `varchar(255)` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `users` | `5` | `full_name` | `varchar(150)` | `NO` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `users` | `6` | `role_id` | `int(11)` | `NO` | `NULL` | `` | `NULL` | `NULL` | `NULL` | `int` |
| `users` | `7` | `status` | `enum('active','inactive','suspended')` | `YES` | `'active'` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `enum` |
| `users` | `8` | `phone` | `varchar(20)` | `YES` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `users` | `9` | `avatar_url` | `varchar(255)` | `YES` | `NULL` | `` | `NULL` | `utf8mb4` | `utf8mb4_unicode_ci` | `varchar` |
| `users` | `10` | `created_at` | `timestamp` | `NO` | `current_timestamp()` | `` | `NULL` | `NULL` | `NULL` | `timestamp` |
| `users` | `11` | `updated_at` | `timestamp` | `NO` | `current_timestamp()` | `on update current_timestamp()` | `NULL` | `NULL` | `NULL` | `timestamp` |

## Indexes

| TABLE_NAME | INDEX_NAME | NON_UNIQUE | SEQ_IN_INDEX | COLUMN_NAME | COLLATION | SUB_PART | NULLABLE | INDEX_TYPE | EXPRESSION |
|---|---|---|---|---|---|---|---|---|---|
| `academic_streams` | `code` | `0` | `1` | `code` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `academic_streams` | `PRIMARY` | `0` | `1` | `id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `instructors` | `academic_stream_id` | `1` | `1` | `academic_stream_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `instructors` | `department_id` | `1` | `1` | `department_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `instructors` | `employee_id` | `0` | `1` | `employee_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `instructors` | `idx_instructors_user` | `1` | `1` | `user_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `instructors` | `PRIMARY` | `0` | `1` | `id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `instructors` | `user_id` | `0` | `1` | `user_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `timetables` | `PRIMARY` | `0` | `1` | `id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `timetables` | `timetables_requirement_fk` | `1` | `1` | `requirement_id` | `A` | `NULL` | `YES` | `BTREE` | `NULL` |
| `timetable_requirements` | `academic_stream_id` | `1` | `1` | `academic_stream_id` | `A` | `NULL` | `YES` | `BTREE` | `NULL` |
| `timetable_requirements` | `created_by` | `1` | `1` | `created_by` | `A` | `NULL` | `YES` | `BTREE` | `NULL` |
| `timetable_requirements` | `PRIMARY` | `0` | `1` | `id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `timetable_settings` | `PRIMARY` | `0` | `1` | `id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `timetable_slots` | `assigned_by` | `1` | `1` | `assigned_by` | `A` | `NULL` | `YES` | `BTREE` | `NULL` |
| `timetable_slots` | `instructor_id` | `1` | `1` | `instructor_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `timetable_slots` | `PRIMARY` | `0` | `1` | `id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `timetable_slots` | `requirement_id` | `1` | `1` | `requirement_id` | `A` | `NULL` | `YES` | `BTREE` | `NULL` |
| `ucsc_activity_allocations` | `ix_ucsc_allocation_instructor` | `1` | `1` | `instructor_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_activity_allocations` | `ix_ucsc_allocation_instructor` | `1` | `2` | `offering_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_activity_allocations` | `ix_ucsc_allocation_offering` | `1` | `1` | `term_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_activity_allocations` | `ix_ucsc_allocation_offering` | `1` | `2` | `offering_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_activity_allocations` | `ix_ucsc_allocation_roster` | `1` | `1` | `term_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_activity_allocations` | `ix_ucsc_allocation_roster` | `1` | `2` | `instructor_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_activity_allocations` | `ix_ucsc_allocation_roster` | `1` | `3` | `offering_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_activity_allocations` | `PRIMARY` | `0` | `1` | `id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_activity_allocations` | `uq_ucsc_allocation_identity` | `0` | `1` | `offering_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_activity_allocations` | `uq_ucsc_allocation_identity` | `0` | `2` | `category` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_activity_allocations` | `uq_ucsc_allocation_identity` | `0` | `3` | `occurrence_key` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_activity_allocations` | `uq_ucsc_allocation_identity` | `0` | `4` | `instructor_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_course_offerings` | `ix_ucsc_offering_code` | `1` | `1` | `term_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_course_offerings` | `ix_ucsc_offering_code` | `1` | `2` | `course_code` | `A` | `NULL` | `YES` | `BTREE` | `NULL` |
| `ucsc_course_offerings` | `PRIMARY` | `0` | `1` | `id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_course_offerings` | `uq_ucsc_offering_key` | `0` | `1` | `term_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_course_offerings` | `uq_ucsc_offering_key` | `0` | `2` | `offering_key` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_course_offerings` | `uq_ucsc_offering_source` | `0` | `1` | `term_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_course_offerings` | `uq_ucsc_offering_source` | `0` | `2` | `source_row` | `A` | `NULL` | `YES` | `BTREE` | `NULL` |
| `ucsc_course_offerings` | `uq_ucsc_offering_term_id` | `0` | `1` | `term_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_course_offerings` | `uq_ucsc_offering_term_id` | `0` | `2` | `id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_term_roster` | `ix_ucsc_roster_confirmer` | `1` | `1` | `confirmed_by` | `A` | `NULL` | `YES` | `BTREE` | `NULL` |
| `ucsc_term_roster` | `ix_ucsc_roster_instructor` | `1` | `1` | `instructor_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_term_roster` | `ix_ucsc_roster_instructor` | `1` | `2` | `term_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_term_roster` | `PRIMARY` | `0` | `1` | `term_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_term_roster` | `PRIMARY` | `0` | `2` | `instructor_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_timetable_links` | `ix_ucsc_link_actor` | `1` | `1` | `linked_by` | `A` | `NULL` | `YES` | `BTREE` | `NULL` |
| `ucsc_timetable_links` | `ix_ucsc_link_occurrence` | `1` | `1` | `offering_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_timetable_links` | `ix_ucsc_link_occurrence` | `1` | `2` | `category` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_timetable_links` | `ix_ucsc_link_occurrence` | `1` | `3` | `occurrence_key` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_timetable_links` | `PRIMARY` | `0` | `1` | `requirement_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_events` | `ix_ucsc_event_actor` | `1` | `1` | `actor_user_id` | `A` | `NULL` | `YES` | `BTREE` | `NULL` |
| `ucsc_workload_events` | `ix_ucsc_event_entity` | `1` | `1` | `entity_type` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_events` | `ix_ucsc_event_entity` | `1` | `2` | `entity_id` | `A` | `NULL` | `YES` | `BTREE` | `NULL` |
| `ucsc_workload_events` | `ix_ucsc_event_entity` | `1` | `3` | `id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_events` | `ix_ucsc_event_term_time` | `1` | `1` | `term_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_events` | `ix_ucsc_event_term_time` | `1` | `2` | `occurred_at` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_events` | `ix_ucsc_event_term_time` | `1` | `3` | `id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_events` | `PRIMARY` | `0` | `1` | `id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `ix_ucsc_term_creator` | `1` | `1` | `created_by` | `A` | `NULL` | `YES` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `ix_ucsc_term_predecessor` | `1` | `1` | `academic_year` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `ix_ucsc_term_predecessor` | `1` | `2` | `semester` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `ix_ucsc_term_predecessor` | `1` | `3` | `predecessor_id` | `A` | `NULL` | `YES` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `ix_ucsc_term_publisher` | `1` | `1` | `published_by` | `A` | `NULL` | `YES` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `ix_ucsc_term_status` | `1` | `1` | `academic_year` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `ix_ucsc_term_status` | `1` | `2` | `semester` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `ix_ucsc_term_status` | `1` | `3` | `status` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `ix_ucsc_term_status` | `1` | `4` | `revision` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `PRIMARY` | `0` | `1` | `id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_current` | `0` | `1` | `academic_year` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_current` | `0` | `2` | `semester` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_current` | `0` | `3` | `current_publication_marker` | `A` | `NULL` | `YES` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_period_id` | `0` | `1` | `academic_year` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_period_id` | `0` | `2` | `semester` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_period_id` | `0` | `3` | `id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_revision` | `0` | `1` | `academic_year` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_revision` | `0` | `2` | `semester` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_revision` | `0` | `3` | `revision` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `users` | `email` | `0` | `1` | `email` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `users` | `idx_users_email` | `1` | `1` | `email` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `users` | `idx_users_role` | `1` | `1` | `role_id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `users` | `PRIMARY` | `0` | `1` | `id` | `A` | `NULL` | `` | `BTREE` | `NULL` |
| `users` | `username` | `0` | `1` | `username` | `A` | `NULL` | `` | `BTREE` | `NULL` |

## Key-column constraints

| TABLE_NAME | CONSTRAINT_NAME | CONSTRAINT_TYPE | COLUMN_NAME | ORDINAL_POSITION | POSITION_IN_UNIQUE_CONSTRAINT | REFERENCED_TABLE_SCHEMA | REFERENCED_TABLE_NAME | REFERENCED_COLUMN_NAME |
|---|---|---|---|---|---|---|---|---|
| `academic_streams` | `code` | `UNIQUE` | `code` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `academic_streams` | `PRIMARY` | `PRIMARY KEY` | `id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `instructors` | `employee_id` | `UNIQUE` | `employee_id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `instructors` | `instructors_ibfk_1` | `FOREIGN KEY` | `user_id` | `1` | `1` | `ucsc_workload_disposable_42` | `users` | `id` |
| `instructors` | `instructors_ibfk_2` | `FOREIGN KEY` | `department_id` | `1` | `1` | `ucsc_workload_disposable_42` | `departments` | `id` |
| `instructors` | `instructors_ibfk_3` | `FOREIGN KEY` | `academic_stream_id` | `1` | `1` | `ucsc_workload_disposable_42` | `academic_streams` | `id` |
| `instructors` | `PRIMARY` | `PRIMARY KEY` | `id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `instructors` | `user_id` | `UNIQUE` | `user_id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `timetables` | `PRIMARY` | `PRIMARY KEY` | `id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `timetables` | `timetables_requirement_fk` | `FOREIGN KEY` | `requirement_id` | `1` | `1` | `ucsc_workload_disposable_42` | `timetable_requirements` | `id` |
| `timetable_requirements` | `PRIMARY` | `PRIMARY KEY` | `id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `timetable_requirements` | `timetable_requirements_ibfk_1` | `FOREIGN KEY` | `academic_stream_id` | `1` | `1` | `ucsc_workload_disposable_42` | `academic_streams` | `id` |
| `timetable_requirements` | `timetable_requirements_ibfk_2` | `FOREIGN KEY` | `created_by` | `1` | `1` | `ucsc_workload_disposable_42` | `users` | `id` |
| `timetable_settings` | `PRIMARY` | `PRIMARY KEY` | `id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `timetable_slots` | `PRIMARY` | `PRIMARY KEY` | `id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `timetable_slots` | `timetable_slots_ibfk_1` | `FOREIGN KEY` | `instructor_id` | `1` | `1` | `ucsc_workload_disposable_42` | `instructors` | `id` |
| `timetable_slots` | `timetable_slots_ibfk_2` | `FOREIGN KEY` | `requirement_id` | `1` | `1` | `ucsc_workload_disposable_42` | `timetable_requirements` | `id` |
| `timetable_slots` | `timetable_slots_ibfk_3` | `FOREIGN KEY` | `assigned_by` | `1` | `1` | `ucsc_workload_disposable_42` | `users` | `id` |
| `ucsc_activity_allocations` | `fk_ucsc_allocation_offering` | `FOREIGN KEY` | `term_id` | `1` | `1` | `ucsc_workload_disposable_42` | `ucsc_course_offerings` | `term_id` |
| `ucsc_activity_allocations` | `fk_ucsc_allocation_offering` | `FOREIGN KEY` | `offering_id` | `2` | `2` | `ucsc_workload_disposable_42` | `ucsc_course_offerings` | `id` |
| `ucsc_activity_allocations` | `fk_ucsc_allocation_roster` | `FOREIGN KEY` | `term_id` | `1` | `1` | `ucsc_workload_disposable_42` | `ucsc_term_roster` | `term_id` |
| `ucsc_activity_allocations` | `fk_ucsc_allocation_roster` | `FOREIGN KEY` | `instructor_id` | `2` | `2` | `ucsc_workload_disposable_42` | `ucsc_term_roster` | `instructor_id` |
| `ucsc_activity_allocations` | `PRIMARY` | `PRIMARY KEY` | `id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_activity_allocations` | `uq_ucsc_allocation_identity` | `UNIQUE` | `offering_id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_activity_allocations` | `uq_ucsc_allocation_identity` | `UNIQUE` | `category` | `2` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_activity_allocations` | `uq_ucsc_allocation_identity` | `UNIQUE` | `occurrence_key` | `3` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_activity_allocations` | `uq_ucsc_allocation_identity` | `UNIQUE` | `instructor_id` | `4` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_course_offerings` | `fk_ucsc_offering_term` | `FOREIGN KEY` | `term_id` | `1` | `1` | `ucsc_workload_disposable_42` | `ucsc_workload_terms` | `id` |
| `ucsc_course_offerings` | `PRIMARY` | `PRIMARY KEY` | `id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_course_offerings` | `uq_ucsc_offering_key` | `UNIQUE` | `term_id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_course_offerings` | `uq_ucsc_offering_key` | `UNIQUE` | `offering_key` | `2` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_course_offerings` | `uq_ucsc_offering_source` | `UNIQUE` | `term_id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_course_offerings` | `uq_ucsc_offering_source` | `UNIQUE` | `source_row` | `2` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_course_offerings` | `uq_ucsc_offering_term_id` | `UNIQUE` | `term_id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_course_offerings` | `uq_ucsc_offering_term_id` | `UNIQUE` | `id` | `2` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_term_roster` | `fk_ucsc_roster_confirmer` | `FOREIGN KEY` | `confirmed_by` | `1` | `1` | `ucsc_workload_disposable_42` | `users` | `id` |
| `ucsc_term_roster` | `fk_ucsc_roster_instructor` | `FOREIGN KEY` | `instructor_id` | `1` | `1` | `ucsc_workload_disposable_42` | `instructors` | `id` |
| `ucsc_term_roster` | `fk_ucsc_roster_term` | `FOREIGN KEY` | `term_id` | `1` | `1` | `ucsc_workload_disposable_42` | `ucsc_workload_terms` | `id` |
| `ucsc_term_roster` | `PRIMARY` | `PRIMARY KEY` | `term_id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_term_roster` | `PRIMARY` | `PRIMARY KEY` | `instructor_id` | `2` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_timetable_links` | `fk_ucsc_link_actor` | `FOREIGN KEY` | `linked_by` | `1` | `1` | `ucsc_workload_disposable_42` | `users` | `id` |
| `ucsc_timetable_links` | `fk_ucsc_link_offering` | `FOREIGN KEY` | `offering_id` | `1` | `1` | `ucsc_workload_disposable_42` | `ucsc_course_offerings` | `id` |
| `ucsc_timetable_links` | `fk_ucsc_link_requirement` | `FOREIGN KEY` | `requirement_id` | `1` | `1` | `ucsc_workload_disposable_42` | `timetable_requirements` | `id` |
| `ucsc_timetable_links` | `PRIMARY` | `PRIMARY KEY` | `requirement_id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_workload_events` | `fk_ucsc_event_actor` | `FOREIGN KEY` | `actor_user_id` | `1` | `1` | `ucsc_workload_disposable_42` | `users` | `id` |
| `ucsc_workload_events` | `fk_ucsc_event_term` | `FOREIGN KEY` | `term_id` | `1` | `1` | `ucsc_workload_disposable_42` | `ucsc_workload_terms` | `id` |
| `ucsc_workload_events` | `PRIMARY` | `PRIMARY KEY` | `id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_workload_terms` | `fk_ucsc_term_creator` | `FOREIGN KEY` | `created_by` | `1` | `1` | `ucsc_workload_disposable_42` | `users` | `id` |
| `ucsc_workload_terms` | `fk_ucsc_term_predecessor` | `FOREIGN KEY` | `academic_year` | `1` | `1` | `ucsc_workload_disposable_42` | `ucsc_workload_terms` | `academic_year` |
| `ucsc_workload_terms` | `fk_ucsc_term_predecessor` | `FOREIGN KEY` | `semester` | `2` | `2` | `ucsc_workload_disposable_42` | `ucsc_workload_terms` | `semester` |
| `ucsc_workload_terms` | `fk_ucsc_term_predecessor` | `FOREIGN KEY` | `predecessor_id` | `3` | `3` | `ucsc_workload_disposable_42` | `ucsc_workload_terms` | `id` |
| `ucsc_workload_terms` | `fk_ucsc_term_publisher` | `FOREIGN KEY` | `published_by` | `1` | `1` | `ucsc_workload_disposable_42` | `users` | `id` |
| `ucsc_workload_terms` | `PRIMARY` | `PRIMARY KEY` | `id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_current` | `UNIQUE` | `academic_year` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_current` | `UNIQUE` | `semester` | `2` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_current` | `UNIQUE` | `current_publication_marker` | `3` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_period_id` | `UNIQUE` | `academic_year` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_period_id` | `UNIQUE` | `semester` | `2` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_period_id` | `UNIQUE` | `id` | `3` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_revision` | `UNIQUE` | `academic_year` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_revision` | `UNIQUE` | `semester` | `2` | `NULL` | `NULL` | `NULL` | `NULL` |
| `ucsc_workload_terms` | `uq_ucsc_term_revision` | `UNIQUE` | `revision` | `3` | `NULL` | `NULL` | `NULL` | `NULL` |
| `users` | `email` | `UNIQUE` | `email` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `users` | `PRIMARY` | `PRIMARY KEY` | `id` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `users` | `username` | `UNIQUE` | `username` | `1` | `NULL` | `NULL` | `NULL` | `NULL` |
| `users` | `users_ibfk_1` | `FOREIGN KEY` | `role_id` | `1` | `1` | `ucsc_workload_disposable_42` | `roles` | `id` |

## Referential actions

| CONSTRAINT_NAME | TABLE_NAME | REFERENCED_TABLE_NAME | UPDATE_RULE | DELETE_RULE |
|---|---|---|---|---|
| `instructors_ibfk_1` | `instructors` | `users` | `RESTRICT` | `CASCADE` |
| `instructors_ibfk_2` | `instructors` | `departments` | `RESTRICT` | `RESTRICT` |
| `instructors_ibfk_3` | `instructors` | `academic_streams` | `RESTRICT` | `RESTRICT` |
| `timetables_requirement_fk` | `timetables` | `timetable_requirements` | `RESTRICT` | `SET NULL` |
| `timetable_requirements_ibfk_1` | `timetable_requirements` | `academic_streams` | `RESTRICT` | `SET NULL` |
| `timetable_requirements_ibfk_2` | `timetable_requirements` | `users` | `RESTRICT` | `SET NULL` |
| `timetable_slots_ibfk_1` | `timetable_slots` | `instructors` | `RESTRICT` | `CASCADE` |
| `timetable_slots_ibfk_2` | `timetable_slots` | `timetable_requirements` | `RESTRICT` | `CASCADE` |
| `timetable_slots_ibfk_3` | `timetable_slots` | `users` | `RESTRICT` | `SET NULL` |
| `fk_ucsc_allocation_offering` | `ucsc_activity_allocations` | `ucsc_course_offerings` | `RESTRICT` | `RESTRICT` |
| `fk_ucsc_allocation_roster` | `ucsc_activity_allocations` | `ucsc_term_roster` | `RESTRICT` | `RESTRICT` |
| `fk_ucsc_offering_term` | `ucsc_course_offerings` | `ucsc_workload_terms` | `RESTRICT` | `RESTRICT` |
| `fk_ucsc_roster_confirmer` | `ucsc_term_roster` | `users` | `RESTRICT` | `SET NULL` |
| `fk_ucsc_roster_instructor` | `ucsc_term_roster` | `instructors` | `RESTRICT` | `RESTRICT` |
| `fk_ucsc_roster_term` | `ucsc_term_roster` | `ucsc_workload_terms` | `RESTRICT` | `RESTRICT` |
| `fk_ucsc_link_actor` | `ucsc_timetable_links` | `users` | `RESTRICT` | `SET NULL` |
| `fk_ucsc_link_offering` | `ucsc_timetable_links` | `ucsc_course_offerings` | `RESTRICT` | `RESTRICT` |
| `fk_ucsc_link_requirement` | `ucsc_timetable_links` | `timetable_requirements` | `RESTRICT` | `CASCADE` |
| `fk_ucsc_event_actor` | `ucsc_workload_events` | `users` | `RESTRICT` | `SET NULL` |
| `fk_ucsc_event_term` | `ucsc_workload_events` | `ucsc_workload_terms` | `RESTRICT` | `RESTRICT` |
| `fk_ucsc_term_creator` | `ucsc_workload_terms` | `users` | `RESTRICT` | `SET NULL` |
| `fk_ucsc_term_predecessor` | `ucsc_workload_terms` | `ucsc_workload_terms` | `RESTRICT` | `RESTRICT` |
| `fk_ucsc_term_publisher` | `ucsc_workload_terms` | `users` | `RESTRICT` | `SET NULL` |
| `users_ibfk_1` | `users` | `roles` | `RESTRICT` | `RESTRICT` |

## CHECK constraints

| TABLE_NAME | CONSTRAINT_NAME | CHECK_CLAUSE |
|---|---|---|
| `ucsc_activity_allocations` | `ck_ucsc_allocation_category` | ``category` in ('lecture','practical','tutorial','assignment_marking','lecture_coordination','project_coordination')` |
| `ucsc_activity_allocations` | `ck_ucsc_allocation_fraction` | ``lecture_fraction` is null or `lecture_fraction` between 0 and 1` |
| `ucsc_activity_allocations` | `ck_ucsc_allocation_lecture` | ``lecture_mode` is null and `lecture_fraction` is null and `lecture_literal_hours` is null or `category` = 'lecture' and `lecture_mode` is not null and (`lecture_mode` = 'full' and `lecture_literal_hours` is null or `lecture_mode` = 'fraction' and `lecture_fraction` is not null and `lecture_literal_hours` is null or `lecture_mode` = 'literal' and `lecture_literal_hours` is not null and `lecture_literal_hours` >= 0)` |
| `ucsc_activity_allocations` | `ck_ucsc_allocation_origin` | ``origin` in ('manual','imported','timetable','legacy_unknown')` |
| `ucsc_activity_allocations` | `ck_ucsc_allocation_retention` | ``manual_retained` in (0,1)` |
| `ucsc_course_offerings` | `ck_ucsc_offering_inputs` | `(`weekly_lecture_hours` is null or `weekly_lecture_hours` >= 0) and (`weekly_coursework_hours` is null or `weekly_coursework_hours` >= 0) and (`source_row` is null or `source_row` >= 1)` |
| `ucsc_course_offerings` | `ck_ucsc_offering_overrides` | `(`lecture_semester_override` is null or `lecture_semester_override` >= 0) and (`coursework_semester_override` is null or `coursework_semester_override` >= 0) and (`marking_semester_override` is null or `marking_semester_override` >= 0)` |
| `ucsc_term_roster` | `ck_ucsc_roster_coverage` | ``coverage` = 'pending' and `confirmed_at` is null or `coverage` = 'confirmed' and `confirmed_at` is not null` |
| `ucsc_timetable_links` | `ck_ucsc_link_category` | ``category` in ('lecture','practical','tutorial','assignment_marking','lecture_coordination','project_coordination')` |
| `ucsc_workload_events` | `ck_ucsc_event_after_json` | ``after_values` is null or json_valid(`after_values`) = 1` |
| `ucsc_workload_events` | `ck_ucsc_event_before_json` | ``before_values` is null or json_valid(`before_values`) = 1` |
| `ucsc_workload_terms` | `ck_ucsc_term_revision` | ``revision` >= 1` |
| `ucsc_workload_terms` | `ck_ucsc_term_state` | ``status` = 'draft' and `published_at` is null or `status` in ('published','superseded') and `published_at` is not null` |

## Triggers

_None._

## SHOW CREATE TABLE definitions

### `timetables`

```sql
CREATE TABLE `timetables` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `requirement_id` int(11) DEFAULT NULL,
  `subject_name` varchar(100) NOT NULL,
  `course` varchar(10) NOT NULL,
  `day_name` varchar(20) NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `room` varchar(50) NOT NULL,
  `semester` varchar(20) NOT NULL,
  `academic_year` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `timetables_requirement_fk` (`requirement_id`),
  CONSTRAINT `timetables_requirement_fk` FOREIGN KEY (`requirement_id`) REFERENCES `timetable_requirements` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
```

### `timetable_requirements`

```sql
CREATE TABLE `timetable_requirements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `day_of_week` enum('Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday') NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `subject` varchar(150) NOT NULL,
  `location` varchar(100) DEFAULT NULL,
  `academic_stream_id` int(11) DEFAULT NULL,
  `student_year` tinyint(1) DEFAULT NULL,
  `required_instructors` int(11) NOT NULL DEFAULT 1,
  `semester` varchar(20) DEFAULT 'Semester 1',
  `academic_year` varchar(10) DEFAULT '2025/2026',
  `status` enum('Open','Partially Staffed','Fully Staffed') DEFAULT 'Open',
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `academic_stream_id` (`academic_stream_id`),
  KEY `created_by` (`created_by`),
  CONSTRAINT `timetable_requirements_ibfk_1` FOREIGN KEY (`academic_stream_id`) REFERENCES `academic_streams` (`id`) ON DELETE SET NULL,
  CONSTRAINT `timetable_requirements_ibfk_2` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
```

### `timetable_slots`

```sql
CREATE TABLE `timetable_slots` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `instructor_id` int(11) NOT NULL,
  `requirement_id` int(11) DEFAULT NULL,
  `day_of_week` enum('Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday') NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `subject` varchar(150) NOT NULL,
  `location` varchar(100) DEFAULT NULL,
  `semester` varchar(20) DEFAULT 'Semester 1',
  `academic_year` varchar(10) DEFAULT '2025/2026',
  `auto_assigned` tinyint(1) DEFAULT 0,
  `assigned_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `instructor_id` (`instructor_id`),
  KEY `requirement_id` (`requirement_id`),
  KEY `assigned_by` (`assigned_by`),
  CONSTRAINT `timetable_slots_ibfk_1` FOREIGN KEY (`instructor_id`) REFERENCES `instructors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `timetable_slots_ibfk_2` FOREIGN KEY (`requirement_id`) REFERENCES `timetable_requirements` (`id`) ON DELETE CASCADE,
  CONSTRAINT `timetable_slots_ibfk_3` FOREIGN KEY (`assigned_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
```

### `timetable_settings`

```sql
CREATE TABLE `timetable_settings` (
  `id` int(11) NOT NULL,
  `active_semester` varchar(20) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
```

### `ucsc_workload_terms`

```sql
CREATE TABLE `ucsc_workload_terms` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `academic_year` varchar(9) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `semester` smallint(5) unsigned NOT NULL,
  `revision` smallint(5) unsigned NOT NULL,
  `status` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'draft',
  `formula_version` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `predecessor_id` bigint(20) unsigned DEFAULT NULL,
  `source_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `source_policy` varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `review_note` varchar(500) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `published_by` int(11) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `published_at` datetime(6) DEFAULT NULL,
  `current_publication_marker` tinyint(3) unsigned GENERATED ALWAYS AS (case when `status` = 'published' then 1 else NULL end) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ucsc_term_revision` (`academic_year`,`semester`,`revision`),
  UNIQUE KEY `uq_ucsc_term_period_id` (`academic_year`,`semester`,`id`),
  UNIQUE KEY `uq_ucsc_term_current` (`academic_year`,`semester`,`current_publication_marker`),
  KEY `ix_ucsc_term_predecessor` (`academic_year`,`semester`,`predecessor_id`),
  KEY `ix_ucsc_term_status` (`academic_year`,`semester`,`status`,`revision`),
  KEY `ix_ucsc_term_creator` (`created_by`),
  KEY `ix_ucsc_term_publisher` (`published_by`),
  CONSTRAINT `fk_ucsc_term_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ucsc_term_predecessor` FOREIGN KEY (`academic_year`, `semester`, `predecessor_id`) REFERENCES `ucsc_workload_terms` (`academic_year`, `semester`, `id`),
  CONSTRAINT `fk_ucsc_term_publisher` FOREIGN KEY (`published_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `ck_ucsc_term_revision` CHECK (`revision` >= 1),
  CONSTRAINT `ck_ucsc_term_state` CHECK (`status` = 'draft' and `published_at` is null or `status` in ('published','superseded') and `published_at` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
```

### `ucsc_course_offerings`

```sql
CREATE TABLE `ucsc_course_offerings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `term_id` bigint(20) unsigned NOT NULL,
  `offering_key` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `course_code` varchar(64) DEFAULT NULL,
  `title` varchar(200) NOT NULL,
  `weekly_lecture_hours` decimal(12,6) DEFAULT NULL,
  `weekly_coursework_hours` decimal(12,6) DEFAULT NULL,
  `student_count` int(10) unsigned DEFAULT NULL,
  `lecture_semester_override` decimal(18,6) DEFAULT NULL,
  `coursework_semester_override` decimal(18,6) DEFAULT NULL,
  `marking_semester_override` decimal(18,6) DEFAULT NULL,
  `source_row` smallint(5) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ucsc_offering_key` (`term_id`,`offering_key`),
  UNIQUE KEY `uq_ucsc_offering_term_id` (`term_id`,`id`),
  UNIQUE KEY `uq_ucsc_offering_source` (`term_id`,`source_row`),
  KEY `ix_ucsc_offering_code` (`term_id`,`course_code`),
  CONSTRAINT `fk_ucsc_offering_term` FOREIGN KEY (`term_id`) REFERENCES `ucsc_workload_terms` (`id`),
  CONSTRAINT `ck_ucsc_offering_inputs` CHECK ((`weekly_lecture_hours` is null or `weekly_lecture_hours` >= 0) and (`weekly_coursework_hours` is null or `weekly_coursework_hours` >= 0) and (`source_row` is null or `source_row` >= 1)),
  CONSTRAINT `ck_ucsc_offering_overrides` CHECK ((`lecture_semester_override` is null or `lecture_semester_override` >= 0) and (`coursework_semester_override` is null or `coursework_semester_override` >= 0) and (`marking_semester_override` is null or `marking_semester_override` >= 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
```

### `ucsc_term_roster`

```sql
CREATE TABLE `ucsc_term_roster` (
  `term_id` bigint(20) unsigned NOT NULL,
  `instructor_id` int(11) NOT NULL,
  `coverage` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
  `confirmed_by` int(11) DEFAULT NULL,
  `confirmed_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`term_id`,`instructor_id`),
  KEY `ix_ucsc_roster_instructor` (`instructor_id`,`term_id`),
  KEY `ix_ucsc_roster_confirmer` (`confirmed_by`),
  CONSTRAINT `fk_ucsc_roster_confirmer` FOREIGN KEY (`confirmed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ucsc_roster_instructor` FOREIGN KEY (`instructor_id`) REFERENCES `instructors` (`id`),
  CONSTRAINT `fk_ucsc_roster_term` FOREIGN KEY (`term_id`) REFERENCES `ucsc_workload_terms` (`id`),
  CONSTRAINT `ck_ucsc_roster_coverage` CHECK (`coverage` = 'pending' and `confirmed_at` is null or `coverage` = 'confirmed' and `confirmed_at` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
```

### `ucsc_activity_allocations`

```sql
CREATE TABLE `ucsc_activity_allocations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `term_id` bigint(20) unsigned NOT NULL,
  `offering_id` bigint(20) unsigned NOT NULL,
  `instructor_id` int(11) NOT NULL,
  `category` varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `occurrence_key` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `lecture_mode` varchar(10) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `lecture_fraction` decimal(9,8) DEFAULT NULL,
  `lecture_literal_hours` decimal(18,6) DEFAULT NULL,
  `manual_retained` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `origin` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'legacy_unknown',
  `source_ref` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ucsc_allocation_identity` (`offering_id`,`category`,`occurrence_key`,`instructor_id`),
  KEY `ix_ucsc_allocation_offering` (`term_id`,`offering_id`),
  KEY `ix_ucsc_allocation_roster` (`term_id`,`instructor_id`,`offering_id`),
  KEY `ix_ucsc_allocation_instructor` (`instructor_id`,`offering_id`),
  CONSTRAINT `fk_ucsc_allocation_offering` FOREIGN KEY (`term_id`, `offering_id`) REFERENCES `ucsc_course_offerings` (`term_id`, `id`),
  CONSTRAINT `fk_ucsc_allocation_roster` FOREIGN KEY (`term_id`, `instructor_id`) REFERENCES `ucsc_term_roster` (`term_id`, `instructor_id`),
  CONSTRAINT `ck_ucsc_allocation_category` CHECK (`category` in ('lecture','practical','tutorial','assignment_marking','lecture_coordination','project_coordination')),
  CONSTRAINT `ck_ucsc_allocation_retention` CHECK (`manual_retained` in (0,1)),
  CONSTRAINT `ck_ucsc_allocation_fraction` CHECK (`lecture_fraction` is null or `lecture_fraction` between 0 and 1),
  CONSTRAINT `ck_ucsc_allocation_lecture` CHECK (`lecture_mode` is null and `lecture_fraction` is null and `lecture_literal_hours` is null or `category` = 'lecture' and `lecture_mode` is not null and (`lecture_mode` = 'full' and `lecture_literal_hours` is null or `lecture_mode` = 'fraction' and `lecture_fraction` is not null and `lecture_literal_hours` is null or `lecture_mode` = 'literal' and `lecture_literal_hours` is not null and `lecture_literal_hours` >= 0)),
  CONSTRAINT `ck_ucsc_allocation_origin` CHECK (`origin` in ('manual','imported','timetable','legacy_unknown'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
```

### `ucsc_timetable_links`

```sql
CREATE TABLE `ucsc_timetable_links` (
  `requirement_id` int(11) NOT NULL,
  `offering_id` bigint(20) unsigned NOT NULL,
  `category` varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `occurrence_key` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `linked_by` int(11) DEFAULT NULL,
  `linked_at` datetime(6) NOT NULL,
  PRIMARY KEY (`requirement_id`),
  KEY `ix_ucsc_link_occurrence` (`offering_id`,`category`,`occurrence_key`),
  KEY `ix_ucsc_link_actor` (`linked_by`),
  CONSTRAINT `fk_ucsc_link_actor` FOREIGN KEY (`linked_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ucsc_link_offering` FOREIGN KEY (`offering_id`) REFERENCES `ucsc_course_offerings` (`id`),
  CONSTRAINT `fk_ucsc_link_requirement` FOREIGN KEY (`requirement_id`) REFERENCES `timetable_requirements` (`id`) ON DELETE CASCADE,
  CONSTRAINT `ck_ucsc_link_category` CHECK (`category` in ('lecture','practical','tutorial','assignment_marking','lecture_coordination','project_coordination'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
```

### `ucsc_workload_events`

```sql
CREATE TABLE `ucsc_workload_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `term_id` bigint(20) unsigned NOT NULL,
  `actor_user_id` int(11) DEFAULT NULL,
  `entity_type` varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `entity_id` bigint(20) unsigned DEFAULT NULL,
  `action` varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `reason` varchar(500) DEFAULT NULL,
  `before_values` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `after_values` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `occurred_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_ucsc_event_term_time` (`term_id`,`occurred_at`,`id`),
  KEY `ix_ucsc_event_entity` (`entity_type`,`entity_id`,`id`),
  KEY `ix_ucsc_event_actor` (`actor_user_id`),
  CONSTRAINT `fk_ucsc_event_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ucsc_event_term` FOREIGN KEY (`term_id`) REFERENCES `ucsc_workload_terms` (`id`),
  CONSTRAINT `ck_ucsc_event_before_json` CHECK (`before_values` is null or json_valid(`before_values`) = 1),
  CONSTRAINT `ck_ucsc_event_after_json` CHECK (`after_values` is null or json_valid(`after_values`) = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
```

### `users`

```sql
CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(50) NOT NULL,
  `email` varchar(100) NOT NULL,
  `password` varchar(255) NOT NULL,
  `full_name` varchar(150) NOT NULL,
  `role_id` int(11) NOT NULL,
  `status` enum('active','inactive','suspended') DEFAULT 'active',
  `phone` varchar(20) DEFAULT NULL,
  `avatar_url` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`),
  UNIQUE KEY `email` (`email`),
  KEY `idx_users_email` (`email`),
  KEY `idx_users_role` (`role_id`),
  CONSTRAINT `users_ibfk_1` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
```

### `instructors`

```sql
CREATE TABLE `instructors` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `employee_id` varchar(50) NOT NULL,
  `first_name` varchar(100) NOT NULL,
  `last_name` varchar(100) NOT NULL,
  `department_id` int(11) NOT NULL,
  `academic_stream_id` int(11) NOT NULL,
  `designation` varchar(100) DEFAULT 'Lecturer',
  `max_weekly_hours` decimal(5,2) DEFAULT 40.00,
  `status` enum('active','on_leave','inactive') DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_id` (`user_id`),
  UNIQUE KEY `employee_id` (`employee_id`),
  KEY `department_id` (`department_id`),
  KEY `academic_stream_id` (`academic_stream_id`),
  KEY `idx_instructors_user` (`user_id`),
  CONSTRAINT `instructors_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `instructors_ibfk_2` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`),
  CONSTRAINT `instructors_ibfk_3` FOREIGN KEY (`academic_stream_id`) REFERENCES `academic_streams` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
```

### `academic_streams`

```sql
CREATE TABLE `academic_streams` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `code` varchar(20) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
```

## Special column checks

- **VERIFIED:** `timetable_requirements.student_year` is present: `tinyint(1)`, nullable=`YES`, default=`NULL`.
- **VERIFIED:** `timetable_requirements.finalized` is absent from visible column metadata.
- **VERIFIED:** `timetables.requirement_id` is present: `int(11)`, nullable=`YES`, default=`NULL`.

**Scope limitation:** disposable schema only. This runtime evidence does not establish production structure. No application rows were queried.

<!-- END GENERATED DISPOSABLE RUNTIME METADATA -->
