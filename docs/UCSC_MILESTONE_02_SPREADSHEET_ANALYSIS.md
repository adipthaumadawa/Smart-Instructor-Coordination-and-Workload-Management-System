# UCSC Milestone 2 — Spreadsheet and Formula Analysis

## Findings

The workbook calculates six categories of estimated semester academic workload. It uses 15 weeks for its standard lecture and coursework calculations, applies different multipliers by activity, and attributes each listed practical, tutorial, marking or coordination allocation in full to each instructor listed for it. Lecture attribution follows a separate path. The workbook contains hard-coded exceptions and inconsistent use of lecture contribution fractions.

An independent local recalculation matched all 37 instructor-hour totals and task counts when it followed the stored formulas. Five marking formulas refer to another instructor row for the first instructor column. Using same-row attribution changes one result in this workbook, from 187 to 183 hours at `Workload Allocation!P8`. The cached result, literal formula result and proposed same-row result are documented separately.

## 1. Scope and workbook structure

Primary source is `references/WL-Original.xlsx` (SHA-256 `ceeea45744cfb2049a41d1ce865c19a90967a02f08b054710f7e63b8e1c33a06`). The integration guide was used to cross-check findings after deriving the calculations from the workbook. The Milestone 1 report provides the existing application baseline. Inspection used Python's standard library to read the local XLSX ZIP/XML, resolve shared strings and expand shared formulas. Cached numeric values were read separately from formula definitions. No Excel engine or external service was used.

| Worksheet | Visibility | Relevant cells and dependencies |
|---|---|---|
| `Workload` | Visible | A4:A60 contains course lookup keys, D4:D60 the activity labels, and E4:J60 the six instructor positions used in formulas. K1 labels a seventh position, which has no entries. The course details and lecturer-in-charge text provide context. N4:N8 counts activity rows from D4:D60. 5 formula cells. |
| `Course Workload` | Visible | A is the lookup key, C records the lecturer in charge, D contains the TAL/TI lecture attribution, E is contribution, and F:L hold the hour and enrolment inputs/outputs. There are 53 course data rows within rows 4–63, including a blank-code row and two zero-output rows with blank weekly inputs. The lecture aggregation spans rows 4–71. 198 formula cells. |
| `Workload Allocation` | Visible | C contains instructor lookup tokens. D:Q contains six hour/count pairs and two totals. All 37 records are in rows 2–11 and 14–40. 518 formula cells. |
| `Sheet16` | Hidden | A:B and D:E contain two text lists with contact information. No formulas and no dependency from the calculation sheets. Contents excluded from the report. |
| `Sheet13` | Hidden | Two text cells at A1:B1. No formulas and no dependency from the calculation sheets. Contents excluded from the report. |

Dependencies run from `Course Workload` and `Workload` to the category pairs in `Workload Allocation`, then to its P and Q totals. There are no named ranges or external workbook links involved. The visible year-group headings do not establish a unique academic year or semester for the workbook.

## 2. Inputs, units and formulas

Let **F** be weekly lecture hours, **I** weekly coursework hours, **K** student count, and **E** the fraction of lecture contribution where the formula uses it. These letters refer to `Course Workload`. The factors 15, 2 and 30 are embedded constants in the spreadsheet. It does not supply a selectable weeks input, separate practical/tutorial weekly inputs, or a separately stored marking batch size. Recorded contribution values range from 0.1 to 1.0 in this workbook. This describes the sample rather than an approved validation range.

| Intermediate | Formula and unit | Example source cells |
|---|---|---|
| G — semester lecture contact hours | `15 × F` hours. Used as the estimate for both coordination activities. | `Course Workload!G4`, G38:G52 |
| H — working lecture hours | `15 × (F + 2 × F)` hours, equivalent to `45 × F`. Selected formulas multiply the whole expression by E. The extra two hours per weekly lecture hour are an arithmetic factor. The workbook does not define their administrative purpose. | `H4` full, `H16` fraction, `H27:H29` split |
| J — semester coursework hours | `15 × I` hours. Used directly for practicals and doubled for tutorials. | `J4`, J38:J48 |
| L — assignment marking hours | `ROUND((K / 30) × 2, 0)` hours. The formula applies two hours per 30 students proportionally and rounds the resulting hours. | `L4`, L54:L60 |

| Academic activity | Attribution and estimate | Count and reference |
|---|---|---|
| Lectures | Sum H for every `Course Workload!D4:D71` matching the instructor token in allocation column C. `Course Workload!C` may identify a different lecturer and is not the allocation key. | One count per matching D row, even if H is zero. `Workload Allocation!D2:E2` uses SUMIF and COUNTIF. |
| Practicals | For each match in E:J on a `Workload` row labelled `Practicals`, add the exact course-code lookup of J. | One count per matching position. `Workload Allocation!F2:G2`. |
| Tutorials | For each `Tutorials` match, add `2 × J` from the joined course. | One count per matching position. `H2:I2`. |
| Assignment marking | For each `Assignment Marking` match, add L from the joined course. Five hour formulas deviate from the normal instructor reference. | One count per matching position using the current instructor row consistently. `J2:K2`, exceptions in §4. |
| Lecture coordination | For each `Coordination (Lecture)` match, add G from the joined course. | One count per matching position. `L2:M2`. |
| Project coordination | For each `Coordination (Projects)` match, add G from the joined course. The workbook supplies no project-count or panel-duration factor. | One count per matching position. `N2:O2`. |

The five non-lecture pairs use SUMPRODUCT over `Workload!D4:J60`, testing the activity label and adding the six separate comparisons from E through J. Each hour formula looks up `Workload!A4:A60` against the first column of `'Course Workload'!$A:$L` using exact-match VLOOKUP. The return columns are 10 (J), 12 (L), or 7 (G), depending on activity. The lookup is by code and returns the first exact match. The hour formulas wrap the lookup in IFERROR with a zero fallback while the count formulas use only category and instructor positions. In the observed activity rows, every code joins and every assigned token matches the allocation roster. No activity row uses the blank course code. An unmatched lookup could still produce a task count with zero hours in another workbook.

`Workload Allocation!P2` sums D, F, H, J, L and N. Q2 sums E, G, I, K, M and O. These count allocated activities, with no multiplier for the number of teaching weeks. No additional workload categories were found. The independent `Workload!N4:N8` controls count 14 practical, 9 tutorial, 13 marking, 6 lecture coordination and 4 project coordination **rows**. One marking row (`Workload!41`) has no assigned instructors and contributes to the row count only. Other rows without a category contribute neither hours nor allocation counts.

### Multiple instructors and rounding

- The E:J positions can each receive the full joined amount for an activity. Four listed instructors each receive 30 hours for a practical worth 30 hours, yielding 120 hours across them. There is no automatic division or normalization. Duplicate appearances of the same token in one activity row would count multiple times because the comparisons are added. No such duplicate was observed in the 46 activity rows. The seventh position K is omitted by both hour and count formulas.
- Lecture attribution uses one token in `Course Workload!D` per row and separate rows can represent slices. Rows 27–29 have three distinct course lookup keys and use 0.4, 0.3 and 0.3 on a 90-hour base, producing 36, 27 and 27. Rows 58–59 produce 45 each at 0.5, through a literal and a fraction formula respectively. There is no workbook validation that contributions sum to 1 or that rows with related subjects should be grouped.
- Only the marking formulas explicitly round. Excel ROUND to zero places rounds a tie away from zero, equivalent to half-up for nonnegative input. K=7 gives 0, K=8 gives 1, and K=230 gives 15. With integer student counts, the raw expression K/15 cannot land exactly on a half-hour tie. The other category formulas and totals contain no explicit rounding. Use stored numeric precision when comparing these results.

## 3. Literal values, exceptions and data gaps

The table covers all 14 numeric literals (6 in G, 3 in H, 4 in J and 1 in L) and the formula exceptions. A value equal to the standard calculation is still a literal entry. A literal different from that calculation shows an exception in the data, with its reason or policy unverified.

| Cells in `Course Workload` | Classification and impact |
|---|---|
| G7, G27:G29, G34 | Literal 30s agree with `15 × 2`. Their source differs from adjacent formulas but there is no numerical exception. |
| G30 | Literal 60 versus 30 from F30=2. The row supplies project coordination through `Workload!27`, so the observed estimate uses 60. No formula explains the doubling. |
| H7, H34 | Literal 27 versus full lecture estimate of 90. E and D are blank on both rows, so neither literal is picked up by the lecture aggregation. The values equal 30% of 90, but the spreadsheet provides no input tying them to a 30% rule. |
| H58 | Literal 45 equals the weighted calculation for E58=0.5 and F58=2. H59 calculates the same amount using the fraction. |
| J10, J30, J49, J59 | Literals 0, 30, 0 and 30 agree with their weekly coursework inputs. |
| L10 | Literal 0 versus a rounded formula result of 2 from K10=25. That row has no course code and no activity lookup uses it. Its lecture contribution still enters through its D token and H. |
| H25, H46 | Formulas use the full estimate, 90 each, despite E25=0.3 and E46=0.2. Applying those fractions would give 27 and 18. Both rows contribute the full stored value to the cached lecture totals. The workbook does not establish whether these are intentional full allocations or omitted factors. |
| H9, H23, H33, H51, H55 | Formulas multiply by blank E and calculate zero. D is blank on these rows, so the zero does not create a lecture allocation. |
| Rows 41 and 45 | F and I are blank and K is zero. G/H/J/L are formulas with zero outputs. Treat missing inputs as distinct from an explicitly supplied zero when designing data entry, even though the workbook produces zero here. |

The only code gap is the course at row 10. The workbook supplies no substitute official code. No duplicate populated course key or duplicate course/activity row was found within the formula ranges.

## 4. Independent validation and marking reference errors

The local recalculation resolved shared formula references, evaluated all intermediate formulas from the raw weekly inputs, student counts and applicable fractions, and retained literal inputs as stored. It then resolved each category formula's instructor references, applied exact-value course joins and summed every category amount and count. It checked every computed value against the corresponding cached value. Matching used case-insensitive text comparisons for the inspected lookup keys. There were no unresolved instructor tokens, course joins or cached Excel error values in the workload ranges.

| Check | Literal formula replay | Same-row attribution comparison |
|---|---|---|
| Course intermediates | 198/198 cached formula values matched. Literal cells were inputs and were separately compared with applicable standard formulas. | Same intermediates. |
| Activity row counts | 5/5 cached values matched. | Same counts. |
| Instructor allocation formula cells | 518/518 cached values matched (37 × 14 columns). | 516/518 agree with cache. Only J8 and P8 differ. |
| Instructor totals | 37/37 P values and 37/37 Q values matched. The input roster has 37 distinct tokens, including five rows with zero hours and zero tasks. | 36/37 P values and 37/37 Q values agree with cache. |
| Sum across records | 6,416 estimated hours and 147 allocated activities. | 6,412 estimated hours and 147 allocated activities. |

| Category | Literal hours | Same-row hours | Count |
|---|---:|---:|---:|
| Lectures | 585 | 585 | 10 |
| Practicals | 2,130 | 2,130 | 48 |
| Tutorials | 2,340 | 2,340 | 34 |
| Assignment marking | 251 | 247 | 28 |
| Lecture coordination | 570 | 570 | 17 |
| Project coordination | 540 | 540 | 10 |
| Total | 6,416 | 6,412 | 147 |

### Marking formulas

In each formula below only the E-position comparison uses another instructor row. The F:J comparisons use the formula row, and the parallel K-column marking count correctly uses the formula row across all six positions.

| Formula | E comparison token as stored | Expected from consistent row attribution | Cache and literal result | Same-row result |
|---|---|---|---:|---:|
| `J3` | `C15` | `C3` | 0 | 0 |
| `J8` | `C20` | `C8` | 7 | 3 |
| `J9` | `C21` | `C9` | 0 | 0 |
| `J10` | `C22` | `C10` | 0 | 0 |
| `J11` | `C23` | `C11` | 0 | 0 |

For J8, the literal comparison matches `Workload!E46` and `E52`, whose course lookups return `Course Workload!L48=5` and `L54=2`. The instructor token from C8 instead matches `Workload!E42`, whose course lookup returns `L44=3`. The remaining five positions contribute zero to J8 under either interpretation. The cached marking count `K8=1` already describes the same-row match. Other activity hours total 180, so `P8=187` in the source and would be `183` under consistent attribution. `Q8` is unaffected. This independently confirms the guide's reported numerical discrepancy. The same-row result remains a proposed interpretation pending UCSC confirmation. Neither the workbook nor its cache was altered.

## 5. Minimum data requirements and existing-system fit

The application should keep **operational workload** as scheduled hours used for availability, conflicts and weekly capacity, and maintain **UCSC academic workload** as weighted semester estimates. Replacing scheduled durations with academic estimates would change the meaning of capacity and conflict workflows. The workbook supplies no academic semester maximum, and existing weekly caps cannot be reused as one.

| Academic record or rule | Minimum information to preserve verified calculations | Existing system comparison |
|---|---|---|
| Academic term | Stable term identity and year/semester label for each set of academic allocations. 15 teaching weeks and the other factors can be fixed in a versioned calculation rule for this methodology. Store overrides to factors only if UCSC approves a variable policy. | Timetable requirements and slots store term strings. There is no authoritative academic term entity or reliable historical term mapping. Milestone 1 §§3, 5 and 7. |
| Course offering | Stable offering key and term link, course code or controlled missing-code handling, weekly lecture hours, weekly coursework hours, and student count. Preserve distinct source rows where they represent separately referenced offerings/slices. Course title and source row provide useful identification on import. | `timetables.course` maps to stream in the current write path. Slots store subject/time text, and panel sessions have a free-text course code. None supplies a dependable academic offering key with these workload inputs. |
| Course intermediate exceptions | Nullable literal values for G/J/L when preserving observed source inputs, with zero distinct from unset. The standard estimates can otherwise be derived. Provenance is needed to explain why a literal was honored or superseded. | The legacy task duration is for a dated activity. Reusing it as an override would conflate units and introduce ambiguity. |
| Academic allocation | Link to term-scoped offering and existing instructor FK, activity category, and one occurrence per attributable assignment. Preserve multiplicity if approved, since each workbook slot occurrence counts. A lecture allocation needs effective contribution handling (full, use fraction, or literal hours) and the fraction or literal H where relevant. Keep G/J/L independent of lecture contribution. | `instructors.id` is reusable after verified identity mapping. `task_assignments` has a date, type, duration and status, but no offering FK or contribution. `task_types.weight` is unused in baseline workload calculations and cannot express the six formulas by itself. |
| Totals | Derived semester hours and counts by instructor and activity. Store base inputs and exception provenance so totals can be reproduced. Materialized totals and an approval state are not required by the workbook arithmetic. | Current workload pages use multiple operational queries over dated tasks or recurring slots. Attendance, room bookings and panel memberships remain operational data. |

Existing schema and source anchors include `database/smart_instructor_system.sql:93–104,168–187,218–288`, `non_academic/timetable_records.php:146–199`, `includes/functions.php:123–160,642–666,723–787` and the [Milestone 1 analysis](UCSC_MILESTONE_01_SYSTEM_ANALYSIS.md). The guide's proposed review workflow and allocation-level overrides beyond the observed lecture literals are design proposals. Neither is established as UCSC policy by this workbook.

## 6. Anonymized test cases

These inputs contain no instructor identifiers. Unless otherwise stated, use one synthetic offering with F=2 weekly lecture hours, I=4 weekly coursework hours, K=230 students, and 15 teaching weeks. Source-replay cases and proposed handling are explicitly identified.

| Case | Input or scenario | Expected output |
|---|---|---|
| Standard intermediates | Baseline offering | G=30, H=90, J=60, L=15. |
| Lecture contribution | Explicit 0.30 in a formula that uses E | H=27, G stays 30, lecture count 1 when attributed. |
| Three-way lecture split | Three allocations on the same 90-hour base using 0.40, 0.30 and 0.30 | 36, 27 and 27 hours respectively, count 1 each. Aggregate 90 hours and 3 allocations. |
| Practical | One matching instructor position | 60 hours and 1 activity. With two different positions, 60 hours and 1 activity per instructor. |
| Tutorial | One matching instructor position | 120 hours and 1 activity. |
| Marking | K=230. Boundary cases K=7 and K=8 | 15, 0 and 1 hour respectively. Each listed allocation counts once even when hours round to zero. |
| Lecture coordination | One matching position, lecture contribution 0.30 | 30 hours and 1 activity. Contribution affects H only where used. |
| Project coordination | One matching position | 30 hours and 1 activity. If G is the observed literal 60, the source replay yields 60 hours and 1 activity. |
| Totals | One of each of the six activities for one instructor, full lecture | 345 hours and 6 activities. With a 0.30 lecture fraction applied, 282 hours and 6 activities. |
| Explicit zero marking literal | K=25 and stored L=0 | Source replay returns L=0 despite the formula baseline of 2. A matching allocation would count once. The actual blank-code workbook row has no such match. |
| Fraction present but unused | E=0.30, F=2 and the stored full lecture formula | Source replay H=90. Fraction-based interpretation would be 27 and requires confirmation. |
| Missing join and seventh position | Synthetic activity with an unmatched code and a valid matched E token. Separately, put the only token in K for a valid code. | Literal behavior is 0 hours and 1 activity for the failed lookup, and 0 hours and 0 activities for K alone. Application policy for both cases is unresolved. |
| Incorrect marking reference | Same-row token earns 3 in the first position. Wrong-row token earns 5+2 in that position. Other activities sum to 180. | Literal marking 7 and semester 187. Proposed same-row marking 3 and semester 183. The marking count stays 1. |

## 7. Questions requiring UCSC confirmation

1. Which academic year/semester and instructor roster does the workbook represent, and which course codes or split rows should be treated as separate offerings? How should a blank code be identified?
2. Is 15 weeks fixed across all terms and programmes? Are the additional lecture factor, tutorial multiplier and marking rates stable, and do cancellations or shorter teaching periods change them?
3. Are H25 and H46 intended to receive the full hours? What justifies the literal exceptions, especially G30, H7/H34 and L10? When is an override approved and which role can approve it?
4. Should lecture contributions sum to 1 per offering, and may a lecturer hold multiple slices? For non-lecture duties, confirm full credit per position, treatment of duplicates and whether seventh and later instructor positions should be supported.
5. Should the five marking references be corrected to the matching roster row? Should existing historical outputs retain the literal 187-hour result alongside the revised 183-hour result if UCSC approves the correction?
6. How should unassigned duties, missing course joins, missing inputs and off-roster instructors be surfaced? Is a validated zero workload different from an incomplete roster or term?
7. Do presentations, supervision or other work receive academic workload credit outside the six categories? How should academic estimates inform recommendations or reporting without changing scheduled hours, availability checks or weekly operational capacity?

Validation covers the supplied workbook and its stored formula dependencies. Policy intent, cross-term behavior and application changes remain outside this milestone.
