# UCSC Milestone 5.1 — Calculator Hardening and Integration Layer

## Scope and files

Milestone 5.1 hardens the pure UCSC calculator and adds read-only data access and service orchestration. It does not activate publication, import data, synchronize timetable records, change recommendations, modify application pages/dashboards, or connect to a database server.

- `includes/ucsc/WorkloadCalculator.php` — pure formulas, completeness/coverage aggregation, duplicate-identity validation.
- `includes/ucsc/WorkloadRepository.php` — injected-PDO, prepared, read-only queries scoped to one selected term ID and revision.
- `includes/ucsc/WorkloadService.php` — repository/calculator orchestration and academic summaries.
- `tests/ucsc_workload_calculator_test.php` — original 32 synthetic calculator tests retained.
- `tests/ucsc_workload_integration_test.php` — synthetic SQLite repository/service contract tests.
- `docs/UCSC_MILESTONE_05_CALCULATION_ENGINE.md` — updated with external workbook review results.

## Calculator hardening

The impossible checks for `fraction` or `literal` values inside an unresolved/null-mode branch were removed. Unresolved/null lecture mode with either a contribution fraction or literal hours is now rejected as contradictory; unresolved mode with no calculated lecture values remains incomplete. A full mode accepts and validates a recorded contribution fraction but deliberately ignores it. Full/fraction modes reject literal hours; literal mode requires an explicit non-NULL amount, including explicit zero. Fraction mode requires a valid fraction. Existing `ucsc-v1` formulas and the original 32 test cases are unchanged in result.

Aggregation now exposes distinct `calculation_complete`, `coverage_complete`, `coverage_status`, `workload_state`, `known_hours`, and `known_hours_by_category` fields. The legacy `complete` field remains an alias for calculation completeness only. A pending roster member cannot appear to have zero academic workload: their category hours and total are NULL, while any computed allocated amounts remain visible as known partial values. A confirmed roster member without allocations has a confirmed zero. An empty roster produces `coverage_unavailable` and a NULL semester total. The service never infers confirmation from missing roster rows.

## Repository contract

`UcscWorkloadRepository` requires a caller-supplied `PDO` instance. It does not create a connection or load `config/db.php`. Its methods are:

- `findTermRevision(termId, revision)` — exact term ID/revision.
- `findPublishedTerm(academicYear, semester, revision)` — exact year, semester and revision, and `published` status; no latest-term fallback.
- `listCourseOfferings(termId, revision)` — offering inputs and overrides.
- `listInstructorAllocations(termId, revision, instructorId?)` — allocations for exactly that revision, optionally filtered to one existing signed-INT instructor ID.
- `listTermRoster(termId, revision)` — instructor coverage state; an empty array means coverage unavailable.
- `listTimetableActivityLinks(termId, revision)` — links through their offering's exact academic term.

All methods use prepared statements for values and SELECT only. Term/revision values are required for every collection query. Queries join to the selected term/revision; they do not read allocations across periods. A malformed stored category, lecture mode, coverage, integer, or decimal raises an exception instead of being coerced or silently omitted.

Term and academic BIGINT IDs are normalized to digit strings to avoid overflow. Existing instructor IDs are kept as identifier strings in returned data. Student counts returned as either integer or numeric string are validated against unsigned INT range and normalized to PHP integer; decimal workload values remain exact strings, preserving scale, NULL and explicit zero. The calculator rejects floats.

## Service contract and coverage behavior

`UcscWorkloadService` requires an injected `UcscWorkloadRepository` and provides:

- `getInstructorSemesterSummary(termId, revision, instructorId)`
- `getCourseWorkloadSummary(termId, revision, offeringId)`
- `getSemesterDistribution(termId, revision)`
- `getPublishedSemesterDistribution(academicYear, semester, revision)`

Every call selects one explicit revision. The service reads the formula version stored on that revision and passes it to the calculator. Unsupported versions fail explicitly. Term and course IDs outside the selected revision raise `OutOfBoundsException`. There is no cross-term aggregation or automatic “current” selection.

Instructor states are `confirmed_zero`, `confirmed`, `partial`, `incomplete`, `coverage_pending`, or `coverage_unavailable`. Calculation completeness describes only whether known allocations had sufficient valid inputs. Coverage completeness describes whether the roster has been confirmed. Known partial amounts are lower-bound/reporting values and do not become confirmed totals.

The database schema does not contain a course-level allocation-completeness marker. The service therefore labels course allocation coverage `unverified`, returns allocated amounts only as known partial values, and leaves complete category/total hours NULL. With no allocations it returns `coverage_unavailable`, not zero. This limitation needs a future approved data workflow or explicit completeness field before a course total can be certified.

The service returns only UCSC semester academic measurements. Operational weekly workload, capacity, availability, leave, replacement and conflict calculations remain separate and are not invoked.

## Automated tests

Executed using `/opt/lampp/bin/php` (XAMPP PHP 8.2.12):

```text
Calculator: 32 tests; 32 passed; 0 failed; 0 skipped
Integration: 16 tests; 16 passed; 0 failed; 0 skipped
Syntax checks: all five PHP files passed
```

The integration tests use a disposable `PDO('sqlite::memory:')` database containing synthetic rows only. They exercise exact term/revision isolation, exact published revision selection, decimal/NULL/zero preservation, student-count numeric-string normalization, invalid database value rejection, pending/confirmed/empty-roster behavior, partial known values, course-coverage uncertainty, formula version selection, and repository link/roster/allocation contracts. They did not authenticate to MariaDB, access `smart_instructor_system`, or test MariaDB-specific runtime behavior. No secure database runner was needed because these tests require no database authentication.

## External workbook review results

The supplied independent review reports rerunning the original 32 calculator tests successfully, then processing the workbook with anonymized identities: 37 instructor records and 147 allocations; all 37 activity counts matched. 36 of 37 instructor workload totals matched the source workbook. The only difference was the known assignment-marking discrepancy (183 versus 187 hours); total calculated workload was 6,412 versus the original workbook's 6,416. The reviewer reported no unexpected calculation discrepancies. These are externally performed review results supplied by the project owner, not results from this repository's new integration tests. The proposed marking correction remains pending UCSC confirmation.

## Remaining decisions and limitations

- UCSC confirmation remains required for the proposed 6,412 same-row marking interpretation versus the 6,416 literal workbook replay and for documented workbook exceptions.
- The service does not decide which course activities have been fully allocated; the schema has no per-course allocation coverage status. It intentionally reports course totals as unverified/partial.
- Roster `confirmed` means the term roster and no-allocation status have been reviewed under the accepted architecture. This application meaning is not represented as UCSC institutional policy.
- This layer does not implement database writes, publication/freeze enforcement, audit recording, spreadsheet import, timetable synchronization, roles, dashboards, recommendations, or operational workload integration.
- MariaDB SQL behavior has not been tested by this milestone. Integration tests used in-memory SQLite only. The previous disposable MariaDB runtime test is documented separately; it was not rerun.

## Milestone 6 readiness

The calculation and read-only integration contracts are ready for review as inputs to timetable synchronization. Before synchronization is implemented, confirm how multiple timetable requirements map to one academic occurrence, what identifies a course offering and term, and how users review completeness. Course-level allocation coverage must remain visibly unverified until a supported completeness workflow is approved. No Milestone 6 work is included here.
