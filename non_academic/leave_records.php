<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/role_check.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/dashboard_ui.php';
require_once __DIR__ . '/../config/db.php';

checkRole(ROLE_NON_ACADEMIC);

$pageTitle = 'Leave Records';

$filterInstructor = trim((string)($_GET['instructor'] ?? ''));
$filterType = trim((string)($_GET['leave_type'] ?? ''));
$filterFrom = trim((string)($_GET['date_from'] ?? ''));
$filterTo = trim((string)($_GET['date_to'] ?? ''));

$validTypes = ['Casual', 'Medical', 'Duty', 'Other'];

// Load instructors for the instructor filter.
$instructorStmt = $pdo->query(
    "SELECT i.id, i.employee_id, u.full_name
     FROM instructors i
     INNER JOIN users u ON u.id = i.user_id
     ORDER BY u.full_name ASC"
);
$instructors = $instructorStmt->fetchAll(PDO::FETCH_ASSOC);

// Build the leave-record query. Status is intentionally not displayed or filtered.
$sql = "SELECT
            lr.id,
            lr.leave_type,
            lr.start_date,
            lr.end_date,
            lr.reason,
            lr.created_at,
            i.id AS instructor_id,
            i.employee_id,
            u.full_name AS instructor_name,
            (DATEDIFF(lr.end_date, lr.start_date) + 1) AS total_days
        FROM leave_records lr
        INNER JOIN instructors i ON i.id = lr.instructor_id
        INNER JOIN users u ON u.id = i.user_id
        WHERE 1 = 1";
$params = [];

if ($filterInstructor !== '' && ctype_digit($filterInstructor)) {
    $sql .= ' AND i.id = :instructor_id';
    $params[':instructor_id'] = (int)$filterInstructor;
}

if ($filterType !== '' && in_array($filterType, $validTypes, true)) {
    $sql .= ' AND lr.leave_type = :leave_type';
    $params[':leave_type'] = $filterType;
}

if ($filterFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterFrom)) {
    $sql .= ' AND lr.end_date >= :date_from';
    $params[':date_from'] = $filterFrom;
}

if ($filterTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterTo)) {
    $sql .= ' AND lr.start_date <= :date_to';
    $params[':date_to'] = $filterTo;
}

$sql .= ' ORDER BY lr.created_at DESC, lr.id DESC LIMIT 300';
$leaveStmt = $pdo->prepare($sql);
$leaveStmt->execute($params);
$leaves = $leaveStmt->fetchAll(PDO::FETCH_ASSOC);

function leaveRecordsDate($date, $format = 'd M Y')
{
    if (empty($date)) {
        return '—';
    }

    $timestamp = strtotime($date);
    return $timestamp ? date($format, $timestamp) : '—';
}

include __DIR__ . '/../includes/header.php';
?>

<style>
    .leave-records-page { width: 100%; }
    .leave-records-page .page-toolbar { margin-bottom: 22px; }
    .leave-records-page .page-toolbar h1 { margin: 0 0 6px; }
    .leave-records-page .page-toolbar p { margin: 0; color: var(--text-muted, #64748b); }
    .leave-records-card {
        background: var(--card-bg, #fff);
        border: 1px solid var(--border-color, #e5e7eb);
        border-radius: 12px;
        overflow: hidden;
    }
    .leave-records-card-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 18px 20px;
        border-bottom: 1px solid var(--border-color, #e5e7eb);
    }
    .leave-records-card-header h2 { margin: 0; font-size: 17px; font-weight: 700; }
    .leave-records-count { color: var(--text-muted, #64748b); font-size: 13px; }
    .leave-records-card-body { padding: 20px; }
    .leave-records-filters {
        display: grid;
        grid-template-columns: repeat(4, minmax(150px, 1fr)) auto;
        gap: 12px;
        align-items: end;
        margin-bottom: 20px;
    }
    .leave-records-field label {
        display: block;
        margin-bottom: 6px;
        font-size: 13px;
        font-weight: 600;
        color: var(--text-color, #334155);
    }
    .leave-records-field select,
    .leave-records-field input {
        width: 100%;
        min-height: 39px;
        padding: 8px 10px;
        border: 1px solid var(--border-color, #d1d5db);
        border-radius: 7px;
        background: var(--input-bg, #fff);
        color: var(--text-color, #1f2937);
        font: inherit;
        font-size: 13px;
    }
    .leave-records-actions { display: flex; gap: 8px; }
    /* Match the existing Attendance page button styling exactly. */
    /* High-specificity overrides prevent the shared stylesheet changing these buttons. */
    .leave-records-page .leave-records-actions button.button,
    .leave-records-page .leave-records-actions a.button {
        appearance: none !important;
        -webkit-appearance: none !important;
        display: inline-block !important;
        background-color: #000a1e !important;
        background-image: none !important;
        color: #ffffff !important;
        border: 1px solid #000a1e !important;
        border-radius: 7px !important;
        padding: 5px 9px !important;
        font-family: inherit !important;
        font-size: 12px !important;
        font-weight: 600 !important;
        line-height: 1.3 !important;
        text-decoration: none !important;
        box-shadow: none !important;
        cursor: pointer !important;
    }
    .leave-records-page .leave-records-actions button.button:hover,
    .leave-records-page .leave-records-actions a.button:hover {
        background-color: #001a3d !important;
        border-color: #001a3d !important;
        color: #ffffff !important;
    }
    .leave-records-page .leave-records-actions a.button-outline {
        background-color: #ffffff !important;
        color: #2463c5 !important;
        border: 1px solid #2463c5 !important;
    }
    .leave-records-page .leave-records-actions a.button-outline:hover {
        background-color: #eef4ff !important;
        color: #000a1e !important;
    }
    .leave-records-table-wrap { width: 100%; overflow-x: auto; }
    .leave-records-table { width: 100%; border-collapse: collapse; text-align: left; }
    .leave-records-table th,
    .leave-records-table td {
        padding: 12px 11px;
        border-bottom: 1px solid var(--border-color, #e5e7eb);
        vertical-align: top;
        font-size: 13px;
    }
    .leave-records-table th {
        background: var(--table-head-bg, #f8fafc);
        color: var(--text-muted, #475569);
        font-size: 12px;
        font-weight: 700;
        white-space: nowrap;
    }
    .leave-records-table tbody tr:hover { background: var(--table-hover, #f8fafc); }
    .leave-records-instructor { font-weight: 650; color: var(--text-color, #1e293b); }
    .leave-records-reason { min-width: 180px; max-width: 300px; white-space: pre-wrap; overflow-wrap: anywhere; }
    .leave-records-empty { padding: 28px 12px !important; text-align: center; color: var(--text-muted, #64748b); }
    .leave-records-note { margin: 15px 0 0; color: var(--text-muted, #64748b); font-size: 12px; }
    @media (max-width: 1000px) {
        .leave-records-filters { grid-template-columns: repeat(2, minmax(150px, 1fr)); }
    }
    @media (max-width: 600px) {
        .leave-records-card-header { align-items: flex-start; flex-direction: column; }
        .leave-records-card-body { padding: 14px; }
        .leave-records-filters { grid-template-columns: 1fr; }
        .leave-records-actions { flex-wrap: wrap; }
    }
</style>

<div class="leave-records-page">
    <div class="page-toolbar">
        <div>
            <h1>Instructor Leave Records</h1>
            <p>View leave details recorded by instructors.</p>
        </div>
    </div>

    <section class="leave-records-card">
        <div class="leave-records-card-header">
            <h2>All Leave Records</h2>
            <span class="leave-records-count">
                <?= count($leaves) ?> record<?= count($leaves) === 1 ? '' : 's' ?>
            </span>
        </div>

        <div class="leave-records-card-body">
            <form method="get" action="leave_records.php" class="leave-records-filters">
                <div class="leave-records-field">
                    <label for="instructor">Instructor</label>
                    <select name="instructor" id="instructor">
                        <option value="">All instructors</option>
                        <?php foreach ($instructors as $instructor): ?>
                            <option value="<?= (int)$instructor['id'] ?>"
                                <?= $filterInstructor === (string)$instructor['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($instructor['full_name'], ENT_QUOTES, 'UTF-8') ?>
                                (<?= htmlspecialchars($instructor['employee_id'], ENT_QUOTES, 'UTF-8') ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="leave-records-field">
                    <label for="leave_type">Leave type</label>
                    <select name="leave_type" id="leave_type">
                        <option value="">All types</option>
                        <?php foreach ($validTypes as $type): ?>
                            <option value="<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>"
                                <?= $filterType === $type ? 'selected' : '' ?>>
                                <?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="leave-records-field">
                    <label for="date_from">From date</label>
                    <input type="date" name="date_from" id="date_from"
                           value="<?= htmlspecialchars($filterFrom, ENT_QUOTES, 'UTF-8') ?>">
                </div>

                <div class="leave-records-field">
                    <label for="date_to">To date</label>
                    <input type="date" name="date_to" id="date_to"
                           value="<?= htmlspecialchars($filterTo, ENT_QUOTES, 'UTF-8') ?>">
                </div>

                <div class="leave-records-actions">
                    <button type="submit" class="button leave-filter-button"
                            style="background: #000a1e !important; background-color: #000a1e !important; background-image: none !important; color: #ffffff !important; border: 1px solid #000a1e !important; border-radius: 7px !important; padding: 5px 9px !important; font-size: 12px !important; line-height: 1.2 !important;">Filter</button>
                    <a href="leave_records.php" class="button button-outline">Reset</a>
                </div>
            </form>

            <div class="leave-records-table-wrap">
                <table class="leave-records-table">
                    <thead>
                        <tr>
                            <th>Instructor</th>
                            <th>Employee ID</th>
                            <th>Leave type</th>
                            <th>Start date</th>
                            <th>End date</th>
                            <th>Days</th>
                            <th>Reason / notes</th>
                            <th>Recorded on</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$leaves): ?>
                            <tr>
                                <td colspan="8" class="leave-records-empty">No leave records found.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($leaves as $leave): ?>
                                <tr>
                                    <td class="leave-records-instructor">
                                        <?= htmlspecialchars($leave['instructor_name'], ENT_QUOTES, 'UTF-8') ?>
                                    </td>
                                    <td><?= htmlspecialchars($leave['employee_id'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($leave['leave_type'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= leaveRecordsDate($leave['start_date']) ?></td>
                                    <td><?= leaveRecordsDate($leave['end_date']) ?></td>
                                    <td>
                                        <?= (int)$leave['total_days'] ?>
                                        <?= (int)$leave['total_days'] === 1 ? 'day' : 'days' ?>
                                    </td>
                                    <td class="leave-records-reason">
                                        <?php if (trim((string)$leave['reason']) !== ''): ?>
                                            <?= htmlspecialchars($leave['reason'], ENT_QUOTES, 'UTF-8') ?>
                                        <?php else: ?>
                                            <span aria-label="No reason provided">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= leaveRecordsDate($leave['created_at'], 'd M Y, H:i') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <p class="leave-records-note">View-only page. Leave status and approval controls are not shown here.</p>
        </div>
    </section>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
