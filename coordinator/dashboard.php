<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/role_check.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/dashboard_ui.php';

// Only instructor coordinators can access this dashboard.
checkRole(ROLE_COORDINATOR);

$pageTitle = 'Instructor Coordinator Dashboard';
include __DIR__ . '/../includes/header.php';

sic_render_dashboard(
    'Instructor Coordinator Dashboard',
    'Manage instructor availability, additional task requests, urgent replacements, workload, and schedules.',
    sic_dashboard_cards('coordinator'),
    app_url('coordinator/additional_tasks.php'),
    'New Task'
);
?>
<div class="alert alert-info mt-3"><strong>Academic workload mapping</strong> is managed separately from operational timetable edits. Changes are reconciled only through an explicit draft mapping action. <a href="<?= htmlspecialchars(app_url('coordinator/academic_mapping.php'),ENT_QUOTES,'UTF-8') ?>">Open academic mapping</a>.</div>
<div class="alert alert-secondary">Smart suggestions continue to rank by operational workload after existing availability, eligibility, leave and conflict checks. Academic ranking is unavailable to this role under the approved distribution permissions.</div>
<?php

include __DIR__ . '/../includes/footer.php';
?>
