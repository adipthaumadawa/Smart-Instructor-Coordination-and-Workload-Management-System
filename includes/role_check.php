<?php
/** Role-Based Access Control */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/ucsc/WorkloadRoleAuthorization.php';

function checkRole($allowedRoles, $redirect = true) {
    requireLogin();
    $authenticatedUser = getCurrentUser();
    if (!$authenticatedUser
        || ($authenticatedUser['status'] ?? null) !== 'active'
        || (int)$authenticatedUser['role_id'] !== (int)($_SESSION['role_id'] ?? 0)) {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        if (ini_get('session.use_cookies')) {
            $cookie = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $cookie['path'], $cookie['domain'], $cookie['secure'], $cookie['httponly']);
        }
        header('Location: ' . app_url('auth/login.php'));
        exit;
    }
    if (sic_maintenance_mode() && getCurrentRoleId() !== ROLE_ADMIN) {
        http_response_code(503);
        include __DIR__ . '/maintenance.php';
        exit();
    }
    $currentRole = getCurrentRoleId();
    $allowedRoles = is_array($allowedRoles) ? array_map('intval', $allowedRoles) : [(int)$allowedRoles];
    $hasAccess = in_array((int)$currentRole, $allowedRoles, true);
    if (!$hasAccess) {
        if ($redirect) {
            $_SESSION['error'] = 'Access Denied. You do not have permission to view this page.';
            header('Location: ' . getDashboardPath($currentRole));
            exit();
        }
        return false;
    }
    return true;
}

function getDashboardPath($roleId) {
    switch ((int)$roleId) {
        case ROLE_ADMIN: return app_url('admin/dashboard.php');
        case ROLE_INSTRUCTOR: return app_url('instructor/dashboard.php');
        case ROLE_COORDINATOR: return project_file_exists('coordinator/dashboard.php') ? app_url('coordinator/dashboard.php') : app_url('auth/login.php');
        case ROLE_CHIEF_COORDINATOR: return project_file_exists('chief_coordinator/dashboard.php') ? app_url('chief_coordinator/dashboard.php') : app_url('auth/login.php');
        case ROLE_NON_ACADEMIC: return app_url('non_academic/dashboard.php');
        case ROLE_PROJECT_COORDINATOR: return app_url('project_coordinator/coordinator_dashboard.php');
        case ROLE_DIRECTOR: return project_file_exists('director/dashboard.php') ? app_url('director/dashboard.php') : app_url('auth/login.php');
        default: return app_url('auth/login.php');
    }
}

function canPerformAction($action) {
    $role = getCurrentRoleId();
    if (is_string($action) && UcscWorkloadRoleAuthorization::supports($action)) {
        $policy = new UcscWorkloadRoleAuthorization([
            'instructor' => ROLE_INSTRUCTOR,
            'coordinator' => ROLE_COORDINATOR,
            'chief_coordinator' => ROLE_CHIEF_COORDINATOR,
            'director' => ROLE_DIRECTOR,
        ]);
        return $role !== null && $policy->allows($action, (int)$role);
    }
    $permissions = [
        'manage_users' => [ROLE_ADMIN],
        'manage_roles' => [ROLE_ADMIN],
        'view_activity_logs' => [ROLE_ADMIN],
        'assign_tasks' => [ROLE_COORDINATOR, ROLE_CHIEF_COORDINATOR],
        'handle_replacements' => [ROLE_COORDINATOR, ROLE_CHIEF_COORDINATOR],
        'view_smart_suggestions' => [ROLE_COORDINATOR, ROLE_CHIEF_COORDINATOR],
        'record_leave' => [ROLE_INSTRUCTOR],
        'request_replacement' => [ROLE_INSTRUCTOR],
        'create_presentation' => [ROLE_PROJECT_COORDINATOR],
        'assign_panel' => [ROLE_PROJECT_COORDINATOR],
        'view_only' => [ROLE_DIRECTOR],
    ];
    return isset($permissions[$action]) && in_array((int)$role, $permissions[$action], true);
}
?>
