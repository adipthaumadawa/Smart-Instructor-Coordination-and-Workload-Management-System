<?php
/**
 * Instructor - Workload Summary
 * Smart Instructor Coordination and Workload Management System
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/role_check.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/dashboard_ui.php';
require_once __DIR__ . '/../includes/ucsc/WorkloadService.php';
require_once __DIR__ . '/../includes/ucsc/InstructorWorkloadAccess.php';

checkRole(ROLE_INSTRUCTOR);
if (!canPerformAction('ucsc_view_own_workload')) {
    http_response_code(403);
    exit('Access denied.');
}

$sessionInstructorId = sic_current_instructor_id();
if (!$sessionInstructorId) {
    $_SESSION['error'] = 'No instructor profile is linked to your account. Please contact the administrator.';
    header('Location: ' . app_url('instructor/dashboard.php'));
    exit;
}
$instructorId = UcscInstructorWorkloadAccess::resolveInstructorId(
    getCurrentRoleId(),
    $sessionInstructorId,
    ROLE_INSTRUCTOR
);

// UCSC semester workload is a separate, read-only published measurement.
// The current instructor identity always comes from the authenticated session.
$ucscTerms = [];
$ucscTerm = null;
$ucscSummary = null;
$ucscUnavailable = false;
$ucscSelectionError = '';
$ucscService = new UcscWorkloadService(new UcscWorkloadRepository($pdo));
try {
    $ucscTerms = $ucscService->listPublishedTermsForInstructor((string)$instructorId);
    $requestedTerm = isset($_GET['term']) && is_string($_GET['term']) ? $_GET['term'] : null;
    $ucscTerm = UcscInstructorWorkloadAccess::selectPublishedTerm($ucscTerms, $requestedTerm);
    if ($ucscTerm !== null) {
        $ucscSummary = $ucscService->getPublishedInstructorSemesterSummary(
            $ucscTerm['id'],
            $ucscTerm['revision'],
            (string)$instructorId
        );
    }
} catch (InvalidArgumentException|OutOfBoundsException $e) {
    $ucscSelectionError = 'The selected academic term is not available. Choose one of your listed published terms.';
} catch (Throwable $e) {
    // Keep the established operational workload page usable if academic tables
    // have not been deployed or an academic read fails. Never substitute zero.
    $ucscUnavailable = true;
    error_log('UCSC instructor workload read unavailable.');
}

// Instructor's own max weekly hours (falls back to system default)
$stmt = $pdo->prepare("SELECT max_weekly_hours FROM instructors WHERE id = ?");
$stmt->execute([$instructorId]);
$maxWeekly = (float)($stmt->fetchColumn() ?: DEFAULT_MAX_WEEKLY_HOURS);

// This week's workload (Mon-Sun containing today)
$weekStart = date('Y-m-d', strtotime('monday this week'));
$weekEnd = date('Y-m-d', strtotime('sunday this week'));
$weekHours = calculateWorkload($instructorId, $weekStart, $weekEnd);
$weekPercent = $maxWeekly > 0 ? min(100, round(($weekHours / $maxWeekly) * 100, 1)) : 0;

// This month's workload
$monthStart = date('Y-m-01');
$monthEnd = date('Y-m-t');
$monthHours = calculateWorkload($instructorId, $monthStart, $monthEnd);

// Breakdown by task type for this month
$stmt2 = $pdo->prepare("
    SELECT tt.name AS type_name, COUNT(ta.id) AS task_count, COALESCE(SUM(ta.duration_hours),0) AS total_hours
    FROM task_assignments ta
    JOIN task_types tt ON ta.task_type_id = tt.id
    WHERE ta.instructor_id = :iid
      AND ta.is_presentation_panel = 0
      AND ta.status IN ('Assigned','Accepted','Completed')
      AND ta.scheduled_date BETWEEN :from_date AND :to_date
    GROUP BY tt.id, tt.name
    ORDER BY total_hours DESC
");
$stmt2->execute([':iid' => $instructorId, ':from_date' => $monthStart, ':to_date' => $monthEnd]);
$breakdown = $stmt2->fetchAll();

// Daily hours this week (for the mini bar view)
$stmt3 = $pdo->prepare("
    SELECT scheduled_date, COALESCE(SUM(duration_hours),0) AS hours
    FROM task_assignments
    WHERE instructor_id = :iid
      AND is_presentation_panel = 0
      AND status IN ('Assigned','Accepted','Completed')
      AND scheduled_date BETWEEN :from_date AND :to_date
    GROUP BY scheduled_date
");
$stmt3->execute([':iid' => $instructorId, ':from_date' => $weekStart, ':to_date' => $weekEnd]);
$dailyRaw = $stmt3->fetchAll(PDO::FETCH_KEY_PAIR);
$dailyHours = [];
for ($i = 0; $i < 7; $i++) {
    $d = date('Y-m-d', strtotime($weekStart . " +{$i} day"));
    $dailyHours[$d] = (float)($dailyRaw[$d] ?? 0);
}
$maxDay = max(array_merge($dailyHours, [1]));

$pageTitle = 'Workload Summary';
include __DIR__ . '/../includes/header.php';
?>

            <div class="page-toolbar">
                <div>
                    <h1>Workload Summary</h1>
                    <p>Your operational weekly and monthly working hours, calculated from assigned tasks.</p>
                </div>
            </div>

            <?php if (isset($_SESSION['error'])): ?>
                <div class="alert alert-danger"><?= htmlspecialchars($_SESSION['error']); unset($_SESSION['error']); ?></div>
            <?php endif; ?>

            <div class="row g-4 mb-1">
                <div class="col-md-4">
                    <div class="card"><div class="card-body">
                        <p class="text-muted small mb-1">This Week's Working Hours</p>
                        <h3 class="mb-0"><?= $weekHours ?> / <?= $maxWeekly ?> hrs</h3>
                        <p class="small mt-1"><?= $weekPercent ?>% of your weekly working hours capacity</p>
                    </div></div>
                </div>
                <div class="col-md-4">
                    <div class="card"><div class="card-body">
                        <p class="text-muted small mb-1">This Month's Working Hours</p>
                        <h3 class="mb-0"><?= $monthHours ?> hrs</h3>
                        <p class="small mt-1">Total assigned operational working hours</p>
                    </div></div>
                </div>
                <div class="col-md-4">
                    <div class="card"><div class="card-body">
                        <p class="text-muted small mb-1">Status</p>
                        <h3 class="mb-0">
                            <?php if ($weekPercent >= 90): ?>
                                <span class="badge bg-danger">Overloaded</span>
                            <?php elseif ($weekPercent >= 70): ?>
                                <span class="badge bg-warning">High</span>
                            <?php else: ?>
                                <span class="badge bg-success">Balanced</span>
                            <?php endif; ?>
                        </h3>
                        <p class="small mt-1">Based on this week's working hours</p>
                    </div></div>
                </div>
            </div>

            <p class="small text-muted mb-3">
                Note: Presentation panel duties are not counted toward normal working-hours calculations. All hour figures on this page are working hours (hours actually assigned to teaching/task duties), not clock-in/attendance time.
            </p>

            <section class="card mb-4" aria-labelledby="ucsc-workload-heading">
                <div class="card-header"><h5 id="ucsc-workload-heading" class="mb-0">UCSC Academic Workload</h5></div>
                <div class="card-body">
                    <p class="small text-muted">Published semester-level academic workload. This is separate from your operational weekly and monthly hours above.</p>
                    <?php if ($ucscUnavailable): ?>
                        <div class="alert alert-warning mb-0">Published academic workload is currently unavailable. Operational workload information remains available above.</div>
                    <?php elseif ($ucscSelectionError !== ''): ?>
                        <div class="alert alert-warning"><?= htmlspecialchars($ucscSelectionError, ENT_QUOTES, 'UTF-8') ?></div>
                    <?php endif; ?>

                    <?php if (!$ucscUnavailable && $ucscTerms): ?>
                        <form method="get" class="row g-2 align-items-end mb-3">
                            <div class="col-md-8">
                                <label class="form-label" for="ucsc-term">Published academic term</label>
                                <select class="form-select" id="ucsc-term" name="term" required>
                                    <option value="">Select a term</option>
                                    <?php foreach ($ucscTerms as $termOption):
                                        $termKey = UcscInstructorWorkloadAccess::termKey($termOption['id'], $termOption['revision']);
                                        $termLabel = $termOption['academic_year'] . ' — Semester ' . $termOption['semester'] . ' — Revision ' . $termOption['revision'];
                                    ?>
                                        <option value="<?= htmlspecialchars($termKey, ENT_QUOTES, 'UTF-8') ?>" <?= $ucscTerm && $ucscTerm['id'] === $termOption['id'] && $ucscTerm['revision'] === $termOption['revision'] ? 'selected' : '' ?>><?= htmlspecialchars($termLabel, ENT_QUOTES, 'UTF-8') ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-auto"><button type="submit" class="btn btn-outline-primary">View workload</button></div>
                        </form>
                    <?php elseif (!$ucscUnavailable && !$ucscTerms): ?>
                        <p class="mb-0 text-muted">No published academic workload is available for your instructor profile.</p>
                    <?php endif; ?>

                    <?php if ($ucscSummary !== null):
                        $academic = $ucscSummary['workload'];
                        $stateLabels = [
                            'confirmed' => 'Confirmed workload',
                            'confirmed_zero' => 'Confirmed zero workload',
                            'partial' => 'Known partial workload; coverage is not confirmed',
                            'coverage_pending' => 'Instructor roster confirmation is pending',
                            'incomplete' => 'Some academic workload inputs are incomplete',
                            'coverage_unavailable' => 'Academic workload coverage is unavailable',
                        ];
                        $categoryLabels = [
                            'lecture' => 'Lectures', 'practical' => 'Practicals', 'tutorial' => 'Tutorials',
                            'assignment_marking' => 'Assignment marking', 'lecture_coordination' => 'Lecture coordination',
                            'project_coordination' => 'Project coordination',
                        ];
                    ?>
                        <div class="d-flex flex-wrap gap-4 mb-3">
                            <div><span class="text-muted small d-block">Academic workload state</span><strong><?= htmlspecialchars($stateLabels[$academic['workload_state']] ?? 'Workload status unavailable', ENT_QUOTES, 'UTF-8') ?></strong></div>
                            <div><span class="text-muted small d-block">Confirmed semester total</span><strong><?= $academic['total_hours'] === null ? 'Not confirmed' : htmlspecialchars($academic['total_hours'], ENT_QUOTES, 'UTF-8') . ' hrs' ?></strong></div>
                            <div><span class="text-muted small d-block">Known allocated amount</span><strong><?= htmlspecialchars($academic['known_hours'], ENT_QUOTES, 'UTF-8') ?> hrs</strong></div>
                            <div><span class="text-muted small d-block">Formula version</span><strong><?= htmlspecialchars($ucscSummary['term']['formula_version'], ENT_QUOTES, 'UTF-8') ?></strong></div>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead><tr><th>Academic activity</th><th>Confirmed hours</th><th>Known allocated hours</th><th>Activities</th></tr></thead>
                                <tbody>
                                    <?php foreach ($categoryLabels as $category => $label): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></td>
                                            <td><?= $academic['hours'][$category] === null ? 'Not confirmed' : htmlspecialchars($academic['hours'][$category], ENT_QUOTES, 'UTF-8') ?></td>
                                            <td><?= htmlspecialchars($academic['known_hours_by_category'][$category], ENT_QUOTES, 'UTF-8') ?></td>
                                            <td><?= (int)$academic['counts'][$category] ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <p class="small text-muted mt-2 mb-0">Only the authenticated instructor’s roster and allocations for this exact published revision are shown. Draft revisions are not listed.</p>
                    <?php endif; ?>
                </div>
            </section>

            <div class="card mb-20px">
                <div class="card-header"><h5>Daily Working Hours This Week</h5></div>
                <div class="card-body">
                    <div class="d-flex align-items-end gap-3 daily-chart">
                        <?php foreach ($dailyHours as $date => $hrs): ?>
                            <div class="d-flex flex-column align-items-center daily-chart-col">
                                <div class="daily-bar" style="--bar-height:<?= (int)round(($hrs / $maxDay) * 100) ?>px"></div>
                                <span class="small text-muted mt-1"><?= date('D', strtotime($date)) ?></span>
                                <span class="small fw-bold"><?= $hrs ?>h</span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h5>Working Hours Breakdown by Task Type (This Month)</h5></div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle">
                            <thead><tr><th>Task Type</th><th>Number of Tasks</th><th>Total Working Hours</th></tr></thead>
                            <tbody>
                                <?php if (empty($breakdown)): ?>
                                    <tr><td colspan="3" class="text-muted">No working hours recorded this month.</td></tr>
                                <?php endif; ?>
                                <?php foreach ($breakdown as $b): ?>
                                    <tr>
                                        <td data-label="Type"><?= htmlspecialchars($b['type_name']) ?></td>
                                        <td data-label="Count"><?= (int)$b['task_count'] ?></td>
                                        <td data-label="Working Hours"><?= $b['total_hours'] ?> hrs</td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
