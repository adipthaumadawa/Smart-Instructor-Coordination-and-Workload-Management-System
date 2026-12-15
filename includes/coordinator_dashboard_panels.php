<?php
// Render only inside the authenticated Coordinator dashboard.
if (empty($isCoordinatorDashboard)) return;
$coordinatorLeaveStmt = $pdo->query(
    "SELECT lr.id, lr.leave_type, lr.start_date, lr.end_date,
            lr.status, lr.duration_type, lr.half_day_session,
            u.full_name, u.avatar_url
     FROM leave_records lr
     INNER JOIN instructors i ON i.id = lr.instructor_id
     INNER JOIN users u ON u.id = i.user_id
     ORDER BY lr.created_at DESC, lr.id DESC
     LIMIT 5"
);
$coordinatorLeaveRequests = $coordinatorLeaveStmt->fetchAll(PDO::FETCH_ASSOC);

$coordinatorReplacementStmt = $pdo->query(
    "SELECT
            req_u.full_name AS requester_name,
            ta.scheduled_date, ta.start_time, ta.end_time,
            COALESCE(atr.title, tt.name, 'Academic Task') AS task_title
     FROM replacement_requests rr
     INNER JOIN instructors req_i
        ON req_i.id = rr.requested_by_instructor_id
     INNER JOIN users req_u
        ON req_u.id = req_i.user_id
     LEFT JOIN task_assignments ta
        ON ta.id = rr.task_assignment_id
     LEFT JOIN task_types tt
        ON tt.id = ta.task_type_id
     LEFT JOIN additional_task_requests atr
        ON atr.id = ta.additional_task_request_id
     WHERE rr.status = 'Pending'
     ORDER BY rr.created_at DESC, rr.id DESC
     LIMIT 5"
);
$coordinatorReplacementAlerts = $coordinatorReplacementStmt->fetchAll(PDO::FETCH_ASSOC);

$coordinatorHallStmt = $pdo->query(
    "SELECT lhb.id, lhb.booking_date, lhb.start_time, lhb.end_time,
            lhb.purpose, lhb.required_capacity, lhb.status,
            lr.room_name, lr.room_type, lr.capacity
     FROM lecture_hall_bookings lhb
     INNER JOIN lecture_rooms lr ON lr.id = lhb.room_id
     WHERE (lhb.booking_date > CURDATE() OR (lhb.booking_date = CURDATE() AND lhb.end_time > CURTIME()))
       AND lhb.status IN ('Confirmed', 'Pending')
     ORDER BY lhb.booking_date ASC, lhb.start_time ASC
     LIMIT 5"
);
$coordinatorHallBookings = $coordinatorHallStmt->fetchAll(PDO::FETCH_ASSOC);
?>
    <div class="dash-grid-row2">

    <!-- Recent Leave Requests -->
    <div class="d-card">
        <div class="section-head">
            <h2 class="section-title"><?= sic_icon('user-check') ?>Leave Requests</h2>
            <a href="<?= app_url('coordinator/leave_records.php') ?>" class="section-link">
                <?= sic_icon('eye') ?>View all
            </a>
        </div>

        <div class="leave-list">
            <?php if (!empty($coordinatorLeaveRequests)): ?>
                <?php foreach ($coordinatorLeaveRequests as $li => $leave): ?>
                    <?php
                    $avatarBg = $avatarColors[$li % count($avatarColors)];
                    $leaveName = $leave['full_name'] ?? 'Instructor';
                    $leaveInitial = strtoupper(substr($leaveName, 0, 1));
                    $leaveStart = !empty($leave['start_date']) ? date('d M Y', strtotime($leave['start_date'])) : '—';
                    $leaveEnd = !empty($leave['end_date']) ? date('d M Y', strtotime($leave['end_date'])) : '—';
                    $leaveStatus = $leave['status'] ?? 'Pending';
                    $leaveStatusClass = $leaveStatus === 'Approved' ? 's-pill-green'
                        : ($leaveStatus === 'Rejected' || $leaveStatus === 'Cancelled' ? 's-pill-red' : 's-pill-orange');
                    $leaveTypeClass = ($leave['leave_type'] ?? '') === 'Medical' ? 's-pill-blue' : 's-pill-teal';
                    ?>
                    <div class="leave-item">
                        <div class="lv-avatar" style="--avatar-bg:<?= $avatarBg ?>">
                            <?php if (!empty($leave['avatar_url'])): ?>
                                <img src="<?= htmlspecialchars(app_url($leave['avatar_url']), ENT_QUOTES, 'UTF-8') ?>"
                                     alt="<?= htmlspecialchars($leaveName, ENT_QUOTES, 'UTF-8') ?>">
                            <?php else: ?>
                                <?= htmlspecialchars($leaveInitial) ?>
                            <?php endif; ?>
                        </div>
                        <div class="lv-info">
                            <span class="lv-name"><?= htmlspecialchars($leaveName) ?></span>
                            <span class="lv-date">
                                <?= htmlspecialchars($leaveStart) ?> – <?= htmlspecialchars($leaveEnd) ?>
                                <?php if (($leave['duration_type'] ?? 'Full Day') === 'Half Day'): ?>
                                    (Half Day<?= !empty($leave['half_day_session']) ? ' - ' . htmlspecialchars($leave['half_day_session']) : '' ?>)
                                <?php endif; ?>
                            </span>
                        </div>
                        <div class="lv-badges">
                            <span class="s-pill <?= $leaveTypeClass ?>"><?= htmlspecialchars($leave['leave_type'] ?? 'Leave') ?></span>
                            <span class="s-pill <?= $leaveStatusClass ?>"><?= htmlspecialchars($leaveStatus) ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p class="text-muted text-center py-3 mb-0">No leave requests have been submitted yet.</p>
            <?php endif; ?>
        </div>
    </div>


    <!-- Urgent Replacement Alerts -->
    <div class="d-card">
        <div class="section-head">
            <h2 class="section-title"><?= sic_icon('warning') ?>Replacement Alerts</h2>
            <a href="<?= app_url('coordinator/replacements.php') ?>" class="section-link"><?= sic_icon('eye') ?>View all</a>
        </div>
        <div class="alert-list">
            <?php if (!empty($coordinatorReplacementAlerts)): ?>
                <?php foreach ($coordinatorReplacementAlerts as $alert): ?>
                    <?php
                    $alertDate = !empty($alert['scheduled_date']) ? date('d M Y', strtotime($alert['scheduled_date'])) : 'Date not set';
                    $alertTime = '';
                    if (!empty($alert['start_time']) && !empty($alert['end_time'])) {
                        $alertTime = date('h:i A', strtotime($alert['start_time'])) . ' – ' . date('h:i A', strtotime($alert['end_time']));
                    }
                    ?>
                    <div class="alert-item">
                        <div class="alert-icon-wrap"><?= sic_icon('warning') ?></div>
                        <div class="alert-info">
                            <span class="alert-course"><?= htmlspecialchars($alert['task_title'] ?? 'Replacement request') ?></span>
                            <span class="alert-meta">
                                <?= htmlspecialchars($alert['requester_name'] ?? 'Instructor') ?>
                                · <?= htmlspecialchars($alertDate) ?>
                                <?= $alertTime !== '' ? ' · ' . htmlspecialchars($alertTime) : '' ?>
                            </span>
                        </div>
                        <span class="s-pill s-pill-orange">Pending</span>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p class="text-muted text-center py-3 mb-0">
                    No pending replacement requests.
                </p>
            <?php endif; ?>
        </div>
    </div>


    <!-- Lecture Hall Bookings -->
    <div class="d-card">

        <div class="section-head">
            <h2 class="section-title">
                <?= sic_icon('building') ?>Hall Bookings
            </h2>

            <a href="<?= app_url('coordinator/lecture_hall_booking.php') ?>" class="section-link">
                <?= sic_icon('eye') ?>View all
            </a>
        </div>

        <div class="venue-list">
            <?php if (!empty($coordinatorHallBookings)): ?>
                <?php foreach ($coordinatorHallBookings as $booking): ?>
                    <div class="venue-item">
                        <div class="venue-row1">
                            <span class="venue-name">
                                <?= htmlspecialchars($booking['room_name'] ?? 'Lecture Room') ?>
                                <small class="text-muted">(<?= htmlspecialchars($booking['room_type'] ?? '') ?>)</small>
                            </span>
                            <span class="s-pill <?= ($booking['status'] ?? '') === 'Confirmed' ? 's-pill-green' : 's-pill-orange' ?>">
                                <?= htmlspecialchars($booking['status'] ?? 'Pending') ?>
                            </span>
                        </div>
                        <div class="venue-row2">
                            <span class="venue-sessions">
                                <?= !empty($booking['booking_date']) ? date('d M Y', strtotime($booking['booking_date'])) : '—' ?>
                                · <?= !empty($booking['start_time']) ? date('h:i A', strtotime($booking['start_time'])) : '—' ?>
                                – <?= !empty($booking['end_time']) ? date('h:i A', strtotime($booking['end_time'])) : '—' ?>
                            </span>
                        </div>
                        <div class="venue-row2">
                            <span class="venue-sessions">
                                <?= htmlspecialchars($booking['purpose'] ?? '') ?>
                                · Capacity: <?= (int)($booking['required_capacity'] ?? 0) ?>
                            </span>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p class="text-muted text-center py-3 mb-0">
                    No upcoming hall bookings.
                </p>
            <?php endif; ?>
        </div>
    </div>

</div>
