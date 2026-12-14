# UCSC Milestone 4.3.6 — Database Testing

## Status

**Runtime testing completed successfully.** The sanitized result artifact at `/tmp/ucsc-db-test-xysqs77_/results.json` reports status `passed`, 45 passed checks, zero failed checks, and one intentionally skipped optional destructive reset. The operator executed the local runner. The result artifact was inspected without reading any database backup or confidential records.

## Environment and baseline

| Item | Result |
|---|---|
| Repository | `feature/ucsc-workload-integration` at `ff350bd`. Existing SQL and milestone report files appeared as untracked baseline deliverables. This report and the new local runner are the only deliverables touched in the resumed step. |
| Client and socket | XAMPP MariaDB client and socket were the configured test path. Runtime checks passed for the authenticated restricted connection, isolation, endpoint metadata and selected disposable database. No credentials are recorded here. |
| Authorized target | `ucsc_workload_disposable_42` only for migration, writes, tests and recovery. `smart_instructor_system` is excluded from those operations. A connection attempt selecting the working schema as the restricted user is permitted only as a no-data access denial check. |
| Backups | The full backup and structure-only export are reported complete. Their files were checked for existence only. No records, backup content or hash were read by this session. The operator recorded the full backup checksum earlier. |
| Baseline and migration | Runtime checks passed for the pre-migration verifier, recoverable structure-only baseline, migration batch, post-migration verifier, unchanged operational metadata and row counts, and all listed synthetic constraint and migration-safety cases. |

## Run from the repository root

Use a local Ubuntu terminal and the existing restricted account. Wait for review approval before running this command because it applies the migration and executes synthetic tests.

```bash
python3 scripts/ucsc_database_test.py
```

The runner prompts once through the terminal and passes the password through an anonymous Linux file descriptor with mode 600. It has no backing file path and is released when the relevant processes close it. The client reads only that option source, uses a fixed socket, schema and username, and runs in batch mode with reconnect and local infile disabled. No password enters command arguments, the client environment, output artifacts or tracked files. Grant text and SQL client stderr are captured in memory. Output records only approved privilege names, checks, numeric errors and sanitized metadata. It cannot use root.

The runner verifies the authenticated identity, socket, server version, port and session flags. It verifies the exact grant scope and probes the working database only by requesting schema selection as the restricted user, expecting error 1044. Any unexpected identity, scope or denial result stops the run before writes. It requires an empty disposable schema with 27 tables, 39 FKs and all five expected legacy structures. It records the verified table definitions, exact row counts and a recoverable structure-only SQL artifact before the migration.

Run during an exclusive test window. Safety tests use scratch tables/views and temporarily rename the verified empty timetable parent, then reinstate it. Before applying the migration, they rehearse partial-state recovery by removing only the explicitly created scratch object and comparing the resulting schema and row counts to the captured baseline. A migration failure or unexpected SQL error stops the run and is reported. Any established test fixture cleanup is scoped to the disposable schema, and no automatic recovery or retry follows a failed migration.

Ordinary fixture batches end with ROLLBACK. Expected failures also roll back when the client closes. Two separate sessions intentionally commit one synthetic publication to exercise the unique-key race. Its narrowly scoped cleanup and the final all-table count check verify that no fixture rows remain. Normal rollback is checked against schema metadata and a transaction containing academic records.

By default a successful run keeps the six empty academic tables. To also restore the pre-migration structure-only state, start from the empty baseline and use:

```bash
python3 scripts/ucsc_database_test.py --reset
```

This option offers a final typed confirmation of `ucsc_workload_disposable_42` before dropping only the six empty academic tables in reverse dependency order. It reauthenticates and rechecks the empty verified state before the first DROP. It compares the resulting metadata and exact counts against the original captured baseline. It preserves the 27 legacy tables in place. Physical reimport of the 27 legacy tables and restoration of the confidential full backup remain separate exercises. A run on an already migrated schema stops at preflight.

The run prints a private `/tmp/ucsc-db-test-…/results.json` path and records the path's sibling `baseline-structure.sql` hash in the report. The directory is private, and neither artifact contains credentials or operational data rows. Treat baseline DDL as internal. A stopped report preserves prior checks and the sanitized stop reason. Inspect it before deciding on any manual recovery.
## Runtime results and acceptance

The sanitized runtime result confirms 45 passed, zero failed and one skipped check. The check names below identify the executed areas; the artifact does not contain raw instructor or operational record data.

| Check | Expected | Actual in this session |
|---|---|---|
| Restricted account and isolation | Exact test identity, disposable-only grants, working-schema denial | Passed |
| Pre-migration verification and baseline | Target/environment, parent tables, enforcement flags, legacy structure, absent academic inventory and recoverable baseline | Passed |
| Migration and post-migration verification | Migration completed; expected schema manifest, academic inventory and unchanged operational metadata/row counts verified | Passed |
| Synthetic constraints and migration guards | Positive/negative FK, roster, allocation, lecture mode, override, JSON, history, deletion, uniqueness and preflight rejection cases | Passed |
| Normal rollback behavior | Academic schema and synthetic fixture records preserved by data-preserving rollback procedure | Passed |
| Partial recovery | Partial-state rehearsal restored the structure-only baseline | Passed |
| Optional destructive reset | Explicit reset was not requested; no disposable-schema teardown was run | Skipped intentionally |
| Full backup restoration | Confidential full backup was not restored or read | Outstanding |
| Physical structure reimport | The baseline export was used as a recovery artifact/rehearsal; separate physical reimport of legacy structure remains outstanding | Outstanding |

## Constraint test coverage implemented in the runner

Use synthetic accounts and instructor profiles only. Confirm the selected schema at the start of every writer session and record expected and actual SQLSTATE/error codes without fixture content. Serialize baseline mutation tests and use two independent restricted sessions for the publication race.

- Insert valid offering, roster member and allocation. Reject absent parents, absent roster membership and allocations with a term that disagrees with either FK. Reject duplicate activity tuples and accept an explicit distinct occurrence.
- Accept full, fraction, literal and pending lecture rows with documented field combinations. Reject invalid modes, invalid fraction range, invalid non-lecture fields and negative hours. Verify nullable inputs remain NULL and explicit zeros remain stored as zero. These are schema checks, while workload arithmetic remains a future calculator concern.
- Accept valid same-period predecessor links and reject cross-period predecessor references. Accept drafts/historical revisions and reject a second active publication, including overlapping publication attempts in separate sessions. Verify exactly one committed current revision. Confirm no schema test substitutes for future service immutability enforcement.
- Accept NULL and valid JSON in both audit payloads. Reject malformed JSON separately in each column. Delete a synthetic user used only as an actor and confirm the audit event remains with a NULL actor. Reject deletion of a synthetic instructor retained on the roster. Delete a synthetic timetable requirement and verify only its academic link cascades, with the offering and allocation retained.
- Test baseline restoration only with the disposable structure export. Treat any partial or incompatible state as a stop-and-inspect condition before recovery. Do not send migration or destructive statements to the working schema.

The executed runner is `scripts/ucsc_database_test.py`. Its sanitized result JSON reports 45 passed, zero failed and one skipped (`Optional destructive reset`, because `--reset` was not supplied). Runtime checks include concurrent publication, all expected migration guard rejections, valid and malformed audit JSON, preservation/deletion behavior, cleanup and unchanged operational metadata/row counts. This report does not independently replay the database operations; it records the operator-executed run as represented by its sanitized result artifact. Full-backup restoration, physical legacy structure reimport and optional destructive reset remain outstanding. No Milestone 5 database migration or application integration is implied.
