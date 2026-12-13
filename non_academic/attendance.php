
<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/role_check.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/dashboard_ui.php';
require_once __DIR__ . '/../config/db.php';

checkRole(ROLE_NON_ACADEMIC);

$pageTitle = 'Manage Attendance Records';

$validStatuses = ['Present', 'Absent', 'Late', 'On Leave', 'Half Day'];

$error = '';
$success = '';

$today = date('Y-m-d');

// Escape output safely.
function attendanceEscape($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// ------------------------------------------------------------
// ENSURE ATTENDANCE TABLE EXISTS
// ------------------------------------------------------------

try {
    $pdo->query("SELECT 1 FROM instructor_attendance LIMIT 1");
} catch (Exception $e) {

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS instructor_attendance (
            id INT AUTO_INCREMENT PRIMARY KEY,
            instructor_id INT NOT NULL,
            attendance_date DATE NOT NULL,
            status ENUM('Present', 'Absent', 'Late', 'On Leave', 'Half Day')
                NOT NULL DEFAULT 'Present',
            check_in_time TIME NULL,
            check_out_time TIME NULL,
            notes TEXT NULL,
            recorded_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_instructor_date (instructor_id, attendance_date),
            FOREIGN KEY (instructor_id)
                REFERENCES instructors(id) ON DELETE CASCADE,
            FOREIGN KEY (recorded_by)
                REFERENCES users(id) ON DELETE SET NULL,
            INDEX idx_attendance_date (attendance_date),
            INDEX idx_attendance_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

// ------------------------------------------------------------
// POST REQUESTS
// ------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    csrf_verify();

    $action = $_POST['action'] ?? '';

    // --------------------------------------------------------
    // 1. RECORD NEW DAILY ATTENDANCE
    // --------------------------------------------------------

    if ($action === 'record_attendance') {

        $instructorId = (int)($_POST['instructor_id'] ?? 0);

        // Always use today's date.
        $attendanceDate = $today;

        $status = sanitize($_POST['status'] ?? 'Present');

        $checkIn = trim($_POST['check_in_time'] ?? '');
        $checkOut = trim($_POST['check_out_time'] ?? '');

        $notes = sanitize($_POST['notes'] ?? '');

        // Absent attendance does not need check-in or check-out.
        if ($status === 'Absent') {
            $checkIn = null;
            $checkOut = null;
        } else {
            $checkIn = $checkIn !== '' ? $checkIn : null;
            $checkOut = $checkOut !== '' ? $checkOut : null;
        }

        if (!in_array($status, $validStatuses, true)) {

            $error = 'Invalid attendance status.';

        } elseif ($instructorId <= 0) {

            $error = 'Please select an instructor.';

        } elseif (
            $status !== 'Absent' &&
            $checkIn !== null &&
            !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $checkIn)
        ) {

            $error = 'Please enter a valid check-in time.';

        } elseif (
            $status !== 'Absent' &&
            $checkOut !== null &&
            !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $checkOut)
        ) {

            $error = 'Please enter a valid check-out time.';

        } else {

            $checkInstructor = $pdo->prepare("
                SELECT id
                FROM instructors
                WHERE id = ?
                AND status IN ('active', 'on_leave')
            ");

            $checkInstructor->execute([$instructorId]);

            if (!$checkInstructor->fetch()) {

                $error = 'Selected instructor was not found or is inactive.';

            } else {

                $duplicateCheck = $pdo->prepare("
                    SELECT id
                    FROM instructor_attendance
                    WHERE instructor_id = ?
                    AND attendance_date = ?
                    LIMIT 1
                ");

                $duplicateCheck->execute([
                    $instructorId,
                    $attendanceDate
                ]);

                if ($duplicateCheck->fetch()) {

                    $error = 'Attendance has already been marked for this instructor today. Use Attendance History to make changes.';

                } else {

                    try {

                        $insert = $pdo->prepare("
                            INSERT INTO instructor_attendance
                            (
                                instructor_id,
                                attendance_date,
                                status,
                                check_in_time,
                                check_out_time,
                                notes,
                                recorded_by
                            )
                            VALUES (?, ?, ?, ?, ?, ?, ?)
                        ");

                        $insert->execute([
                            $instructorId,
                            $attendanceDate,
                            $status,
                            $checkIn,
                            $checkOut,
                            $notes,
                            $_SESSION['user_id']
                        ]);

                        logActivity(
                            $_SESSION['user_id'],
                            'Record Attendance',
                            "Recorded {$status} for instructor #{$instructorId} on {$attendanceDate}"
                        );

                        $success = 'Attendance recorded successfully.';

                    } catch (PDOException $e) {

                        if ($e->getCode() === '23000') {

                            $error = 'Attendance has already been marked for this instructor today.';

                        } else {

                            error_log('Attendance save failed: ' . $e->getMessage());

                            $error = 'Could not save attendance. Please try again.';
                        }
                    }
                }
            }
        }
    }

    // --------------------------------------------------------
    // 2. UPDATE ATTENDANCE FROM HISTORY ONLY
    // --------------------------------------------------------

    elseif ($action === 'update_history') {

        $attendanceId = (int)($_POST['attendance_id'] ?? 0);

        $status = sanitize($_POST['status'] ?? '');

        $checkIn = trim($_POST['check_in_time'] ?? '');
        $checkOut = trim($_POST['check_out_time'] ?? '');

        $notes = sanitize($_POST['notes'] ?? '');

        // Absent attendance does not need check-in or check-out.
        if ($status === 'Absent') {
            $checkIn = null;
            $checkOut = null;
        } else {
            $checkIn = $checkIn !== '' ? $checkIn : null;
            $checkOut = $checkOut !== '' ? $checkOut : null;
        }

        if ($attendanceId <= 0) {

            $error = 'Invalid attendance record.';

        } elseif (!in_array($status, $validStatuses, true)) {

            $error = 'Please select a valid attendance status.';

        } elseif (
            $status !== 'Absent' &&
            $checkIn !== null &&
            !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $checkIn)
        ) {

            $error = 'Please enter a valid check-in time.';

        } elseif (
            $status !== 'Absent' &&
            $checkOut !== null &&
            !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $checkOut)
        ) {

            $error = 'Please enter a valid check-out time.';

        } else {

            $recordCheck = $pdo->prepare("
                SELECT id
                FROM instructor_attendance
                WHERE id = ?
            ");

            $recordCheck->execute([$attendanceId]);

            if (!$recordCheck->fetch()) {

                $error = 'Attendance record not found.';

            } else {

                try {

                    $update = $pdo->prepare("
                        UPDATE instructor_attendance
                        SET
                            status = ?,
                            check_in_time = ?,
                            check_out_time = ?,
                            notes = ?
                        WHERE id = ?
                    ");

                    $update->execute([
                        $status,
                        $checkIn,
                        $checkOut,
                        $notes,
                        $attendanceId
                    ]);

                    logActivity(
                        $_SESSION['user_id'],
                        'Update Attendance',
                        "Updated attendance record #{$attendanceId}"
                    );

                    $success = 'Attendance record updated successfully.';

                } catch (PDOException $e) {

                    error_log('Attendance update failed: ' . $e->getMessage());

                    $error = 'Could not update attendance. Please try again.';
                }
            }
        }
    }
}

// ------------------------------------------------------------
// HISTORY FILTERS
// ------------------------------------------------------------

$filterInstructor = (int)($_GET['instructor_id'] ?? 0);

$filterStatus = sanitize($_GET['status'] ?? '');

$filterFrom = sanitize(
    $_GET['from'] ?? date('Y-m-d', strtotime('-30 days'))
);

$filterTo = sanitize(
    $_GET['to'] ?? $today
);

$fromDate = DateTime::createFromFormat('!Y-m-d', $filterFrom);
$toDate = DateTime::createFromFormat('!Y-m-d', $filterTo);

if (!$fromDate || $fromDate->format('Y-m-d') !== $filterFrom) {
    $filterFrom = date('Y-m-d', strtotime('-30 days'));
}

if (!$toDate || $toDate->format('Y-m-d') !== $filterTo) {
    $filterTo = $today;
}

// ------------------------------------------------------------
// GET ACTIVE INSTRUCTORS
// ------------------------------------------------------------

$instructorStmt = $pdo->query("
    SELECT
        i.id,
        i.employee_id,
        u.full_name,
        i.designation,
        i.status AS instructor_status
    FROM instructors i
    JOIN users u ON i.user_id = u.id
    WHERE i.status IN ('active', 'on_leave')
    ORDER BY u.full_name
");

$instructors = $instructorStmt->fetchAll();

// ------------------------------------------------------------
// GET TODAY'S ATTENDANCE
// ------------------------------------------------------------

$dayStmt = $pdo->prepare("
    SELECT
        a.*,
        u.full_name AS recorded_by_name
    FROM instructor_attendance a
    LEFT JOIN users u ON a.recorded_by = u.id
    WHERE a.attendance_date = ?
");

$dayStmt->execute([$today]);

$dayRecords = [];

foreach ($dayStmt->fetchAll() as $row) {
    $dayRecords[(int)$row['instructor_id']] = $row;
}

// ------------------------------------------------------------
// GET ONLY UNMARKED INSTRUCTORS
// ------------------------------------------------------------

$unmarkedInstructors = array_values(
    array_filter($instructors, function ($instructor) use ($dayRecords) {
        return !isset($dayRecords[(int)$instructor['id']]);
    })
);

// ------------------------------------------------------------
// DAILY SUMMARY
// ------------------------------------------------------------

$summary = [
    'Present' => 0,
    'Absent' => 0,
    'Late' => 0,
    'On Leave' => 0,
    'Half Day' => 0,
    'Not Recorded' => 0
];

foreach ($instructors as $instructor) {

    $instructorId = (int)$instructor['id'];

    if (isset($dayRecords[$instructorId])) {

        $status = $dayRecords[$instructorId]['status'];

        if (isset($summary[$status])) {
            $summary[$status]++;
        }

    } else {

        $summary['Not Recorded']++;
    }
}

// ------------------------------------------------------------
// ATTENDANCE HISTORY QUERY
// ------------------------------------------------------------

$historySql = "
    SELECT
        a.*,
        u.full_name AS instructor_name,
        i.employee_id,
        rec.full_name AS recorded_by_name
    FROM instructor_attendance a
    JOIN instructors i ON a.instructor_id = i.id
    JOIN users u ON i.user_id = u.id
    LEFT JOIN users rec ON a.recorded_by = rec.id
    WHERE a.attendance_date BETWEEN :from AND :to
";

$params = [
    ':from' => $filterFrom,
    ':to' => $filterTo
];

if ($filterInstructor > 0) {

    $historySql .= " AND a.instructor_id = :iid";

    $params[':iid'] = $filterInstructor;
}

if (
    $filterStatus !== '' &&
    in_array($filterStatus, $validStatuses, true)
) {

    $historySql .= " AND a.status = :st";

    $params[':st'] = $filterStatus;
}

$historySql .= "
    ORDER BY a.attendance_date DESC, u.full_name ASC
    LIMIT 200
";

$histStmt = $pdo->prepare($historySql);
$histStmt->execute($params);

$history = $histStmt->fetchAll();

?>

<?php include __DIR__ . '/../includes/header.php'; ?>

<style>
/* Small attendance-specific layout helpers. Shared navigation, cards, forms,
   buttons, alerts and tables come from the project's common stylesheets. */
.attendance-summary-grid{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:12px;margin-bottom:24px}
.attendance-summary-item{padding:16px 10px;text-align:center;border:1px solid var(--line);border-radius:var(--radius);background:var(--card)}
.attendance-summary-number{font-size:25px;font-weight:800;margin-bottom:4px}
.attendance-summary-number.color-success{color:var(--success)}
.attendance-summary-number.color-danger{color:var(--danger)}
.attendance-summary-number.color-warning{color:#b7791f}
.attendance-summary-number.color-info{color:#1f7fa3}
.attendance-summary-number.color-secondary{color:var(--muted)}
.attendance-summary-number.color-dark{color:var(--text)}
.attendance-summary-label{color:var(--muted);font-size:12px}
.attendance-form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}
.attendance-form-grid .full-width{grid-column:1/-1}
.attendance-form-grid .form-group{min-width:0}
.attendance-history-filters{display:grid;grid-template-columns:repeat(4,minmax(130px,1fr)) auto;gap:12px;align-items:end;margin-bottom:20px}
.attendance-form-help{display:block;margin-top:6px;color:var(--muted);font-size:11px}
.attendance-time-disabled{opacity:.55}
.attendance-empty-row{text-align:center;padding:24px;color:var(--muted)}
.attendance-history-note{margin-top:14px;color:var(--muted);font-size:12px}
.attendance-date-label{color:var(--muted);font-size:12px}
@media(max-width:1000px){.attendance-summary-grid{grid-template-columns:repeat(3,minmax(0,1fr))}.attendance-history-filters{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:640px){.attendance-summary-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.attendance-form-grid,.attendance-history-filters{grid-template-columns:1fr}.attendance-form-grid .full-width{grid-column:auto}}
</style>

<div class="page-toolbar">
        <h1>Manage Attendance Records</h1>

        <p>
            Record daily instructor attendance and update existing records
            through Attendance History.
        </p>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger">
            <?= attendanceEscape($error) ?>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="alert alert-success">
            <?= attendanceEscape($success) ?>
        </div>
    <?php endif; ?>


    <!-- =====================================================
         DAILY ATTENDANCE
    ====================================================== -->

    <section class="card">

        <div class="card-header">
            <h5 class="mb-0">Daily Attendance</h5>

            <span class="attendance-date-label">
                Date: <?= attendanceEscape($today) ?>
            </span>
        </div>

        <div class="card-body">

            <!-- DAILY SUMMARY -->

            <div class="attendance-summary-grid">

                <?php
                $summaryColors = [
                    'Present' => 'success',
                    'Absent' => 'danger',
                    'Late' => 'warning',
                    'On Leave' => 'info',
                    'Half Day' => 'secondary',
                    'Not Recorded' => 'dark'
                ];

                foreach ($summary as $label => $count):
                ?>

                    <div class="attendance-summary-item">

                        <div class="attendance-summary-number color-<?= attendanceEscape($summaryColors[$label]) ?>">
                            <?= (int)$count ?>
                        </div>

                        <div class="attendance-summary-label">
                            <?= attendanceEscape($label) ?>
                        </div>

                    </div>

                <?php endforeach; ?>

            </div>


            <!-- NEW ATTENDANCE FORM -->

            <form method="post" class="attendance-form-grid">

                <?= csrf_field() ?>

                <input
                    type="hidden"
                    name="action"
                    value="record_attendance"
                >

                <div class="form-group">

                    <label class="form-label" for="instructor_id">
                        Select Instructor
                    </label>

                    <select
                    class="form-select"
                        name="instructor_id"
                        id="instructor_id"
                        required
                        <?= empty($unmarkedInstructors) ? 'disabled' : '' ?>
                    >

                        <?php if (empty($unmarkedInstructors)): ?>

                            <option value="">
                                All instructors have already been marked today
                            </option>

                        <?php else: ?>

                            <option value="">
                                Choose an instructor
                            </option>

                            <?php foreach ($unmarkedInstructors as $ins): ?>

                                <option value="<?= (int)$ins['id'] ?>">
                                    <?= attendanceEscape($ins['full_name']) ?>
                                    (<?= attendanceEscape($ins['employee_id']) ?>)
                                </option>

                            <?php endforeach; ?>

                        <?php endif; ?>

                    </select>

                    <span class="attendance-form-help">
                        Only instructors who have not been marked today appear in this list.
                    </span>

                </div>


                <div class="form-group">

                    <label class="form-label" for="status">
                        Attendance Status
                    </label>

                    <select
                    class="form-select"
                        name="status"
                        id="status"
                        required
                    >

                        <?php foreach ($validStatuses as $st): ?>

                            <option
                                value="<?= attendanceEscape($st) ?>"
                                <?= $st === 'Present' ? 'selected' : '' ?>
                            >
                                <?= attendanceEscape($st) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>


                <div class="form-group" id="checkInGroup">

                    <label class="form-label" for="check_in_time">
                        Check-in Time
                    </label>

                    <input
                    class="form-control"
                        type="time"
                        name="check_in_time"
                        id="check_in_time"
                    >

                </div>


                <div class="form-group" id="checkOutGroup">

                    <label class="form-label" for="check_out_time">
                        Check-out Time
                    </label>

                    <input
                    class="form-control"
                        type="time"
                        name="check_out_time"
                        id="check_out_time"
                    >

                </div>


                <div class="form-group full-width">

                    <label class="form-label" for="notes">
                        Notes
                    </label>

                    <input
                    class="form-control"
                        type="text"
                        name="notes"
                        id="notes"
                        placeholder="Optional notes"
                    >

                </div>


                <div class="button-area">

                    <button
                        type="submit"
                        class="btn btn-primary"
                        <?= empty($unmarkedInstructors) ? 'disabled' : '' ?>
                    >
                        Save Attendance
                    </button>

                    <?php if (empty($unmarkedInstructors)): ?>

                        <span class="text-muted small">
                            All available instructors have been marked today.
                        </span>

                    <?php endif; ?>

                </div>

            </form>

        </div>

    </section>


    <!-- =====================================================
         ATTENDANCE HISTORY
    ====================================================== -->

    <section class="card">

        <div class="card-header">
            <h5 class="mb-0">Attendance History</h5>
        </div>

        <div class="card-body">

            <!-- FILTERS -->

            <form method="get" class="attendance-history-filters">

                <div class="form-group">

                    <label class="form-label" for="filter_from">From</label>

                    <input
                    class="form-control"
                        type="date"
                        name="from"
                        id="filter_from"
                        value="<?= attendanceEscape($filterFrom) ?>"
                    >

                </div>


                <div class="form-group">

                    <label class="form-label" for="filter_to">To</label>

                    <input
                    class="form-control"
                        type="date"
                        name="to"
                        id="filter_to"
                        value="<?= attendanceEscape($filterTo) ?>"
                    >

                </div>


                <div class="form-group">

                    <label class="form-label" for="filter_instructor">Instructor</label>

                    <select
                    class="form-select"
                        name="instructor_id"
                        id="filter_instructor"
                    >

                        <option value="0">
                            All instructors
                        </option>

                        <?php foreach ($instructors as $ins): ?>

                            <option
                                value="<?= (int)$ins['id'] ?>"
                                <?= $filterInstructor === (int)$ins['id'] ? 'selected' : '' ?>
                            >
                                <?= attendanceEscape($ins['full_name']) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>


                <div class="form-group">

                    <label class="form-label" for="filter_status">Status</label>

                    <select
                    class="form-select"
                        name="status"
                        id="filter_status"
                    >

                        <option value="">All statuses</option>

                        <?php foreach ($validStatuses as $st): ?>

                            <option
                                value="<?= attendanceEscape($st) ?>"
                                <?= $filterStatus === $st ? 'selected' : '' ?>
                            >
                                <?= attendanceEscape($st) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>


                <div>
                    <button type="submit" class="btn btn-outline-primary btn-sm">
                        Filter
                    </button>
                </div>

            </form>


            <!-- HISTORY TABLE -->

            <div class="table-responsive">

                <table class="table table-hover align-middle">

                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Instructor</th>
                            <th>Employee ID</th>
                            <th>Status</th>
                            <th>Check-in</th>
                            <th>Check-out</th>
                            <th>Notes</th>
                            <th>Recorded by</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php if (empty($history)): ?>

                            <tr>
                                <td colspan="9" class="attendance-empty-row">
                                    No attendance records match the selected filters.
                                </td>
                            </tr>

                        <?php endif; ?>


                        <?php foreach ($history as $h): ?>

                            <?php
                            $attendanceId = (int)$h['id'];
                            $formId = 'attendance-update-' . $attendanceId;
                            ?>

                            <tr>

                                <td>
                                    <?= attendanceEscape(date('Y-m-d', strtotime($h['attendance_date']))) ?>
                                </td>


                                <td>
                                    <strong>
                                        <?= attendanceEscape($h['instructor_name']) ?>
                                    </strong>
                                </td>


                                <td>
                                    <?= attendanceEscape($h['employee_id']) ?>
                                </td>


                                <td>

                                    <form
                                        id="<?= attendanceEscape($formId) ?>"
                                        method="post"
                                    >

                                        <?= csrf_field() ?>

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="update_history"
                                        >

                                        <input
                                            type="hidden"
                                            name="attendance_id"
                                            value="<?= $attendanceId ?>"
                                        >

                                    </form>

                                    <select
                    class="form-select"
                                        name="status"
                                        form="<?= attendanceEscape($formId) ?>"
                                        class="table-input history-status"
                                        data-record="<?= $attendanceId ?>"
                                        required
                                    >

                                        <?php foreach ($validStatuses as $st): ?>

                                            <option
                                                value="<?= attendanceEscape($st) ?>"
                                                <?= $h['status'] === $st ? 'selected' : '' ?>
                                            >
                                                <?= attendanceEscape($st) ?>
                                            </option>

                                        <?php endforeach; ?>

                                    </select>

                                </td>


                                <td>

                                    <input
                    class="form-control"
                                        type="time"
                                        name="check_in_time"
                                        form="<?= attendanceEscape($formId) ?>"
                                        class="table-input history-check-in"
                                        data-record="<?= $attendanceId ?>"
                                        value="<?= attendanceEscape(
                                            $h['check_in_time']
                                                ? substr($h['check_in_time'], 0, 5)
                                                : ''
                                        ) ?>"
                                    >

                                </td>


                                <td>

                                    <input
                    class="form-control"
                                        type="time"
                                        name="check_out_time"
                                        form="<?= attendanceEscape($formId) ?>"
                                        class="table-input history-check-out"
                                        data-record="<?= $attendanceId ?>"
                                        value="<?= attendanceEscape(
                                            $h['check_out_time']
                                                ? substr($h['check_out_time'], 0, 5)
                                                : ''
                                        ) ?>"
                                    >

                                </td>


                                <td>

                                    <input
                    class="form-control"
                                        type="text"
                                        name="notes"
                                        form="<?= attendanceEscape($formId) ?>"
                                        class="table-input notes-input"
                                        value="<?= attendanceEscape($h['notes']) ?>"
                                        placeholder="Notes"
                                    >

                                </td>


                                <td>
                                    <?= attendanceEscape($h['recorded_by_name'] ?? '—') ?>
                                </td>


                                <td>

                                    <button
                                        type="submit"
                                        form="<?= attendanceEscape($formId) ?>"
                                        class="button button-small"
                                    >
                                        Update
                                    </button>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

            <p class="attendance-history-note">
                Showing up to 200 matching records.
                Existing attendance records can only be changed here.
            </p>

        </div>

    </section>


<script>
document.addEventListener('DOMContentLoaded', function () {

    // --------------------------------------------------------
    // DAILY ATTENDANCE: ABSENT STATUS
    // --------------------------------------------------------

    const dailyStatus = document.getElementById('status');

    const dailyCheckIn = document.getElementById('check_in_time');
    const dailyCheckOut = document.getElementById('check_out_time');

    const checkInGroup = document.getElementById('checkInGroup');
    const checkOutGroup = document.getElementById('checkOutGroup');

    function updateDailyTimeFields() {

        const isAbsent = dailyStatus.value === 'Absent';

        dailyCheckIn.disabled = isAbsent;
        dailyCheckOut.disabled = isAbsent;

        if (isAbsent) {
            dailyCheckIn.value = '';
            dailyCheckOut.value = '';
        }

        checkInGroup.classList.toggle('attendance-time-disabled', isAbsent);
        checkOutGroup.classList.toggle('attendance-time-disabled', isAbsent);
    }

    dailyStatus.addEventListener('change', updateDailyTimeFields);

    updateDailyTimeFields();


    // --------------------------------------------------------
    // ATTENDANCE HISTORY: ABSENT STATUS
    // --------------------------------------------------------

    const historyStatuses = document.querySelectorAll('.history-status');

    historyStatuses.forEach(function (statusSelect) {

        const recordId = statusSelect.dataset.record;

        const checkIn = document.querySelector(
            '.history-check-in[data-record="' + recordId + '"]'
        );

        const checkOut = document.querySelector(
            '.history-check-out[data-record="' + recordId + '"]'
        );

        function updateHistoryTimeFields() {

            const isAbsent = statusSelect.value === 'Absent';

            checkIn.disabled = isAbsent;
            checkOut.disabled = isAbsent;

            if (isAbsent) {
                checkIn.value = '';
                checkOut.value = '';
            }
        }

        statusSelect.addEventListener('change', updateHistoryTimeFields);

        updateHistoryTimeFields();

    });

});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
