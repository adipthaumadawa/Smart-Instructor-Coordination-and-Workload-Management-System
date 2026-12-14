# UCSC Milestone 4.3.3 — MariaDB Compatibility Corrections

## Target and prior verification

The manually verified target is **MariaDB 10.4.32 on Ubuntu XAMPP/LAMPP**, accessed successfully through phpMyAdmin. The reported database is `smart_instructor_system`, host `localhost`, port `3307`, socket `/opt/lampp/var/mysql/mysql.sock`, with foreign-key and unique checks enabled. The Ubuntu-installed MySQL 8.4.7 binaries and earlier error 1698 belong to the separate system environment. Offline invocation of `/opt/lampp/bin/mysql --no-defaults --version` reported a MariaDB 10.4.32 client. Its offline help confirmed support for batch mode, explicit defaults handling and abort-on-source-error. Neither server was contacted during this milestone. CHECK enforcement and full parent index definitions still require verification on the authorized staging connection.

| Manually verified table | Parent key and storage | Academic reference |
|---|---|---|
| `instructors` | Signed `INT(11) NOT NULL` primary key `id`, InnoDB, `utf8mb4_unicode_ci` | Roster instructor FK |
| `users` | Signed `INT(11) NOT NULL` primary key `id`, InnoDB, `utf8mb4_unicode_ci` | Nullable audit/review/link actor FKs |
| `timetable_requirements` | Signed `INT(11) NOT NULL` primary key `id`, InnoDB, `utf8mb4_unicode_ci` | Timetable link FK, cascade of the link only |

The child keys use signed INT. Differences in printed integer width do not change compatibility. Inspect the complete primary-index column order and uniqueness on staging. All five items below are verified **present** in the actual database and **absent** from the checked-in export. The migration does not touch them.

| Legacy object | Observed actual definition |
|---|---|
| `timetables.requirement_id` | `INT(11)`, nullable, default NULL |
| `timetable_requirements.student_year` | `TINYINT(1)`, nullable, default NULL |
| `leave_records.duration_type` | `ENUM('Full Day','Half Day') NOT NULL DEFAULT 'Full Day'` |
| `leave_records.half_day_session` | `ENUM('Morning','Afternoon')`, nullable, default NULL |
| `leave_task_reassignments` | Existing table. Detailed indexes and relations were outside the manual findings provided. |

## Compatibility changes

- The [migration](../database/ucsc_workload_migration.sql) retains six InnoDB tables, 14 table-level FKs, signed legacy IDs, unsigned BIGINT academic IDs and the same decimal precision, allocation identity and history behavior. The indexed current-publication marker uses MariaDB's `PERSISTENT` syntax. Its CASE expression yields 1 only for published records and NULL for drafts or superseded revisions. The unique period/marker index still prevents concurrent current publications. Nullable FKs and RESTRICT, CASCADE and SET NULL relationships are preserved. [MariaDB generated columns](https://mariadb.com/docs/server/reference/sql-statements/data-definition/create/generated-columns)
- The audit fields use nullable `LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin`, matching the MariaDB JSON alias storage and metadata representation. Two named CHECKs require SQL NULL or `JSON_VALID(...) = 1` for the respective payload. This avoids relying on version-dependent alias-generated checks or creating unnamed duplicates. Valid JSON syntax is enforced with checks enabled. Business payload shape and privacy remain application responsibilities. [MariaDB JSON type](https://mariadb.com/docs/server/reference/data-types/string-data-types/json)
- The [verifier](../database/ucsc_workload_verify.sql) replaces `JSON_TABLE()` with an inline SELECT/UNION ALL manifest. It checks definitions through MariaDB 10.4's `CHECK_CONSTRAINTS` metadata and reads `@@SESSION.check_constraint_checks` separately. It normalizes integer widths, literal default quotes and NULL representation, persistent generated metadata, and expects the physical LONGTEXT/utf8mb4_bin audit columns with both named checks. The diff flags missing, different and unexpected definitions, including extra `ucsc_` tables or views. Compare the emitted CHECK and generated expressions to the DDL before accepting a match. [MariaDB JSON_TABLE version support](https://mariadb.com/docs/server/reference/sql-functions/special-functions/json-functions/json_table) · [MariaDB 10.4.32 metadata source](https://github.com/MariaDB/server/blob/mariadb-10.4.32/sql/sql_show.cc#L9530-L9540) · [MariaDB column metadata](https://mariadb.com/docs/server/reference/system-tables/information-schema/information-schema-tables/information-schema-columns-table)
- Migration preflight no longer needs PREPARE or an intentionally missing metadata object. MariaDB supports the original prepared SELECT form, but a separate failed command was insufficient protection with continuing importers. The new single `BEGIN NOT ATOMIC` statement checks the explicitly supplied expected schema, allowlisted selected schema, server version, all three enforcement flags, signed parent PKs and an empty `ucsc_` namespace. Each failed guard signals before the first CREATE. All DDL is inside that same statement, so there is no later top-level CREATE for the importer to run after a guard fails. No persistent routine is installed. Successful DDL may still commit before a later DDL error. [MariaDB compound statements](https://mariadb.com/docs/server/reference/sql-statements/programmatic-compound-statements/using-compound-statements-outside-of-stored-programs) · [MariaDB SIGNAL](https://mariadb.com/docs/server/reference/sql-statements/programmatic-compound-statements/signal)
- The [rollback file](../database/ucsc_workload_rollback.sql) is unchanged. Its executable SELECT is compatible with MariaDB. Ordinary rollback preserves academic history and disables the functionality at the application level. The schema-qualified disposable teardown remains entirely commented and requires separate authorization.

Expected totals are **6 tables, 59 columns, 28 indexes including primary keys, 14 foreign keys and 12 CHECK definitions**. The last count comprises ten existing constraints and two named audit JSON checks. The expected `source_sha256` entry remains a nullable `CHAR(64)` under `ascii_bin`.

## Backup, isolated execution and failure handling

For later authorized testing, take a protected, transaction-consistent backup using the XAMPP dump client against the independently confirmed instance. Coordinate a no-DDL backup window, verify whether any tables require a separate consistency plan, record a checksum and rehearse restoration. Keep credentials out of arguments and SQL files, and keep dumps outside tracked paths. Use a sanitized structurally representative restore or synthetic records in `ucsc_workload_disposable_42` with test-only access. Verify that the restore preserves the five legacy objects and does not contain a live-target `USE` or schema-qualified write command. Keep a separate before/after record of legacy metadata and staging row counts.

The following historical example is not an approved command for current execution. The base workload migration's target allowlist includes both `smart_instructor_system` and `ucsc_workload_disposable_42`; therefore, it must remain excluded from automated and deployment execution. Any disposable use still requires separately authorized execution, preflight and recovery procedures. Production execution is blocked until a production-specific guard and deployment process are separately reviewed and approved. Disposable validation does not authorize production use.

```bash
/opt/lampp/bin/mysql --no-defaults --protocol=SOCKET \
  --socket=/opt/lampp/var/mysql/mysql.sock --batch --abort-source-on-error \
  --user=AUTHORIZED_TEST_USER --password --database=ucsc_workload_disposable_42 \
  --init-command="SET @ucsc_expected_schema = 'ucsc_workload_disposable_42'" \
  < database/ucsc_workload_migration.sql
```

Use stdin through the XAMPP client so it honors the script's `DELIMITER` directives. Do not use `--force`, paste individual CREATE statements, or use a phpMyAdmin import mode whose compound/delimiter handling has not been verified. **Do not use this base migration through automation or deployment while its allowlist includes `smart_instructor_system`.** Any future production procedure must use a separately reviewed target guard and must independently validate the server/socket, selected schema and recovery controls. The schema-name check alone cannot identify the intended instance among identically named schemas on different MariaDB servers.

On any nonzero exit, stop and rerun the read-only verifier, without retrying a subset of DDL. Capture diagnostic output and preserve existing structures and records. Recreate a disposable test schema from the verified baseline only under separate authorization. Once any academic rows exist, default to retaining the tables and history. Use a reviewed recovery plan for a populated or shared schema.

## Static validation and remaining runtime work

Static review checked DDL order, compatible key types and FK index prefixes, metadata normalization, quoted/NULL defaults, generated marker shape, scoped guards, and explicit JSON validators. The complete ordered manifest was independently reconstructed from the updated DDL and compared by entry. The verifier has seven read-only SELECT or WITH/SELECT statements. The rollback executable body remains read-only. No SQL parser or database engine executed these scripts during this milestone.

Before approval for deployment, run the normal migration and rejection paths with the exact staging client and server. Verify missing or incompatible parent, wrong/missing target, disabled FK/unique/CHECK setting, unexpected view and complete/partial rerun rejection. Inspect all 59 columns, 28 indexes, 14 FK definitions, the 12 CHECK clauses and the generated expression. Demonstrate rejection of malformed JSON separately in both payload columns and acceptance of NULL and valid JSON. Exercise publication uniqueness, same-term roster constraints, decimals and explicit zero, distinct versus duplicate occurrences, link-only cascade, deletion policies, and staged backup/recovery. Academic publication, overrides, role approvals and spreadsheet policy still require the later application service and UCSC decisions.
