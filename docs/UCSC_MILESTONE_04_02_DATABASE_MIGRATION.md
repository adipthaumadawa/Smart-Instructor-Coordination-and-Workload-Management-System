# UCSC Milestone 4.2 — Database Migration Implementation

## Scope and status

Milestone 4.2 drafted the migration against the repository export on `feature/ucsc-workload-integration` at `ff350bd`. The Ubuntu MySQL 8.4.7 tooling and error 1698 in [Milestone 4.1](UCSC_SCHEMA_PREFLIGHT.md) described the earlier system-environment probe. The repository scripts now target the XAMPP MariaDB 10.4.32 environment verified manually in Milestone 4.3. [Compatibility report](UCSC_MILESTONE_04_03_MARIADB_COMPATIBILITY.md)

| Artifact | Purpose |
|---|---|
| [Migration](../database/ucsc_workload_migration.sql) | Six additive InnoDB tables, with a fail-fast precondition gate. |
| [Verifier](../database/ucsc_workload_verify.sql) | Read-only parent and legacy inventory, structural diff and definition inspection. |
| [Rollback](../database/ucsc_workload_rollback.sql) | Executable read-only status and a commented, schema-qualified test teardown template. |

**Execution restriction:** `ucsc_workload_migration.sql` currently permits the schema names `smart_instructor_system` and `ucsc_workload_disposable_42`. Despite its explicit target check, it must remain excluded from automated and deployment execution. Use only within separately authorized disposable validation. Production execution is blocked until a production-specific guard and deployment process receive separate review and approval. Disposable validation is not production authorization.

## Final schema

All tables explicitly use InnoDB and `utf8mb4_unicode_ci`. Internal tokens and period keys use explicit ASCII binary collation. Actor fields reference signed `users.id`. The signed legacy `instructors.id` and `timetable_requirements.id` match the repository baseline. Academic FKs use unsigned BIGINT. Timestamp columns use `DATETIME(6)` and require UTC values from the future service. The migration has no seeds.

| Table | Columns and integrity |
|---|---|
| `ucsc_workload_terms` | Unsigned BIGINT PK, canonical year and semester, revision, status, formula version, optional predecessor/source SHA/review note, source policy, actor IDs and timestamps. Unique period/revision and unique period/generated current marker. A composite self-FK references a unique period/ID key. The marker is 1 for published and NULL otherwise. Status and publication timestamp must agree. Creator/publisher deletion sets the corresponding actor ID NULL. |
| `ucsc_course_offerings` | Unsigned BIGINT PK and term FK, internal offering key, optional official code, title, nullable `DECIMAL(12,6)` weekly lecture/coursework inputs, nullable unsigned INT enrolment, nullable `DECIMAL(18,6)` G/J/L overrides and optional workbook row. Unique term/offering key, term/source row and term/ID. Code search is indexed within term. NULL source rows may repeat. |
| `ucsc_term_roster` | Term/instructor composite PK, coverage, confirmer and confirmation time. Instructors with academic references cannot be hard-deleted. Pending and confirmed states differ by time recorded. Confirmation survives actor deletion via a nullable actor FK. An approved explicitly confirmed instructor with no allocations can be represented without inserting a zero allocation. |
| `ucsc_activity_allocations` | Unsigned BIGINT PK, term, offering, instructor, category, occurrence key, lecture mode, nullable `DECIMAL(9,8)` fraction and `DECIMAL(18,6)` literal, manual retention and optional safe source reference. Both the offering and instructor's roster row must belong to the selected term. The unique offering/category/occurrence/instructor key rejects duplicate staffing while allowing a distinct occurrence with the same instructor. |
| `ucsc_timetable_links` | Signed requirement PK/FK, offering, category, occurrence, actor and timestamp. Index by offering/category/occurrence for merging multiple requirements for the same academic activity. Only the link is removed by operational requirement deletion. Workload allocations, review events, course offerings and terms have no dependency on the link. |
| `ucsc_workload_events` | Unsigned BIGINT PK, term FK, nullable actor FK and entity ID, entity type, action, reason, nullable binary-collated LONGTEXT before/after JSON payloads with named validation checks and event time. Supports lookup by term/time and entity. No audit FK to a mutable allocation or operational slot. Keep raw workbook tokens and personal records out of payloads. |

~~~mermaid
erDiagram
    UCSC_WORKLOAD_TERMS o|--o{ UCSC_WORKLOAD_TERMS : same_period_predecessor
    UCSC_WORKLOAD_TERMS ||--o{ UCSC_COURSE_OFFERINGS : contains
    UCSC_WORKLOAD_TERMS ||--o{ UCSC_TERM_ROSTER : covers
    UCSC_WORKLOAD_TERMS ||--o{ UCSC_WORKLOAD_EVENTS : records
    UCSC_COURSE_OFFERINGS ||--o{ UCSC_ACTIVITY_ALLOCATIONS : same_term
    UCSC_TERM_ROSTER ||--o{ UCSC_ACTIVITY_ALLOCATIONS : same_term_instructor
    INSTRUCTORS ||--o{ UCSC_TERM_ROSTER : instructor
    UCSC_COURSE_OFFERINGS ||--o{ UCSC_TIMETABLE_LINKS : maps
    TIMETABLE_REQUIREMENTS ||--o| UCSC_TIMETABLE_LINKS : cascade_link_only
    USERS o|--o{ UCSC_WORKLOAD_EVENTS : actor
~~~

### Design changes from the architecture proposal

- Composite keys enforce period identity for the predecessor and term identity on both allocation parents. There is no redundant instructor FK on allocations because roster already references the instructor. The roster FK proves membership, while the service must confirm coverage before publication.
- The generated marker and unique index give the database the final say on competing current publications. Drafts and superseded revisions retain NULL and can coexist. Promotion must demote the current revision before promoting its successor, within one transaction.
- On MariaDB, explicit LONGTEXT with utf8mb4_bin and named JSON_VALID checks provides predictable JSON storage metadata and rejects invalid payloads. The service still validates the payload shape and privacy rules. Optional actor FKs use SET NULL. The service records the actor during authenticated changes and retains the event if account deletion is otherwise permitted.
- A lecture draft may have all three mode fields NULL. Full/explicit literal mode can retain a recorded fraction without applying it. Fraction mode needs a supplied fraction, and literal mode needs an explicit nonnegative literal including zero. Non-lecture rows carry no lecture fields. The workbook's contribution policy, correction decision and approval rules remain pending.
- Operational user deletion can be restricted indirectly through `users → instructors → ucsc_term_roster`. Later update the admin precheck to show the existing deactivate/retain option for academic history. No admin code changed in this milestone.

## Migration and verification procedure

For a later authorized test, use the [MariaDB compatibility report](UCSC_MILESTONE_04_03_MARIADB_COMPATIBILITY.md) for the backup, isolated staging and XAMPP batch procedure. The selected schema and explicit session target must match. The migration requires three compatible parents, enabled FK/unique/CHECK enforcement and an empty UCSC namespace. A guard failure exits the single compound server statement before any DDL. The client invocation also stops on errors.

After migration, expect six matching base tables and an empty diff against the manifest of **59 columns, 28 indexes including primary keys, 14 FKs and 12 CHECK definitions**. Require enforcement PASS and inspect the reported generated and CHECK expressions. Compare the pre/post legacy metadata and counts on staging. A complete matching installation is a verified skip. Preserve partial or incompatible states for review because successful DDL can persist after a later statement fails.

### Rollback

Normal rollback disables application import, publication, synchronization, academic views and ranking, then reverts application code as appropriate. Preserve academic records and audit history by default. The rollback SQL has no executable teardown. The commented DROP template is qualified to `ucsc_workload_disposable_42`, an explicitly reserved test schema name. Never execute the template on an application database or change its qualifier to one. An authorized disposable teardown requires a verified export/backup, an independently confirmed target with scoped privileges, no active writers and verification of table ownership. The reverse dependency order is events, links, allocations, roster, offerings, terms. For a partial test teardown, remove only the confirmed subset in that order. No rollbacks or backups were performed during Milestone 4.2.

## Future PHP enforcement and known limits

- Normalize year/semester, offering and occurrence keys. Validate recognized period, positive semester, supported formula version, source hash/policy, immutable rule selection, and allowed state transitions. The composite predecessor FK disallows a different period but does not enforce lower revision, prevent a cycle or prove that predecessor was the current publication.
- Require current roster completeness, dependent inputs, authorized review and transactional provenance on all overrides. Validate precision and ranges before binding decimal strings. A pending mode is valid storage for a draft only. A zero literal or intermediate override remains a valid explicit value.
- Serialize edits and publication through the term lock. Prevent academic writes once published or superseded, except the authorized status demotion of the old current revision. SQL CHECKs cannot refer to another table to enforce parent-state immutability. Restrict independent SQL writers or separately review DB-side enforcement if they are required. Validate append-only audit behavior, object ownership and UTC timestamps.
- Verify operational period compatibility before mapping timetable requirements. Reconcile draft staff and audit before link deletion; never recalculate prior publications from timetable rows. Preserve weekly scheduling caps and leave/replacement logic. No semester academic cap or official workbook correction is encoded here.
- `timetables.requirement_id`, `timetable_requirements.student_year`, `leave_records.duration_type`, `leave_records.half_day_session` and `leave_task_reassignments` remain separate legacy remediation items. They are absent from the export and were reported present in the actual XAMPP database during the manual preflight. No speculative repair scripts are included.

## Static validation and Milestone 4.3 gate

Reviewed definition order, parent/child column compatibility, unique target FK prefixes, FK supporting indexes, safe nullable actor relationships, conditional uniqueness, decimal declarations, index widths and SQL CHECK branches. The only self-reference is terms and it uses a nullable predecessor and a unique target key. Other dependencies are acyclic. The longest declared index payload is 264 bytes from term ID and utf8mb4 course code, comfortably under even a 767-byte limit. Student count and mode fraction bounds are separate from weekly capacity. The static structure and manifest checks do not establish server parsing or engine acceptance. See the MariaDB compatibility report for updated static validation and pending runtime checks.

Milestone 4.3 requires separately authorized execution on an isolated MariaDB 10.4.32 environment. Success requires all of the following.

- Database connectivity and sanitized parent/legacy metadata. Record discrepancies and the schema actually under test.
- Clean migration success, exact metadata match, correct legacy states and no changes to operational records. Verify a second direct migration invocation rejects complete state and that the verifier-based skip path succeeds. Verify rejection of views, partial tables, mismatched parents and incompatible structures without new DDL.
- Exercise positive/negative constraints for cross-term predecessor and roster keys, duplicate and distinct occurrences, generated unique publication under concurrency, missing versus zero values, lookup indexes and all lecture modes including incomplete drafts. Test actor SET NULL and protected instructor deletion. Delete an operational requirement and verify only its academic link disappears.
- Rehearse partial-DDL recovery and disposable-only teardown via backup. Keep ordinary rollback data-preserving. Document capabilities that require the future PHP publication, validation and audit service.
- Continue to gate live usage on authorized schema access, staging parity and unresolved UCSC policy approvals. Preserve the original 6,416-hour workbook baseline and separately labelled proposed 6,412-hour interpretation.
