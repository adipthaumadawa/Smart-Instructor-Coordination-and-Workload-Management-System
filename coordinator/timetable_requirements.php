<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/role_check.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/dashboard_ui.php';
require_once __DIR__ . '/../config/db.php';

checkRole(ROLE_COORDINATOR);

/* -------------------------------------------------------------
 * Helpers
 * ------------------------------------------------------------- */
function normalizeAcademicYear($value): string
{
    $value = trim((string)$value);
    $lower = strtolower($value);

    if (preg_match('/(?:^|\b)1(?:st)?(?:\s*year)?\b/i', $value) || $lower === 'year 1') {
        return '1st Year';
    }
    if (preg_match('/(?:^|\b)2(?:nd)?(?:\s*year)?\b/i', $value) || $lower === 'year 2') {
        return '2nd Year';
    }
    if (preg_match('/(?:^|\b)3(?:rd)?(?:\s*year)?\b/i', $value) || $lower === 'year 3') {
        return '3rd Year';
    }
    if (preg_match('/(?:^|\b)4(?:th)?(?:\s*year)?\b/i', $value) || $lower === 'year 4') {
        return '4th Year';
    }

    return $value !== '' ? $value : 'Other';
}

function yearMatches(array $requirement, string $selectedYear): bool
{
    // Overall displays every requirement
    if ($selectedYear === 'Overall') {
        return true;
    }

    // Get the actual student academic year
    $studentYear = (string)($requirement['student_year'] ?? '');

    $yearMap = [
        '1' => '1st Year',
        '2' => '2nd Year',
        '3' => '3rd Year',
        '4' => '4th Year'
    ];

    $normalizedYear = $yearMap[$studentYear] ?? '';

    return $normalizedYear === $selectedYear;
}

function timeSortRequirements(array &$requirements): void
{
    usort($requirements, function ($a, $b) {
        $aStart = (string)($a['start_time'] ?? '');
        $bStart = (string)($b['start_time'] ?? '');

        if ($aStart !== $bStart) {
            return strcmp($aStart, $bStart);
        }

        $aEnd = (string)($a['end_time'] ?? '');
        $bEnd = (string)($b['end_time'] ?? '');
        if ($aEnd !== $bEnd) {
            return strcmp($aEnd, $bEnd);
        }

        $dayOrder = [
            'Monday' => 1,
            'Tuesday' => 2,
            'Wednesday' => 3,
            'Thursday' => 4,
            'Friday' => 5,
            'Saturday' => 6,
            'Sunday' => 7,
        ];

        $aDay = $dayOrder[$a['day_of_week'] ?? ''] ?? 99;
        $bDay = $dayOrder[$b['day_of_week'] ?? ''] ?? 99;
        if ($aDay !== $bDay) {
            return $aDay <=> $bDay;
        }

        return ((int)($a['id'] ?? 0)) <=> ((int)($b['id'] ?? 0));
    });
}

function flashAndRedirect(string $message): void
{
    $_SESSION['flash_coord_msg'] = $message;

    $year = $_GET['year'] ?? 'Overall';

    $allowedYears = [
        'Overall',
        '1st Year',
        '2nd Year',
        '3rd Year',
        '4th Year'
    ];

    if (!in_array($year, $allowedYears, true)) {
        $year = 'Overall';
    }

    header('Location: timetable_requirements.php?year=' . urlencode($year));
    exit;
}

/* -------------------------------------------------------------
 * POST actions
 * ------------------------------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    /* Remove one instructor from a pending allocation. */
    if ($action === 'remove_slot') {
        $slotId = (int)($_POST['slot_id'] ?? 0);

        $reqStmt = $pdo->prepare("SELECT requirement_id FROM timetable_slots WHERE id = ?");
        $reqStmt->execute([$slotId]);
        $row = $reqStmt->fetch();

        if ($row) {
            $pdo->prepare("DELETE FROM timetable_slots WHERE id = ?")->execute([$slotId]);
            logActivity(
                $_SESSION['user_id'],
                'Timetable Assignment Removed',
                'Removed instructor from timetable slot #' . $slotId
            );

            if (!empty($row['requirement_id'])) {
                refreshRequirementStatus((int)$row['requirement_id']);
            }
        }

        flashAndRedirect('Instructor removed successfully.');
    }

    /* Assign one or more selected instructors. */
    if ($action === 'assign_instructors') {
        $requirementId = (int)($_POST['requirement_id'] ?? 0);
        $instructorIds = array_values(array_unique(array_filter(
            array_map('intval', $_POST['instructor_ids'] ?? [])
        )));

        $reqStmt = $pdo->prepare("SELECT * FROM timetable_requirements WHERE id = ?");
        $reqStmt->execute([$requirementId]);
        $requirement = $reqStmt->fetch();

        if (!$requirement) {
            flashAndRedirect('Timetable requirement was not found.');
        }

        if (empty($instructorIds)) {
            flashAndRedirect('Select at least one instructor to assign.');
        }

        /* Do not allow editing a completed requirement through this action. */
        if (!empty($requirement['finalized'])) {
            flashAndRedirect('This allocation is already completed. Click Update first to reopen it.');
        }

        $insertStmt = $pdo->prepare("
            INSERT INTO timetable_slots
                (instructor_id, requirement_id, day_of_week, start_time, end_time,
                 subject, location, semester, academic_year, auto_assigned, assigned_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)
        ");

        $assignedCount = 0;
        $skippedCount = 0;

        foreach ($instructorIds as $instructorId) {
            $alreadyIn = $pdo->prepare(
                "SELECT COUNT(*) c FROM timetable_slots WHERE requirement_id = ? AND instructor_id = ?"
            );
            $alreadyIn->execute([$requirementId, $instructorId]);

            $conflict = hasWeeklyTimetableConflict(
                $instructorId,
                $requirement['day_of_week'],
                $requirement['start_time'],
                $requirement['end_time']
            );

            if ((int)$alreadyIn->fetch()['c'] > 0 || $conflict) {
                $skippedCount++;
                continue;
            }

            $insertStmt->execute([
                $instructorId,
                $requirementId,
                $requirement['day_of_week'],
                $requirement['start_time'],
                $requirement['end_time'],
                $requirement['subject'],
                $requirement['location'],
                $requirement['semester'],
                $requirement['academic_year'],
                $_SESSION['user_id']
            ]);

            $assignedCount++;
        }

        refreshRequirementStatus($requirementId);

        if ($assignedCount > 0) {
            logActivity(
                $_SESSION['user_id'],
                'Timetable Assignment Edited',
                "Manually assigned $assignedCount instructor(s) to requirement #$requirementId"
            );
        }

        $msg = $assignedCount > 0
            ? "$assignedCount instructor(s) assigned."
            : 'No instructors were assigned.';

        if ($skippedCount > 0) {
            $msg .= " $skippedCount skipped (already assigned or a scheduling clash).";
        }

        flashAndRedirect($msg);
    }

    /* Mark the requirement as completed. */
    if ($action === 'complete_requirement') {
        $requirementId = (int)($_POST['requirement_id'] ?? 0);

        $countStmt = $pdo->prepare("SELECT COUNT(*) c FROM timetable_slots WHERE requirement_id = ?");
        $countStmt->execute([$requirementId]);
        $filled = (int)$countStmt->fetch()['c'];

        if ($filled > 0) {
            $pdo->prepare("UPDATE timetable_requirements SET finalized = 1 WHERE id = ?")
                ->execute([$requirementId]);

            logActivity(
                $_SESSION['user_id'],
                'Timetable Allocation Completed',
                "Marked requirement #$requirementId as complete with $filled instructor(s)"
            );

            flashAndRedirect('Allocation marked as complete.');
        }

        flashAndRedirect('Assign at least one instructor before marking this complete.');
    }

    /* Reopen a completed requirement for editing. */
    if ($action === 'reopen_requirement') {
        $requirementId = (int)($_POST['requirement_id'] ?? 0);

        $pdo->prepare("UPDATE timetable_requirements SET finalized = 0 WHERE id = ?")
            ->execute([$requirementId]);

        logActivity(
            $_SESSION['user_id'],
            'Timetable Allocation Reopened',
            "Reopened requirement #$requirementId for editing"
        );

        flashAndRedirect('Allocation reopened. Update the instructors, then mark it complete again.');
    }

    /* Delete a completed requirement and its timetable slots. */
    if ($action === 'delete_requirement') {
        $requirementId = (int)($_POST['requirement_id'] ?? 0);

        $reqStmt = $pdo->prepare("SELECT subject FROM timetable_requirements WHERE id = ?");
        $reqStmt->execute([$requirementId]);
        $subject = $reqStmt->fetchColumn();

        $pdo->prepare("DELETE FROM timetable_requirements WHERE id = ?")
            ->execute([$requirementId]);

        logActivity(
            $_SESSION['user_id'],
            'Timetable Allocation Deleted',
            'Deleted requirement #' . $requirementId . ($subject ? " ($subject)" : '')
        );

        flashAndRedirect('Allocation deleted.');
    }
}

$pageTitle = 'Timetable Requirements';
include __DIR__ . '/../includes/header.php';

$flashMsg = null;
if (!empty($_SESSION['flash_coord_msg'])) {
    $flashMsg = $_SESSION['flash_coord_msg'];
    unset($_SESSION['flash_coord_msg']);
}

/* -------------------------------------------------------------
 * Load requirements and assigned instructors.
 * Everything is sorted by start time so every year and Overall
 * view displays the non-academic timetable chronologically.
 * ------------------------------------------------------------- */
$requirements = $pdo->query("
    SELECT tr.*, ast.name AS stream_name
    FROM timetable_requirements tr
    LEFT JOIN academic_streams ast ON tr.academic_stream_id = ast.id
")->fetchAll();

timeSortRequirements($requirements);

$slotsByRequirement = [];
$slotRows = $pdo->query("
    SELECT
        ts.id AS slot_id,
        ts.requirement_id,
        ts.instructor_id,
        u.full_name,
        i.employee_id
    FROM timetable_slots ts
    JOIN instructors i ON ts.instructor_id = i.id
    JOIN users u ON i.user_id = u.id
    WHERE ts.requirement_id IS NOT NULL
    ORDER BY ts.requirement_id, u.full_name
")->fetchAll();

foreach ($slotRows as $row) {
    $slotsByRequirement[$row['requirement_id']][] = $row;
}

$pendingRequirements = [];
$completedRequirements = [];

foreach ($requirements as $r) {
    if (!empty($r['finalized'])) {
        $completedRequirements[] = $r;
    } else {
        $pendingRequirements[] = $r;
    }
}

/*
 * IMPORTANT: The manual instructor selector must show ALL instructors in
 * the system, not only instructors who currently pass the workload/conflict
 * eligibility rules.
 *
 * The list is still sorted by current workload (lowest first). The server
 * side assignment code continues to protect against duplicate assignments
 * and timetable conflicts. Auto-Assign continues to use the existing
 * eligibility engine separately.
 */
/* -------------------------------------------------------------
 * Filter available instructors separately for each requirement.
 * Only instructors without timetable conflicts are displayed.
 * ------------------------------------------------------------- */


$allInstructors = $pdo->query("
    SELECT
        i.id,
        i.employee_id,
        i.max_weekly_hours,
        i.status,
        u.full_name AS display_name,
        COALESCE((
            SELECT SUM(
                TIME_TO_SEC(TIMEDIFF(ts2.end_time, ts2.start_time)) / 3600
            )
            FROM timetable_slots ts2
            WHERE ts2.instructor_id = i.id
        ), 0) AS weekly_hours
    FROM instructors i
    INNER JOIN users u ON i.user_id = u.id
    INNER JOIN roles r ON u.role_id = r.id
    WHERE r.role_name = 'Instructor'
      AND u.status = 'active'
      AND i.status = 'active'
    ORDER BY weekly_hours ASC, u.full_name ASC
")->fetchAll();


$eligibleByRequirement = [];

foreach ($pendingRequirements as $r) {

    $availableInstructors = [];

    foreach ($allInstructors as $inst) {

        $instructorId = (int)$inst['id'];

        // Check availability for this specific day and time
        $hasConflict = hasWeeklyTimetableConflict(
            $instructorId,
            $r['day_of_week'],
            $r['start_time'],
            $r['end_time']
        );

        // Only display instructors without scheduling conflicts
        if (!$hasConflict) {
            $availableInstructors[] = $inst;
        }
    }

$eligibleByRequirement[$r['id']] = $availableInstructors;
}

/* -------------------------------------------------------------
 * Academic year navigation
 * ------------------------------------------------------------- */

$yearButtons = [
    'Overall',
    '1st Year',
    '2nd Year',
    '3rd Year',
    '4th Year'
];

// Get selected academic year from URL
$currentYear = $_GET['year'] ?? 'Overall';

// Validate selected year
if (!in_array($currentYear, $yearButtons, true)) {
    $currentYear = 'Overall';
}
?>

<div class="page-toolbar">
    <div>
        <h1>Timetable Requirements</h1>
        <p>Assign one or more instructors to each posted requirement, then mark the allocation complete.</p>

        <!-- Academic-year navigation -->
        <div class="year-filter-wrap" id="yearFilter">
            <?php foreach ($yearButtons as $index => $year): ?>
                <button
                    type="button"
                    class="year-filter-btn <?= $year === $currentYear ? 'active' : '' ?>"
                    data-year="<?= htmlspecialchars($year) ?>"
                >
                    <?= htmlspecialchars($year) ?>
                </button>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<?php if ($flashMsg): ?>
    <div class="alert alert-info"><?= htmlspecialchars($flashMsg) ?></div>
<?php endif; ?>

<?php foreach ($yearButtons as $yearIndex => $selectedYear): ?>
    <?php
    $yearPending = array_values(array_filter($pendingRequirements, function ($r) use ($selectedYear) {
        return yearMatches($r, $selectedYear);
    }));

    $yearCompleted = array_values(array_filter($completedRequirements, function ($r) use ($selectedYear) {
        return yearMatches($r, $selectedYear);
    }));

    timeSortRequirements($yearPending);
    timeSortRequirements($yearCompleted);
    ?>

    <div class="year-panel <?= $selectedYear === $currentYear ? 'active' : '' ?>" data-year-panel="<?= htmlspecialchars($selectedYear) ?>">

        <!-- PENDING ALLOCATIONS -->
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h5 class="mb-0">Pending Allocations — <?= htmlspecialchars($selectedYear) ?></h5>
                <span class="text-muted small"><?= count($yearPending) ?> time slot(s)</span>
            </div>

            <div class="card-body">
                <?php if (empty($yearPending)): ?>
                    <div class="empty-year">No pending time slots for this view.</div>
                <?php endif; ?>

                <?php foreach ($yearPending as $pendingIndex => $r): ?>
                    <?php
                    $slots = $slotsByRequirement[$r['id']] ?? [];
                    $eligible = $eligibleByRequirement[$r['id']] ?? [];
                    $pendingDisplayId = 'P-' . ($pendingIndex + 1);
                    ?>

                    <div class="card mb-3 timetable-slot-card">
                        <div class="card-header slot-card-header">
                            <div class="slot-meta">
                                <div>
                                    <span class="slot-id-badge">Pending ID: <?= htmlspecialchars($pendingDisplayId) ?></span>
                                    <strong><?= htmlspecialchars($r['subject']) ?></strong>
                                </div>
                                <span class="text-muted small">
                                    <?= htmlspecialchars($r['day_of_week']) ?>,
                                    <?= formatTime($r['start_time']) ?> - <?= formatTime($r['end_time']) ?>
                                    &middot; <?= htmlspecialchars($r['location']) ?>
                                    &middot; Stream: <?= htmlspecialchars($r['stream_name'] ?? 'Any') ?>
                                    &middot; <?= htmlspecialchars(normalizeAcademicYear($r['academic_year'] ?? '')) ?>

                                </span>
                            </div>
                            <?= getStatusBadge($r['status']) ?>
                        </div>

<div class="card-body">

    <!-- =====================================
         DISPLAY ASSIGNED INSTRUCTORS
    ====================================== -->

    <?php if (!empty($slots)): ?>

        <div class="assigned-instructors-list mb-3">

            <?php foreach ($slots as $slotIndex => $s): ?>

                <div class="assigned-row mb-2">

                    <div class="assigned-person">

                        <span class="instructor-number">
                            <?= $slotIndex + 1 ?>
                        </span>

                        <strong>
                            <?= htmlspecialchars($s['full_name']) ?>
                        </strong>

                        <span class="text-muted small">
                            (<?= htmlspecialchars($s['employee_id']) ?>)
                        </span>

                    </div>

                    <!-- Remove instructor -->
                    <form method="post" class="mb-0">

                        <?= csrf_field() ?>

                        <input type="hidden"
                               name="action"
                               value="remove_slot">

                        <input type="hidden"
                               name="slot_id"
                               value="<?= (int)$s['slot_id'] ?>">

                        <button type="submit"
                                class="slot-actions"
                                onclick="return confirm('Remove this instructor?')">

                            Remove

                        </button>

                    </form>

                </div>

            <?php endforeach; ?>

        </div>

    <?php else: ?>

        <p class="text-muted small mb-3">
            No instructor assigned yet.
        </p>

    <?php endif; ?>


    <!-- =====================================
         MANUAL INSTRUCTOR SELECTION
    ====================================== -->

    <form method="post"
          id="assign-form-<?= (int)$r['id'] ?>"
          class="assign-instructors-form mb-0">

        <?= csrf_field() ?>

        <input type="hidden"
               name="action"
               value="assign_instructors">

        <input type="hidden"
               name="requirement_id"
               value="<?= (int)$r['id'] ?>">

        <div class="select-rows">

            <div class="select-row">

                <select name="instructor_ids[]"
        class="form-select form-select-sm instructor-select"
        <?= empty($eligible) ? 'disabled' : '' ?>>

    <option value="">
        <?= empty($eligible)
            ? 'No available instructors'
            : 'Select available instructor' ?>
    </option>

    <?php foreach ($eligible as $inst): ?>

        <option value="<?= (int)$inst['id'] ?>">
            <?= htmlspecialchars($inst['display_name']) ?>
            (<?= htmlspecialchars($inst['employee_id']) ?>)
        </option>

    <?php endforeach; ?>

</select>

                <button type="button"
                        class="btn btn-sm btn-outline-secondary plus-btn add-instructor-btn"
                        title="Add another instructor">

                    +

                </button>

            </div>

        </div>

        <!-- Assign Selected -->
        <div class="assign-action-line mt-3">

            <button type="submit"
                    class="btn btn-sm btn-primary">

                Assign Selected

            </button>

        </div>

    </form>


    <!-- =====================================
         MARK COMPLETE
    ====================================== -->

    <form method="post" class="mb-0 mt-2">

        <?= csrf_field() ?>

        <input type="hidden"
               name="action"
               value="complete_requirement">

        <input type="hidden"
               name="requirement_id"
               value="<?= (int)$r['id'] ?>">

        <button type="submit"
                class="btn btn-sm btn-success"
                <?= empty($slots) ? 'disabled title="Assign at least one instructor first"' : '' ?>>

            Mark Complete

        </button>

    </form>

</div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- COMPLETED ALLOCATIONS -->
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h5 class="mb-0">Completed Allocations — <?= htmlspecialchars($selectedYear) ?></h5>
                <span class="text-muted small"><?= count($yearCompleted) ?> time slot(s)</span>
            </div>

            <div class="card-body">
                <?php if (empty($yearCompleted)): ?>
                    <div class="empty-year">No completed allocations for this view.</div>
                <?php endif; ?>

                <?php foreach ($yearCompleted as $completedIndex => $r): ?>
                    <?php
                    $slots = $slotsByRequirement[$r['id']] ?? []; 
                    $completedDisplayId = 'C-' . ($completedIndex + 1);
                    $lastSlotIndex = count($slots) - 1;
                    ?>

                    <div class="card mb-3 timetable-slot-card">
                        <div class="card-header slot-card-header">
                            <div class="slot-meta">
                                <div>
                                    <span class="slot-id-badge">Completed ID: <?= htmlspecialchars($completedDisplayId) ?></span>
                                    <strong><?= htmlspecialchars($r['subject']) ?></strong>
                                </div>
                                <span class="text-muted small">
                                    <?= htmlspecialchars($r['day_of_week']) ?>,
                                    <?= formatTime($r['start_time']) ?> - <?= formatTime($r['end_time']) ?>
                                    &middot; <?= htmlspecialchars($r['location']) ?>
                                    &middot; Stream: <?= htmlspecialchars($r['stream_name'] ?? 'Any') ?>
                                    &middot; <?= htmlspecialchars(normalizeAcademicYear($r['academic_year'] ?? '')) ?>
                                </span>
                            </div>
                            <span class="badge bg-success">Completed</span>
                        </div>

                        <div class="card-body p-0">
                            <ul class="list-group list-group-flush assigned-list mb-0">
                                <?php foreach ($slots as $slotIndex => $s): ?>
                                    <li class="list-group-item px-3 py-3">
                                        <div class="assigned-row">
                                            <div class="assigned-person">
                                                <span class="instructor-number"><?= $slotIndex + 1 ?></span>
                                                <strong><?= htmlspecialchars($s['full_name']) ?></strong>
                                                <span class="text-muted small">(<?= htmlspecialchars($s['employee_id']) ?>)</span>
                                            </div>

                                            <!-- Update/Delete are aligned to the right of the LAST instructor row. -->
                                            <?php if ($slotIndex === $lastSlotIndex): ?>
                                                <div class="assigned-actions">
                                                    <form method="post" class="mb-0">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="reopen_requirement">
                                                        <input type="hidden" name="requirement_id" value="<?= (int)$r['id'] ?>">
                                                        <button type="submit" class="btn btn-sm btn-outline-primary">Update</button>
                                                    </form>

                                                    <form method="post" class="mb-0">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="delete_requirement">
                                                        <input type="hidden" name="requirement_id" value="<?= (int)$r['id'] ?>">
                                                        <button
                                                            type="submit"
                                                            class="btn btn-sm btn-outline-danger"
                                                            onclick="return confirm('Delete this completed allocation and all its assigned slots? This cannot be undone.');"
                                                        >Delete</button>
                                                    </form>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
<?php endforeach; ?>

<script>
(function () {
    /* ---------------------------------------------------------
     * Academic-year tabs
     * --------------------------------------------------------- */
const filterButtons = document.querySelectorAll('.year-filter-btn');
const yearPanels = document.querySelectorAll('.year-panel');

function selectYear(year) {

    // Activate selected button
    filterButtons.forEach(button => {
        button.classList.toggle(
            'active',
            button.dataset.year === year
        );
    });

    // Show selected panel
    yearPanels.forEach(panel => {
        panel.classList.toggle(
            'active',
            panel.dataset.yearPanel === year
        );
    });

    // Save selected category in URL
    const url = new URL(window.location.href);

    url.searchParams.set('year', year);

    window.history.replaceState({}, '', url);
}

// Restore category from URL after page reload
const urlParams = new URLSearchParams(window.location.search);

const savedYear = urlParams.get('year') || 'Overall';

selectYear(savedYear);

// Change category only when manually clicking another tab
filterButtons.forEach(button => {

    button.addEventListener('click', function () {

        selectYear(this.dataset.year);

    });

});

    /* ---------------------------------------------------------
     * + button: every row has its own + button.
     * Clicking + creates another independent selector with the
     * same workload-ordered instructor list.
     * --------------------------------------------------------- */
    document.addEventListener('click', function (event) {
        const addButton = event.target.closest('.add-instructor-btn');
        if (addButton) {
            const form = addButton.closest('.assign-instructors-form');
            if (!form) return;

            const rowsContainer = form.querySelector('.select-rows');
            const lastRow = rowsContainer.querySelector('.select-row:last-child');
            if (!lastRow) return;

            const newRow = lastRow.cloneNode(true);
            const newSelect = newRow.querySelector('.instructor-select');
            const newButton = newRow.querySelector('.add-instructor-btn');

            if (newSelect) {
                newSelect.value = '';
                newSelect.disabled = false;
            }

            if (newButton) {
                newButton.disabled = false;
                newButton.classList.remove('remove-instructor-btn', 'btn-outline-danger', 'minus-btn');
                newButton.classList.add('add-instructor-btn', 'btn-outline-secondary', 'plus-btn');
                newButton.textContent = '+';
                newButton.title = 'Add another instructor';
            }

            rowsContainer.appendChild(newRow);
            return;
        }
    });

    /* ---------------------------------------------------------
     * Prevent assigning the same instructor twice in one form.
     * The server also checks this, so this is only a convenience.
     * --------------------------------------------------------- */
    document.addEventListener('change', function (event) {
        if (!event.target.classList.contains('instructor-select')) return;

        const form = event.target.closest('.assign-instructors-form');
        if (!form) return;

        const selects = Array.from(form.querySelectorAll('.instructor-select'));
        const selectedValues = selects
            .map(function (select) { return select.value; })
            .filter(Boolean);

        selects.forEach(function (select) {
            Array.from(select.options).forEach(function (option) {
                if (!option.value) return;
                option.disabled = selectedValues.includes(option.value) && option.value !== select.value;
            });
        });
    });
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>