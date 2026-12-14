<?php
declare(strict_types=1);
require_once __DIR__.'/../config/config.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/role_check.php';
require_once __DIR__.'/../includes/functions.php';
checkRole(ROLE_DIRECTOR);
require __DIR__.'/../chief_coordinator/academic_workload.php';
