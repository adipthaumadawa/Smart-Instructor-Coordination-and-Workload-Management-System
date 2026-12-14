# UCSC Milestone 5 — Centralized Academic Workload Calculation Engine

## Scope and status

This milestone adds a pure PHP calculator and a repeatable synthetic test runner. The calculator does not connect to a database, read sessions or HTTP state, render pages, or call operational scheduling/workload code. No application page, timetable, recommendation, credential, database, migration, or spreadsheet was changed. The formula version implemented is `ucsc-v1`.

Milestone 4.3.6 is recorded as complete based on the sanitized run artifact: 45 passed, zero failed and one intentionally skipped optional destructive reset. Full backup restoration and physical reimport of the legacy structure remain outstanding; the reset was not run. See the [Milestone 4.3.6 report](UCSC_MILESTONE_04_03_DATABASE_TESTING.md).

## Files

- `includes/ucsc/WorkloadCalculator.php` — standalone calculator, exact decimal arithmetic, validation and aggregation.
- `tests/ucsc_workload_calculator_test.php` — dependency-free synthetic CLI tests.

## Public contracts

`UcscWorkloadCalculator::calculateAllocation(array $offering, array $allocation, string $formulaVersion = 'ucsc-v1'): array` calculates one academic allocation. Offering fields are `weekly_lecture_hours`, `weekly_coursework_hours`, `student_count`, and nullable `lecture_semester_override`, `coursework_semester_override`, `marking_semester_override`. Allocation fields are `category`, and for lectures `lecture_mode`, `lecture_fraction`, `lecture_literal_hours`.

The result includes `formula_version`, `category`, nullable `hours`, `activity_count` (one allocation), `complete`, and `missing_inputs`. Missing inputs return `hours: null`; invalid values or an unknown formula version throw `InvalidArgumentException`. Decimal inputs must be strings or integers, never binary floating-point values.

`UcscWorkloadCalculator::summarize(array $offerings, array $allocations, array $roster, string $formulaVersion = 'ucsc-v1'): array` aggregates one term revision. Offerings are keyed by offering ID; allocations include unique `id`, `offering_id`, `instructor_id`, `category`, and `occurrence_key`, plus applicable calculator fields. Roster is keyed by instructor ID with value `confirmed` or `pending`. It returns per-instructor, per-course, and semester totals and category counts.

The DB unique identity `(offering_id, category, occurrence_key, instructor_id)` is rechecked by the pure service to prevent duplicate summation. Different occurrence keys are distinct legitimate allocations. Each allocated instructor receives full non-lecture credit. Roster members with no allocations appear as zero only when coverage is confirmed. Pending roster coverage makes the semester total unknown. Incomplete allocations make the relevant category and total unknown while retaining `known_hours` and `known_hours_by_category`; counts remain counts of recorded allocations.

Example output from one full lecture allocation: `{"formula_version":"ucsc-v1","category":"lecture","hours":"90","activity_count":1,"complete":true,"missing_inputs":[]}`. A missing weekly lecture input returns `hours: null`, `complete: false` and `missing_inputs: ["weekly_lecture_hours"]`.

## Verified formulas and dependencies

Rules are independently transcribed from the accepted [Milestone 2 workbook analysis](UCSC_MILESTONE_02_SPREADSHEET_ANALYSIS.md), which identifies the source formula cells. Teaching weeks and factors are fixed in `ucsc-v1`; this engine does not introduce configurable policy factors.

| Category / intermediate | Implemented rule | Input and unit |
|---|---|---|
| Semester lecture contact (G) | `lecture_semester_override` when non-NULL; otherwise `weekly_lecture_hours × 15` | Weekly hours → semester hours |
| Full lecture (H) | `weekly_lecture_hours × 15 × 3` (= ×45); ignores any recorded fraction | Weekly hours; fraction is not consulted |
| Fraction lecture (H) | `weekly_lecture_hours × 45 × lecture_fraction` | Weekly hours and explicit decimal contribution fraction |
| Literal lecture (H) | `lecture_literal_hours` | Explicit nonnegative semester hours, including zero |
| Practical (J) | `coursework_semester_override` when non-NULL; otherwise `weekly_coursework_hours × 15` | Weekly coursework hours → semester hours |
| Tutorial | Applicable J ×2 | Same J intermediate |
| Assignment marking (L) | `marking_semester_override` when non-NULL; otherwise Excel `ROUND((student_count / 30) × 2, 0)` | Whole student count; rounded semester hours |
| Lecture coordination | Applicable G | Same lecture-contact intermediate |
| Project coordination | Applicable G | Same lecture-contact intermediate |

The allocation's lecture mode controls only the lecture category. A recorded fraction cannot silently change a `full` calculation. `fraction` requires an explicit fraction in the schema's 0–1 range. `literal` requires a non-NULL nonnegative value. An absent/unresolved mode is an incomplete draft. For non-lecture categories, lecture-specific inputs are rejected.

Overrides use NULL as “no override” and decimal zero as an explicit override. The override replaces the intermediate at the appropriate dependency stage: G is used by both coordination categories; J is used before the tutorial multiplier; L replaces calculated marking hours. The override does not replace weekly lecture hours needed by full/fraction lecture H. No value is synthesized when required inputs are missing.

Excel ROUND behavior is half away from zero. Student counts are nonnegative integers, so marking is implemented exactly as integer arithmetic equivalent to Excel rounding; no binary float is used. Other calculations preserve exact decimal input precision and do not round. Output numbers are canonical decimal strings with insignificant trailing zeros removed. Multiplication uses decimal-string arithmetic to support the SQL DECIMAL precision without PHP integer overflow or optional extensions.

## Aggregation and measurement boundaries

The calculator produces semester academic hours and counts only. It has no weekly capacity, timetable conflict, availability, leave, replacement or operational-hours methods. These remain separate operational measures. No semester academic maximum is introduced, and academic hours are not compared to existing weekly operational limits.

Activity count equals one for each distinct academic allocation regardless of resulting zero hours. Multiple weekly timetable slots are outside the engine input and must be represented upstream by one shared academic occurrence where they belong to the same activity. This milestone does not synchronize timetable records or determine occurrence identity.

## Formula versions and workbook discrepancies

`ucsc-v1` implements the verified ordinary formulas and explicit calculation modes. The accepted literal workbook replay baseline remains 6,416 hours. The proposed same-row marking interpretation totals 6,412 and remains pending UCSC confirmation; the engine does not reproduce the workbook's erroneous cross-row references or declare the proposed correction as policy. Exact replay of historical workbook totals may require source attribution information not represented by the academic allocation schema. Preserve a historical source result/attribution record separately if UCSC requires that reproduction; do not emulate a bad cell reference in ordinary calculations.

Formula versions are allowlisted in code. Unsupported versions fail explicitly. The Milestone 5.1 service reads and passes the term's stored formula version. Historical terms should continue to be calculated with their pinned version; any future formula change requires a new version and comparison rather than silently changing old published totals.

### Independent workbook review (externally performed)

The reviewer reports rerunning all 32 supplied PHP tests successfully and processing the original workbook with anonymized identities: 37 instructor records and 147 academic allocations. All 37 activity counts matched. 36 of 37 workload totals matched; the only difference was the known marking attribution discrepancy (183 versus the workbook's 187 hours). The independently calculated total was 6,412 hours versus the workbook baseline of 6,416. No other discrepancy was reported. These are external review results supplied for this milestone; the workbook totals were not reproduced by this synthetic PHP test run. The proposed marking correction remains pending UCSC confirmation.

## Test execution and results

The tests use synthetic inputs only and do not connect to the database. They were run using the target XAMPP PHP executable, `/opt/lampp/bin/php` (PHP 8.2.12):

```text
No syntax errors detected in includes/ucsc/WorkloadCalculator.php
No syntax errors detected in tests/ucsc_workload_calculator_test.php
Tests: 32; Passed: 32; Failed: 0; Skipped: 0
```

Cases cover all six categories, full/fraction/literal/unresolved lectures, explicit zeros, missing inputs, all intermediate overrides, invalid modes/fractions/negative values, exact decimal multiplication, Excel marking boundaries (7, 8, 230), version rejection, the verified 36/27/27 lecture split, full-credit multi-instructor behavior, distinct occurrence keys, duplicate identity rejection, course and instructor aggregation, and incomplete coverage/known partial totals. The 345-hour synthetic all-six-category total matches the Milestone 2 test case. The database runtime test counts above are separately represented in the Milestone 4.3.6 report and were not rerun here.

## Known limitations and next gate

- The PDO repository and workload service are implemented in Milestone 5.1 but are not wired to user roles, reports, or timetable workflows. No live or disposable MariaDB database was contacted in Milestones 5 or 5.1.
- UCSC must resolve the 6,416 versus proposed 6,412 historical discrepancy, documented literal exceptions, period factors, allocation identity, and approval policy for overrides. The engine avoids deciding those questions by keeping overrides explicit and formula versioning strict.
- The pure calculator accepts already-resolved course offerings and allocations. Milestone 5.1 adds read-only repository/service handling for term scoping and roster coverage. Database integrity remains enforced by the schema; publication immutability, audit writes and course-level allocation completeness are not implemented here.
- Semester summary is calculated for a single supplied term/revision; callers must not combine periods or compare academic semester totals with weekly operational capacity.
- `ucsc-v1` constants remain fixed at 15 weeks, 3 total lecture hours per weekly hour, tutorial multiplier 2, and 2 marking hours per 30 students, as found in the workbook. A policy change requires a new approved formula version.

**Milestone 6 readiness:** the pure calculation contract and synthetic behavior are available for an integration layer. Before timetable synchronization, confirm the outstanding UCSC business rules that affect linkage/identity and define how a shared academic occurrence is mapped to multiple timetable requirements. Full-backup restoration and physical legacy schema reimport remain separate database recovery follow-ups and are not claimed complete here.
