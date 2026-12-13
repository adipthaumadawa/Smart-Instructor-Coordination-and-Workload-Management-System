<?php

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/role_check.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/dashboard_ui.php';

checkRole(ROLE_NON_ACADEMIC);

$pageTitle = 'Leave Notifications';
$currentUserId = (int)($_SESSION['user_id'] ?? 0);

function leaveNotificationH($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// Fetch only the notification content for the signed-in Non-Academic Staff user.
$stmt = $pdo->prepare("
    SELECT id, title, message, is_read, created_at
    FROM notifications
    WHERE user_id = :user_id AND type = 'leave'
    ORDER BY created_at DESC, id DESC
    LIMIT 100
");
$stmt->execute([':user_id' => $currentUserId]);
$notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Mark displayed notifications as read.
if ($currentUserId > 0 && !empty($notifications)) {
    $ids = array_map('intval', array_column($notifications, 'id'));
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $readStmt = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND type = 'leave' AND id IN ($placeholders)");
    $readStmt->execute(array_merge([$currentUserId], $ids));
}

include __DIR__ . '/../includes/header.php';
?>

<div class="leave-notifications-page">
    <div class="leave-notifications-header">
        <div>
            <h1>Leave Notifications</h1>
            <p>Notifications when instructors record leave.</p>
        </div>
        <div class="leave-notifications-count">
            <?= count($notifications) ?> notification<?= count($notifications) === 1 ? '' : 's' ?>
        </div>
    </div>

    <div class="leave-notifications-list">
        <?php if (empty($notifications)): ?>
            <div class="leave-notifications-empty">
                <h3>No notifications yet</h3>
            </div>
        <?php else: ?>
            <?php foreach ($notifications as $notification): ?>
                <article class="leave-notification-card">
                    <div class="leave-notification-top">
                        <div class="leave-notification-heading">
                            <span class="leave-notification-dot" aria-hidden="true"></span>
                            <h2><?= leaveNotificationH($notification['title'] ?: 'Instructor Leave Recorded') ?></h2>
                            <?php if ((int)$notification['is_read'] === 0): ?>
                                <span class="leave-notification-new">New</span>
                            <?php endif; ?>
                        </div>
                        <time><?= leaveNotificationH(formatDate($notification['created_at'], 'd M Y, h:i A')) ?></time>
                    </div>
                    <p class="leave-notification-message"><?= leaveNotificationH($notification['message']) ?></p>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<style>
.leave-notifications-page { width: 100%; }
.leave-notifications-header { display:flex; justify-content:space-between; align-items:center; gap:16px; margin-bottom:22px; }
.leave-notifications-header h1 { margin:0 0 6px; color:#172033; font-size:25px; font-weight:700; }
.leave-notifications-header p { margin:0; color:#64748b; font-size:14px; }
.leave-notifications-count { color:#334155; background:#f1f5f9; border:1px solid #e2e8f0; border-radius:7px; padding:7px 11px; font-size:13px; white-space:nowrap; }
.leave-notifications-list { display:flex; flex-direction:column; gap:14px; }
.leave-notification-card { background:#fff; border:1px solid #e2e8f0; border-left:4px solid #000a1e; border-radius:8px; padding:18px 20px; box-shadow:0 2px 7px rgba(15,23,42,.04); }
.leave-notification-top { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; }
.leave-notification-heading { display:flex; align-items:center; flex-wrap:wrap; gap:9px; }
.leave-notification-heading h2 { margin:0; color:#172033; font-size:16px; font-weight:700; }
.leave-notification-dot { width:9px; height:9px; border-radius:50%; background:#000a1e; flex:0 0 9px; }
.leave-notification-new { color:#fff; background:#000a1e; border-radius:4px; padding:3px 7px; font-size:11px; font-weight:700; }
.leave-notification-top time { color:#64748b; font-size:12px; white-space:nowrap; }
.leave-notification-message { margin:10px 0 14px; color:#475569; font-size:14px; }
.leave-notifications-empty { padding:38px 20px; text-align:center; background:#fff; border:1px solid #e2e8f0; border-radius:8px; }
.leave-notifications-empty h3 { margin:0 0 7px; color:#172033; font-size:17px; }
.leave-notifications-empty p { margin:0; color:#64748b; font-size:14px; }
@media (max-width:600px) { .leave-notifications-header { align-items:flex-start; flex-direction:column; } .leave-notification-top { flex-direction:column; } }
</style>

<?php include __DIR__ . '/../includes/footer.php'; ?>
