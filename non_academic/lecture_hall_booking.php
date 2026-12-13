<?php

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/role_check.php';
require_once __DIR__ . '/../includes/functions.php';

checkRole(ROLE_NON_ACADEMIC);

$userId = (int)($_SESSION['user_id'] ?? 0);
$pageTitle = 'Lecture Hall Booking';
$today = date('Y-m-d');
$error = '';
$success = $_SESSION['booking_success'] ?? '';
unset($_SESSION['booking_success']);

function h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function validBookingInputs(string $date, string $start, string $end, $capacity): ?string {
    $parsed = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) return 'Please select a valid date.';
    if ($date < date('Y-m-d')) return 'Booking date cannot be in the past.';
    if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $start) ||
        !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $end)) return 'Please enter valid start and end times.';
    if ($end <= $start) return 'End time must be after start time.';
    if (!is_numeric($capacity) || (int)$capacity < 1 || (string)(int)$capacity !== (string)$capacity) {
        return 'Required capacity must be a positive whole number.';
    }
    return null;
}

function findAvailableRooms(PDO $pdo, string $date, string $start, string $end, int $capacity, string $roomType = ''): array {
    $sql = "
        SELECT lr.id, lr.room_name, lr.room_type, lr.capacity
        FROM lecture_rooms lr
        WHERE lr.status = 'Available'
          AND lr.capacity >= :capacity
          AND NOT EXISTS (
              SELECT 1
              FROM lecture_hall_bookings bh
              WHERE bh.room_id = lr.id
                AND bh.status IN ('Confirmed', 'Pending')
                AND bh.booking_date = :booking_date
                AND bh.start_time < :end_time
                AND bh.end_time > :start_time
          )
    ";
    $params = [
        ':capacity' => $capacity,
        ':booking_date' => $date,
        ':end_time' => $end,
        ':start_time' => $start
    ];
    if ($roomType !== '') {
        $sql .= ' AND lr.room_type = :room_type';
        $params[':room_type'] = $roomType;
    }
    $sql .= ' ORDER BY lr.capacity ASC, lr.room_name ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/* Independent availability checker */
$checkDate = $_POST['check_date'] ?? $today;
$checkStart = $_POST['check_start_time'] ?? '';
$checkEnd = $_POST['check_end_time'] ?? '';
$checkCapacity = $_POST['check_capacity'] ?? '';
$checkType = $_POST['check_room_type'] ?? '';
$availabilityChecked = false;
$availableForCheck = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    if ($action === 'check_availability') {
        $validation = validBookingInputs($checkDate, $checkStart, $checkEnd, $checkCapacity);
        if ($validation !== null) {
            $error = $validation;
        } elseif ($checkType !== '' && !in_array($checkType, ['Lecture Hall', 'Laboratory', 'Tutorial Room', 'Seminar Room'], true)) {
            $error = 'Please select a valid room type.';
        } else {
            $availabilityChecked = true;
            $availableForCheck = findAvailableRooms($pdo, $checkDate, $checkStart, $checkEnd, (int)$checkCapacity, $checkType);
        }
    }

    /* Booking room list is loaded by this form, not by the availability checker. */
    if ($action === 'load_booking_rooms') {
        $bookingDate = trim($_POST['booking_date'] ?? '');
        $bookingStart = trim($_POST['booking_start_time'] ?? '');
        $bookingEnd = trim($_POST['booking_end_time'] ?? '');
        $bookingCapacity = trim($_POST['booking_capacity'] ?? '');
        $bookingType = trim($_POST['booking_room_type'] ?? '');
        $bookingPurpose = trim($_POST['booking_purpose'] ?? '');
        $validation = validBookingInputs($bookingDate, $bookingStart, $bookingEnd, $bookingCapacity);
        if ($validation !== null) {
            $error = $validation;
        } elseif ($bookingType !== '' && !in_array($bookingType, ['Lecture Hall', 'Laboratory', 'Tutorial Room', 'Seminar Room'], true)) {
            $error = 'Please select a valid room type.';
        } else {
            $bookingRooms = findAvailableRooms($pdo, $bookingDate, $bookingStart, $bookingEnd, (int)$bookingCapacity, $bookingType);
            $_SESSION['booking_form'] = [
                'date' => $bookingDate, 'start' => $bookingStart, 'end' => $bookingEnd,
                'capacity' => (int)$bookingCapacity, 'type' => $bookingType,
                'purpose' => $bookingPurpose
            ];
            $_SESSION['booking_room_options'] = array_map('intval', array_column($bookingRooms, 'id'));
            $_SESSION['booking_rooms_loaded'] = true;
        }
    }

    if ($action === 'book_room') {
        $bookingDate = trim($_POST['booking_date'] ?? '');
        $bookingStart = trim($_POST['booking_start_time'] ?? '');
        $bookingEnd = trim($_POST['booking_end_time'] ?? '');
        $bookingCapacity = trim($_POST['booking_capacity'] ?? '');
        $bookingType = trim($_POST['booking_room_type'] ?? '');
        $bookingPurpose = trim($_POST['booking_purpose'] ?? '');
        $roomId = (int)($_POST['room_id'] ?? 0);
        $validation = validBookingInputs($bookingDate, $bookingStart, $bookingEnd, $bookingCapacity);

        if ($validation !== null) {
            $error = $validation;
        } elseif ($bookingPurpose === '' || mb_strlen($bookingPurpose) > 200) {
            $error = 'Please enter a purpose (maximum 200 characters).';
        } elseif ($roomId < 1) {
            $error = 'Please select an available lecture room.';
        } else {
            try {
                $pdo->beginTransaction();

                /* Lock the room row, then re-check capacity and time conflict before insert. */
                $roomStmt = $pdo->prepare("SELECT id, room_name, room_type, capacity, status FROM lecture_rooms WHERE id = ? FOR UPDATE");
                $roomStmt->execute([$roomId]);
                $room = $roomStmt->fetch(PDO::FETCH_ASSOC);

                $isListed = in_array($roomId, $_SESSION['booking_room_options'] ?? [], true);
                $conflictStmt = $pdo->prepare("
                    SELECT COUNT(*) FROM lecture_hall_bookings
                    WHERE room_id = ? AND status IN ('Confirmed', 'Pending')
                      AND booking_date = ? AND start_time < ? AND end_time > ?
                ");
                $conflictStmt->execute([$roomId, $bookingDate, $bookingEnd, $bookingStart]);
                $hasConflict = (int)$conflictStmt->fetchColumn() > 0;

                if (!$room || !$isListed || $room['status'] !== 'Available' ||
                    (int)$room['capacity'] < (int)$bookingCapacity ||
                    ($bookingType !== '' && $room['room_type'] !== $bookingType) || $hasConflict) {
                    $pdo->rollBack();
                    $error = 'That room is no longer available for the selected capacity and time. Load the available rooms again.';
                } else {
                    $insert = $pdo->prepare("
                        INSERT INTO lecture_hall_bookings
                            (room_id, booked_by_user_id, booking_date, start_time, end_time, purpose, status)
                        VALUES (?, ?, ?, ?, ?, ?, 'Confirmed')
                    ");
                    $insert->execute([$roomId, $userId, $bookingDate, $bookingStart, $bookingEnd, $bookingPurpose]);
                    $bookingId = (int)$pdo->lastInsertId();
                    $pdo->commit();

                    logActivity($userId, 'Book Lecture Hall', "Booked {$room['room_name']} on {$bookingDate} ({$bookingStart}-{$bookingEnd})");
                    $_SESSION['booking_success'] = 'Lecture room booked successfully: ' . $room['room_name'] . '.';
                    unset($_SESSION['booking_form'], $_SESSION['booking_room_options'], $_SESSION['booking_rooms_loaded']);
                    header('Location: ' . app_url('non_academic/lecture_hall_booking.php'));
                    exit;
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('Non-academic lecture hall booking: ' . $e->getMessage());
                $error = 'Unable to complete the booking. Please try again.';
            }
        }
    }

    if ($action === 'cancel_booking') {
        $bookingId = (int)($_POST['booking_id'] ?? 0);
        $cancel = $pdo->prepare("
            UPDATE lecture_hall_bookings
            SET status = 'Cancelled'
            WHERE id = ? AND booked_by_user_id = ? AND status = 'Confirmed' AND booking_date >= ?
        ");
        $cancel->execute([$bookingId, $userId, $today]);
        if ($cancel->rowCount() > 0) {
            logActivity($userId, 'Cancel Lecture Hall Booking', "Cancelled booking #{$bookingId}");
            $_SESSION['booking_success'] = 'Booking cancelled successfully.';
        } else {
            $_SESSION['booking_success'] = 'Booking could not be cancelled.';
        }
        header('Location: ' . app_url('non_academic/lecture_hall_booking.php'));
        exit;
    }
}

$bookingForm = $_SESSION['booking_form'] ?? [];
$bookingRoomsLoaded = !empty($_SESSION['booking_rooms_loaded']);
$bookingRooms = [];
if ($bookingRoomsLoaded && $bookingForm) {
    try {
        $bookingRooms = findAvailableRooms(
            $pdo, $bookingForm['date'], $bookingForm['start'], $bookingForm['end'],
            (int)$bookingForm['capacity'], $bookingForm['type']
        );
        $_SESSION['booking_room_options'] = array_map('intval', array_column($bookingRooms, 'id'));
    } catch (Throwable $e) {
        $bookingRooms = [];
        $error = $error ?: 'Unable to load available lecture rooms.';
    }
}

/* Booking history for the signed-in non-academic staff member */
$historyStmt = $pdo->prepare("
    SELECT bh.id, bh.booking_date, bh.start_time, bh.end_time, bh.purpose, bh.status,
           lr.room_name, lr.room_type, lr.capacity
    FROM lecture_hall_bookings bh
    INNER JOIN lecture_rooms lr ON lr.id = bh.room_id
    WHERE bh.booked_by_user_id = ?
    ORDER BY bh.booking_date DESC, bh.start_time DESC, bh.id DESC
");
$historyStmt->execute([$userId]);
$bookings = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

include __DIR__ . '/../includes/header.php';
?>

<div class="lecture-booking-page">
    <div class="lecture-booking-header">
        <h1>Lecture Hall Booking</h1>
        <p>Check room availability, book a suitable lecture room, and view your booking history.</p>
    </div>
    <div class="lecture-booking-divider"></div>

    <?php if ($success !== ''): ?>
        <div class="alert alert-success" role="status"><?= h($success) ?></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="alert alert-danger" role="alert"><?= h($error) ?></div>
    <?php endif; ?>

    <!-- BOOKING: room dropdown is populated only after entering booking capacity/date/time and loading rooms -->
    <section class="booking-card book-room-card">
        <div class="booking-card-header">
            <div class="booking-card-icon"><img src="<?= app_url('assets/icons/door.svg') ?>" alt=""></div>
            <h2>Book a Lecture Room &amp; Laboratory</h2>
        </div>
        <div class="booking-card-line"></div>
        <div class="booking-card-body">
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="load_booking_rooms">
                <div class="booking-form-grid">
                    <div class="booking-form-group">
                        <label for="booking_date">Date</label>
                        <input class="booking-form-control" type="date" id="booking_date" name="booking_date" min="<?= h($today) ?>" value="<?= h($bookingForm['date'] ?? '') ?>" required>
                    </div>
                    <div class="booking-form-group">
                        <label for="booking_start_time">Start Time</label>
                        <input class="booking-form-control" type="time" id="booking_start_time" name="booking_start_time" value="<?= h($bookingForm['start'] ?? '') ?>" required>
                    </div>
                    <div class="booking-form-group">
                        <label for="booking_end_time">End Time</label>
                        <input class="booking-form-control" type="time" id="booking_end_time" name="booking_end_time" value="<?= h($bookingForm['end'] ?? '') ?>" required>
                    </div>
                    <div class="booking-form-group">
                        <label for="booking_capacity">Required Capacity</label>
                        <input class="booking-form-control" type="number" id="booking_capacity" name="booking_capacity" min="1" step="1" placeholder="Enter required capacity" value="<?= h($bookingForm['capacity'] ?? '') ?>" required>
                    </div>
                    <div class="booking-form-group">
                        <label for="booking_room_type">Room Type</label>
                        <select class="booking-form-control" id="booking_room_type" name="booking_room_type">
                            <option value="">All room types</option>
                            <?php foreach (['Lecture Hall', 'Laboratory', 'Tutorial Room', 'Seminar Room'] as $type): ?>
                                <option value="<?= h($type) ?>" <?= ($bookingForm['type'] ?? '') === $type ? 'selected' : '' ?>><?= h($type) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="booking-form-group">
                        <label for="booking_purpose">Purpose</label>
                        <input class="booking-form-control" type="text" id="booking_purpose" name="booking_purpose" maxlength="200" placeholder="Enter booking purpose" value="<?= h($bookingForm['purpose'] ?? '') ?>" required>
                    </div>
                </div>
                <div class="booking-button-area">
                    <button class="booking-button" type="submit">Load Available Rooms</button>
                </div>
            </form>

            <?php if ($bookingRoomsLoaded): ?>
                <form method="POST" style="margin-top:24px">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="book_room">
                    <input type="hidden" name="booking_date" value="<?= h($bookingForm['date']) ?>">
                    <input type="hidden" name="booking_start_time" value="<?= h($bookingForm['start']) ?>">
                    <input type="hidden" name="booking_end_time" value="<?= h($bookingForm['end']) ?>">
                    <input type="hidden" name="booking_capacity" value="<?= (int)$bookingForm['capacity'] ?>">
                    <input type="hidden" name="booking_room_type" value="<?= h($bookingForm['type']) ?>">
                    <input type="hidden" name="booking_purpose" value="<?= h($bookingForm['purpose']) ?>">
                    <div class="booking-form-grid">
                        <div class="booking-form-group booking-full-width">
                            <label for="booking_room">Available Lecture Room / Laboratory</label>
                            <select class="booking-form-control" id="booking_room" name="room_id" required <?= !$bookingRooms ? 'disabled' : '' ?>>
                                <option value="">Select an available room</option>
                                <?php foreach ($bookingRooms as $room): ?>
                                    <option value="<?= (int)$room['id'] ?>">
                                        <?= h($room['room_name']) ?> — <?= h($room['room_type']) ?> (Capacity: <?= (int)$room['capacity'] ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <?php if (!$bookingRooms): ?>
                        <p class="no-bookings">No rooms match this capacity and time. Change the booking details and load rooms again.</p>
                    <?php else: ?>
                        <div class="booking-button-area">
                            <button class="booking-button" type="submit">Book Lecture Room</button>
                        </div>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
        </div>
    </section>

    <!-- BOOKING HISTORY -->
    <section class="booking-card current-bookings-card">
        <div class="booking-card-header">
            <div class="booking-card-icon"><img src="<?= app_url('assets/icons/calendar.svg') ?>" alt=""></div>
            <h2>Booking History</h2>
        </div>
        <div class="booking-card-line"></div>
        <div class="booking-card-body">
            <div class="bookings-table-wrapper">
                <table class="bookings-table">
                    <thead>
                        <tr><th>Date</th><th>Time</th><th>Room / Laboratory</th><th>Capacity</th><th>Purpose</th><th>Status</th><th>Action</th></tr>
                    </thead>
                    <tbody>
                    <?php if (!$bookings): ?>
                        <tr><td colspan="7" class="no-bookings">No booking history found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($bookings as $booking): ?>
                            <tr>
                                <td><?= h(date('d M Y', strtotime($booking['booking_date']))) ?></td>
                                <td><?= h(date('h:i A', strtotime($booking['start_time']))) ?> - <?= h(date('h:i A', strtotime($booking['end_time']))) ?></td>
                                <td><span class="booking-room-name"><?= h($booking['room_name']) ?></span><br><small><?= h($booking['room_type']) ?></small></td>
                                <td><?= (int)$booking['capacity'] ?></td>
                                <td><?= h($booking['purpose']) ?></td>
                                <td>
                                    <?php if ($booking['status'] === 'Confirmed'): ?>
                                        <span class="booking-status">Booked</span>
                                    <?php elseif ($booking['status'] === 'Cancelled'): ?>
                                        <span class="booking-status" style="background:#fee2e2;color:#991b1b">Cancelled</span>
                                    <?php else: ?>
                                        <span class="booking-status"><?= h($booking['status']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($booking['status'] === 'Confirmed' && $booking['booking_date'] >= $today): ?>
                                        <form method="POST" onsubmit="return confirm('Cancel this booking?')">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="cancel_booking">
                                            <input type="hidden" name="booking_id" value="<?= (int)$booking['id'] ?>">
                                            <button type="submit" class="cancel-booking-button">Cancel Booking</button>
                                        </form>
                                    <?php else: ?>—<?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
