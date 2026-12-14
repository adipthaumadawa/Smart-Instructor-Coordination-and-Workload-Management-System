<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/role_check.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/dashboard_ui.php';

checkRole(ROLE_CHIEF_COORDINATOR);

$pageTitle = "Chief Instructor Coordinator Dashboard";
include __DIR__ . '/../includes/header.php';

sic_render_dashboard(
    "Chief Instructor Coordinator Dashboard",
    "Monitor instructor allocations, workload, replacement requests, reports, and department-wide coordination.",
    sic_dashboard_cards('chief'),
    app_url('chief_coordinator/reports.php'),
    "View Reports"
);
?>
<div class="alert alert-info mt-3">UCSC academic workload is a published semester measure, separate from weekly operational workload. <a href="<?= htmlspecialchars(app_url('chief_coordinator/academic_workload.php'),ENT_QUOTES,'UTF-8') ?>">View a published distribution</a> · <a href="<?= htmlspecialchars(app_url('chief_coordinator/academic_roster.php'),ENT_QUOTES,'UTF-8') ?>">Review draft roster coverage</a>.</div>
<?php

include __DIR__ . '/../includes/footer.php';
?>
