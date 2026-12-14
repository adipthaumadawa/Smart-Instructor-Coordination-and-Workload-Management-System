-- Fresh installation only. Select a new empty database in phpMyAdmin.
-- Canonical schema from unified_schema.json. See README for first-admin.
-- Keep the guard and all installation statements in one MariaDB block.
SET NAMES utf8mb4;
DELIMITER $$
BEGIN NOT ATOMIC
  IF DATABASE() IS NULL OR DATABASE() NOT REGEXP BINARY '^[a-z][a-z0-9_]{0,63}$'
     OR LEFT(DATABASE(), 5) = 'ucsc_'
     OR DATABASE() IN ('mysql','sys','information_schema','performance_schema','phpmyadmin')
     OR EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE())
     OR EXISTS (SELECT 1 FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE())
     OR EXISTS (SELECT 1 FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE()) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Select a new empty application database. Use team_database.php for upgrades.';
  END IF;
  IF NOT (@@foreign_key_checks AND @@unique_checks AND @@check_constraint_checks) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Enable foreign key, unique and constraint checks before import.';
  END IF;

CREATE TABLE `academic_streams` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `code` varchar(20) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `roles` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `role_name` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `role_name` (`role_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(50) NOT NULL,
  `email` varchar(100) NOT NULL,
  `password` varchar(255) NOT NULL,
  `full_name` varchar(150) NOT NULL,
  `role_id` int(11) NOT NULL,
  `status` enum('active','inactive','suspended') DEFAULT 'active',
  `phone` varchar(20) DEFAULT NULL,
  `avatar_url` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`),
  UNIQUE KEY `email` (`email`),
  KEY `idx_users_email` (`email`),
  KEY `idx_users_role` (`role_id`),
  CONSTRAINT `users_ibfk_1` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `activity_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL,
  `action` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_activity_user_date` (`user_id`,`created_at`),
  CONSTRAINT `activity_logs_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `task_types` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `weight` decimal(3,2) DEFAULT 1.00,
  `is_presentation` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `additional_task_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `lecturer_name` varchar(150) DEFAULT NULL,
  `task_type_id` int(11) NOT NULL,
  `academic_stream_id` int(11) DEFAULT NULL,
  `required_instructors` int(11) NOT NULL DEFAULT 1,
  `requested_by` int(11) NOT NULL,
  `preferred_date` date DEFAULT NULL,
  `start_time` time DEFAULT NULL,
  `end_time` time DEFAULT NULL,
  `duration_hours` decimal(5,2) DEFAULT 2.00,
  `location` varchar(100) DEFAULT NULL,
  `urgency` enum('Low','Medium','High','Urgent') DEFAULT 'Medium',
  `status` enum('Pending','Assigned','Completed','Cancelled') DEFAULT 'Pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `task_type_id` (`task_type_id`),
  KEY `requested_by` (`requested_by`),
  KEY `academic_stream_id` (`academic_stream_id`),
  CONSTRAINT `additional_task_requests_ibfk_1` FOREIGN KEY (`task_type_id`) REFERENCES `task_types` (`id`),
  CONSTRAINT `additional_task_requests_ibfk_2` FOREIGN KEY (`requested_by`) REFERENCES `users` (`id`),
  CONSTRAINT `additional_task_requests_ibfk_3` FOREIGN KEY (`academic_stream_id`) REFERENCES `academic_streams` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `departments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `code` varchar(20) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `email_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `to_email` varchar(100) NOT NULL,
  `subject` varchar(200) NOT NULL,
  `body` text DEFAULT NULL,
  `status` enum('sent','failed') DEFAULT 'sent',
  `error_message` text DEFAULT NULL,
  `sent_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `instructors` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `employee_id` varchar(50) NOT NULL,
  `first_name` varchar(100) NOT NULL,
  `last_name` varchar(100) NOT NULL,
  `department_id` int(11) NOT NULL,
  `academic_stream_id` int(11) NOT NULL,
  `designation` varchar(100) DEFAULT 'Lecturer',
  `max_weekly_hours` decimal(5,2) DEFAULT 40.00,
  `status` enum('active','on_leave','inactive') DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_id` (`user_id`),
  UNIQUE KEY `employee_id` (`employee_id`),
  KEY `department_id` (`department_id`),
  KEY `academic_stream_id` (`academic_stream_id`),
  KEY `idx_instructors_user` (`user_id`),
  CONSTRAINT `instructors_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `instructors_ibfk_2` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`),
  CONSTRAINT `instructors_ibfk_3` FOREIGN KEY (`academic_stream_id`) REFERENCES `academic_streams` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `instructor_attendance` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `instructor_id` int(11) NOT NULL,
  `attendance_date` date NOT NULL,
  `status` enum('Present','Absent','Late','On Leave','Half Day') NOT NULL DEFAULT 'Present',
  `check_in_time` time DEFAULT NULL,
  `check_out_time` time DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `recorded_by` int(11) DEFAULT NULL COMMENT 'users.id of Non-Academic Staff who recorded this',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_instructor_date` (`instructor_id`,`attendance_date`),
  KEY `recorded_by` (`recorded_by`),
  KEY `idx_attendance_date` (`attendance_date`),
  KEY `idx_attendance_status` (`status`),
  CONSTRAINT `instructor_attendance_ibfk_1` FOREIGN KEY (`instructor_id`) REFERENCES `instructors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `instructor_attendance_ibfk_2` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `leave_records` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `instructor_id` int(11) NOT NULL,
  `leave_type` enum('Casual','Medical','Duty','Other') DEFAULT 'Casual',
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `reason` text DEFAULT NULL,
  `status` enum('Pending','Approved','Rejected','Cancelled') DEFAULT 'Pending',
  `approved_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `duration_type` enum('Full Day','Half Day') NOT NULL DEFAULT 'Full Day',
  `half_day_session` enum('Morning','Afternoon') DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `approved_by` (`approved_by`),
  KEY `idx_leave_instructor_dates` (`instructor_id`,`start_date`,`end_date`),
  CONSTRAINT `leave_records_ibfk_1` FOREIGN KEY (`instructor_id`) REFERENCES `instructors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `leave_records_ibfk_2` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `task_assignments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `additional_task_request_id` int(11) DEFAULT NULL,
  `task_type_id` int(11) NOT NULL,
  `instructor_id` int(11) NOT NULL,
  `assigned_by` int(11) NOT NULL,
  `assignment_date` date DEFAULT NULL,
  `scheduled_date` date NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `duration_hours` decimal(5,2) NOT NULL,
  `location` varchar(100) DEFAULT NULL,
  `status` enum('Assigned','Accepted','Completed','Cancelled') DEFAULT 'Assigned',
  `is_presentation_panel` tinyint(1) DEFAULT 0,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `additional_task_request_id` (`additional_task_request_id`),
  KEY `task_type_id` (`task_type_id`),
  KEY `assigned_by` (`assigned_by`),
  KEY `idx_task_assignments_instructor` (`instructor_id`),
  KEY `idx_task_assignments_date` (`scheduled_date`),
  CONSTRAINT `task_assignments_ibfk_1` FOREIGN KEY (`additional_task_request_id`) REFERENCES `additional_task_requests` (`id`) ON DELETE SET NULL,
  CONSTRAINT `task_assignments_ibfk_2` FOREIGN KEY (`task_type_id`) REFERENCES `task_types` (`id`),
  CONSTRAINT `task_assignments_ibfk_3` FOREIGN KEY (`instructor_id`) REFERENCES `instructors` (`id`),
  CONSTRAINT `task_assignments_ibfk_4` FOREIGN KEY (`assigned_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `leave_task_reassignments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `leave_record_id` int(11) NOT NULL,
  `task_assignment_id` int(11) NOT NULL,
  `from_instructor_id` int(11) NOT NULL,
  `to_instructor_id` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_ltr_leave` (`leave_record_id`),
  KEY `idx_ltr_task` (`task_assignment_id`),
  CONSTRAINT `ltr_fk_leave` FOREIGN KEY (`leave_record_id`) REFERENCES `leave_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `ltr_fk_task` FOREIGN KEY (`task_assignment_id`) REFERENCES `task_assignments` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `lecture_rooms` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `room_name` varchar(100) NOT NULL,
  `capacity` int(11) DEFAULT 50,
  `location` varchar(150) DEFAULT NULL,
  `room_type` enum('Lecture Hall','Laboratory','Tutorial Room','Seminar Room') DEFAULT 'Lecture Hall',
  `status` enum('Available','Under Maintenance','Booked') DEFAULT 'Available',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `room_name` (`room_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `lecture_hall_bookings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `room_id` int(11) NOT NULL,
  `booked_by_user_id` int(11) NOT NULL,
  `booking_date` date NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `purpose` varchar(200) NOT NULL,
  `status` enum('Confirmed','Cancelled','Pending') DEFAULT 'Confirmed',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `required_capacity` int(11) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `booked_by_user_id` (`booked_by_user_id`),
  KEY `idx_bookings_room_date` (`room_id`,`booking_date`),
  CONSTRAINT `lecture_hall_bookings_ibfk_1` FOREIGN KEY (`room_id`) REFERENCES `lecture_rooms` (`id`),
  CONSTRAINT `lecture_hall_bookings_ibfk_2` FOREIGN KEY (`booked_by_user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `notifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `title` varchar(200) NOT NULL,
  `message` text NOT NULL,
  `type` enum('info','success','warning','danger','leave','replacement','task','presentation') DEFAULT 'info',
  `is_read` tinyint(1) DEFAULT 0,
  `related_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_notifications_user_read` (`user_id`,`is_read`),
  CONSTRAINT `notifications_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `password_reset_requests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `email_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `ip_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `requested_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_password_reset_email_time` (`email_hash`,`requested_at`),
  KEY `idx_password_reset_ip_time` (`ip_hash`,`requested_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `password_resets` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `token_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_password_resets_token_hash` (`token_hash`),
  KEY `idx_password_resets_user` (`user_id`),
  CONSTRAINT `fk_password_resets_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `presentation_sessions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(200) NOT NULL,
  `course_code` varchar(50) DEFAULT NULL,
  `session_date` date NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `venue` varchar(100) DEFAULT NULL,
  `project_coordinator_id` int(11) NOT NULL,
  `status` enum('Scheduled','Completed','Cancelled') DEFAULT 'Scheduled',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `project_coordinator_id` (`project_coordinator_id`),
  CONSTRAINT `presentation_sessions_ibfk_1` FOREIGN KEY (`project_coordinator_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `presentation_panel_members` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `presentation_session_id` int(11) NOT NULL,
  `instructor_id` int(11) NOT NULL,
  `role_in_panel` enum('Chair','Member','Examiner') DEFAULT 'Member',
  `assigned_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_panel` (`presentation_session_id`,`instructor_id`),
  KEY `instructor_id` (`instructor_id`),
  CONSTRAINT `presentation_panel_members_ibfk_1` FOREIGN KEY (`presentation_session_id`) REFERENCES `presentation_sessions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `presentation_panel_members_ibfk_2` FOREIGN KEY (`instructor_id`) REFERENCES `instructors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `replacement_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `task_assignment_id` int(11) DEFAULT NULL,
  `leave_record_id` int(11) DEFAULT NULL,
  `requested_by_instructor_id` int(11) NOT NULL,
  `reason` text NOT NULL,
  `suggested_instructor_id` int(11) DEFAULT NULL,
  `status` enum('Pending','Accepted','Rejected','Cancelled') DEFAULT 'Pending',
  `responded_by` int(11) DEFAULT NULL,
  `responded_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `task_assignment_id` (`task_assignment_id`),
  KEY `requested_by_instructor_id` (`requested_by_instructor_id`),
  KEY `suggested_instructor_id` (`suggested_instructor_id`),
  KEY `responded_by` (`responded_by`),
  KEY `leave_record_id` (`leave_record_id`),
  CONSTRAINT `replacement_requests_ibfk_1` FOREIGN KEY (`task_assignment_id`) REFERENCES `task_assignments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `replacement_requests_ibfk_2` FOREIGN KEY (`requested_by_instructor_id`) REFERENCES `instructors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `replacement_requests_ibfk_3` FOREIGN KEY (`suggested_instructor_id`) REFERENCES `instructors` (`id`) ON DELETE SET NULL,
  CONSTRAINT `replacement_requests_ibfk_4` FOREIGN KEY (`responded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `replacement_requests_ibfk_5` FOREIGN KEY (`leave_record_id`) REFERENCES `leave_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `system_settings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `description` text DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `setting_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `timetable_requirements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `day_of_week` enum('Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday') NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `subject` varchar(150) NOT NULL,
  `location` varchar(100) DEFAULT NULL,
  `academic_stream_id` int(11) DEFAULT NULL,
  `required_instructors` int(11) NOT NULL DEFAULT 1,
  `semester` varchar(20) DEFAULT 'Semester 1',
  `academic_year` varchar(10) DEFAULT '2025/2026',
  `status` enum('Open','Partially Staffed','Fully Staffed') DEFAULT 'Open',
  `finalized` tinyint(1) NOT NULL DEFAULT 0,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `student_year` tinyint(1) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `academic_stream_id` (`academic_stream_id`),
  KEY `created_by` (`created_by`),
  CONSTRAINT `timetable_requirements_ibfk_1` FOREIGN KEY (`academic_stream_id`) REFERENCES `academic_streams` (`id`) ON DELETE SET NULL,
  CONSTRAINT `timetable_requirements_ibfk_2` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `timetable_settings` (
  `id` int(11) NOT NULL,
  `active_semester` varchar(20) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `timetable_slots` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `instructor_id` int(11) NOT NULL,
  `requirement_id` int(11) DEFAULT NULL,
  `day_of_week` enum('Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday') NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `subject` varchar(150) NOT NULL,
  `location` varchar(100) DEFAULT NULL,
  `semester` varchar(20) DEFAULT 'Semester 1',
  `academic_year` varchar(10) DEFAULT '2025/2026',
  `auto_assigned` tinyint(1) DEFAULT 0,
  `assigned_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `instructor_id` (`instructor_id`),
  KEY `requirement_id` (`requirement_id`),
  KEY `assigned_by` (`assigned_by`),
  CONSTRAINT `timetable_slots_ibfk_1` FOREIGN KEY (`instructor_id`) REFERENCES `instructors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `timetable_slots_ibfk_2` FOREIGN KEY (`requirement_id`) REFERENCES `timetable_requirements` (`id`) ON DELETE CASCADE,
  CONSTRAINT `timetable_slots_ibfk_3` FOREIGN KEY (`assigned_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `timetables` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `subject_name` varchar(100) NOT NULL,
  `course` varchar(10) NOT NULL,
  `day_name` varchar(20) NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `room` varchar(50) NOT NULL,
  `semester` varchar(20) NOT NULL,
  `academic_year` int(11) NOT NULL,
  `requirement_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `timetables_requirement_fk` (`requirement_id`),
  CONSTRAINT `timetables_requirement_fk` FOREIGN KEY (`requirement_id`) REFERENCES `timetable_requirements` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ucsc_workload_terms` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `academic_year` varchar(9) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `semester` smallint(5) unsigned NOT NULL,
  `revision` smallint(5) unsigned NOT NULL,
  `status` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'draft',
  `formula_version` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `predecessor_id` bigint(20) unsigned DEFAULT NULL,
  `source_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `source_policy` varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `review_note` varchar(500) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `published_by` int(11) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `published_at` datetime(6) DEFAULT NULL,
  `current_publication_marker` tinyint(3) unsigned GENERATED ALWAYS AS (case when `status` = 'published' then 1 else NULL end) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ucsc_term_revision` (`academic_year`,`semester`,`revision`),
  UNIQUE KEY `uq_ucsc_term_period_id` (`academic_year`,`semester`,`id`),
  UNIQUE KEY `uq_ucsc_term_current` (`academic_year`,`semester`,`current_publication_marker`),
  KEY `ix_ucsc_term_predecessor` (`academic_year`,`semester`,`predecessor_id`),
  KEY `ix_ucsc_term_status` (`academic_year`,`semester`,`status`,`revision`),
  KEY `ix_ucsc_term_creator` (`created_by`),
  KEY `ix_ucsc_term_publisher` (`published_by`),
  CONSTRAINT `fk_ucsc_term_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ucsc_term_predecessor` FOREIGN KEY (`academic_year`, `semester`, `predecessor_id`) REFERENCES `ucsc_workload_terms` (`academic_year`, `semester`, `id`),
  CONSTRAINT `fk_ucsc_term_publisher` FOREIGN KEY (`published_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `ck_ucsc_term_revision` CHECK (`revision` >= 1),
  CONSTRAINT `ck_ucsc_term_state` CHECK (`status` = 'draft' and `published_at` is null or `status` in ('published','superseded') and `published_at` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ucsc_course_offerings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `term_id` bigint(20) unsigned NOT NULL,
  `offering_key` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `course_code` varchar(64) DEFAULT NULL,
  `title` varchar(200) NOT NULL,
  `weekly_lecture_hours` decimal(12,6) DEFAULT NULL,
  `weekly_coursework_hours` decimal(12,6) DEFAULT NULL,
  `student_count` int(10) unsigned DEFAULT NULL,
  `lecture_semester_override` decimal(18,6) DEFAULT NULL,
  `coursework_semester_override` decimal(18,6) DEFAULT NULL,
  `marking_semester_override` decimal(18,6) DEFAULT NULL,
  `source_row` smallint(5) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ucsc_offering_key` (`term_id`,`offering_key`),
  UNIQUE KEY `uq_ucsc_offering_term_id` (`term_id`,`id`),
  UNIQUE KEY `uq_ucsc_offering_source` (`term_id`,`source_row`),
  KEY `ix_ucsc_offering_code` (`term_id`,`course_code`),
  CONSTRAINT `fk_ucsc_offering_term` FOREIGN KEY (`term_id`) REFERENCES `ucsc_workload_terms` (`id`),
  CONSTRAINT `ck_ucsc_offering_inputs` CHECK ((`weekly_lecture_hours` is null or `weekly_lecture_hours` >= 0) and (`weekly_coursework_hours` is null or `weekly_coursework_hours` >= 0) and (`source_row` is null or `source_row` >= 1)),
  CONSTRAINT `ck_ucsc_offering_overrides` CHECK ((`lecture_semester_override` is null or `lecture_semester_override` >= 0) and (`coursework_semester_override` is null or `coursework_semester_override` >= 0) and (`marking_semester_override` is null or `marking_semester_override` >= 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ucsc_term_roster` (
  `term_id` bigint(20) unsigned NOT NULL,
  `instructor_id` int(11) NOT NULL,
  `coverage` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
  `confirmed_by` int(11) DEFAULT NULL,
  `confirmed_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`term_id`,`instructor_id`),
  KEY `ix_ucsc_roster_instructor` (`instructor_id`,`term_id`),
  KEY `ix_ucsc_roster_confirmer` (`confirmed_by`),
  CONSTRAINT `fk_ucsc_roster_confirmer` FOREIGN KEY (`confirmed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ucsc_roster_instructor` FOREIGN KEY (`instructor_id`) REFERENCES `instructors` (`id`),
  CONSTRAINT `fk_ucsc_roster_term` FOREIGN KEY (`term_id`) REFERENCES `ucsc_workload_terms` (`id`),
  CONSTRAINT `ck_ucsc_roster_coverage` CHECK (`coverage` = 'pending' and `confirmed_at` is null or `coverage` = 'confirmed' and `confirmed_at` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ucsc_activity_allocations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `term_id` bigint(20) unsigned NOT NULL,
  `offering_id` bigint(20) unsigned NOT NULL,
  `instructor_id` int(11) NOT NULL,
  `category` varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `occurrence_key` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `lecture_mode` varchar(10) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `lecture_fraction` decimal(9,8) DEFAULT NULL,
  `lecture_literal_hours` decimal(18,6) DEFAULT NULL,
  `manual_retained` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `origin` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'legacy_unknown',
  `source_ref` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ucsc_allocation_identity` (`offering_id`,`category`,`occurrence_key`,`instructor_id`),
  KEY `ix_ucsc_allocation_offering` (`term_id`,`offering_id`),
  KEY `ix_ucsc_allocation_roster` (`term_id`,`instructor_id`,`offering_id`),
  KEY `ix_ucsc_allocation_instructor` (`instructor_id`,`offering_id`),
  CONSTRAINT `fk_ucsc_allocation_offering` FOREIGN KEY (`term_id`, `offering_id`) REFERENCES `ucsc_course_offerings` (`term_id`, `id`),
  CONSTRAINT `fk_ucsc_allocation_roster` FOREIGN KEY (`term_id`, `instructor_id`) REFERENCES `ucsc_term_roster` (`term_id`, `instructor_id`),
  CONSTRAINT `ck_ucsc_allocation_category` CHECK (`category` in ('lecture','practical','tutorial','assignment_marking','lecture_coordination','project_coordination')),
  CONSTRAINT `ck_ucsc_allocation_retention` CHECK (`manual_retained` in (0,1)),
  CONSTRAINT `ck_ucsc_allocation_fraction` CHECK (`lecture_fraction` is null or `lecture_fraction` between 0 and 1),
  CONSTRAINT `ck_ucsc_allocation_lecture` CHECK (`lecture_mode` is null and `lecture_fraction` is null and `lecture_literal_hours` is null or `category` = 'lecture' and `lecture_mode` is not null and (`lecture_mode` = 'full' and `lecture_literal_hours` is null or `lecture_mode` = 'fraction' and `lecture_fraction` is not null and `lecture_literal_hours` is null or `lecture_mode` = 'literal' and `lecture_literal_hours` is not null and `lecture_literal_hours` >= 0)),
  CONSTRAINT `ck_ucsc_allocation_origin` CHECK (`origin` in ('manual','imported','timetable','legacy_unknown'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ucsc_allocation_timetable_sources` (
  `allocation_id` bigint(20) unsigned NOT NULL,
  `requirement_id` int(11) NOT NULL,
  `linked_by` int(11) DEFAULT NULL,
  `linked_at` datetime(6) NOT NULL,
  PRIMARY KEY (`allocation_id`,`requirement_id`),
  KEY `ix_ucsc_source_requirement` (`requirement_id`,`allocation_id`),
  KEY `ix_ucsc_source_actor` (`linked_by`),
  CONSTRAINT `fk_ucsc_source_actor` FOREIGN KEY (`linked_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ucsc_source_allocation` FOREIGN KEY (`allocation_id`) REFERENCES `ucsc_activity_allocations` (`id`),
  CONSTRAINT `fk_ucsc_source_requirement` FOREIGN KEY (`requirement_id`) REFERENCES `timetable_requirements` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ucsc_timetable_links` (
  `requirement_id` int(11) NOT NULL,
  `offering_id` bigint(20) unsigned NOT NULL,
  `category` varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `occurrence_key` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `linked_by` int(11) DEFAULT NULL,
  `linked_at` datetime(6) NOT NULL,
  PRIMARY KEY (`requirement_id`),
  KEY `ix_ucsc_link_occurrence` (`offering_id`,`category`,`occurrence_key`),
  KEY `ix_ucsc_link_actor` (`linked_by`),
  CONSTRAINT `fk_ucsc_link_actor` FOREIGN KEY (`linked_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ucsc_link_offering` FOREIGN KEY (`offering_id`) REFERENCES `ucsc_course_offerings` (`id`),
  CONSTRAINT `fk_ucsc_link_requirement` FOREIGN KEY (`requirement_id`) REFERENCES `timetable_requirements` (`id`) ON DELETE CASCADE,
  CONSTRAINT `ck_ucsc_link_category` CHECK (`category` in ('lecture','practical','tutorial','assignment_marking','lecture_coordination','project_coordination'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ucsc_timetable_mapping_history` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `term_id` bigint(20) unsigned NOT NULL,
  `requirement_id` int(11) NOT NULL,
  `allocation_id` bigint(20) unsigned DEFAULT NULL,
  `action` varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `before_values` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `after_values` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `reason` varchar(500) DEFAULT NULL,
  `actor_user_id` int(11) DEFAULT NULL,
  `occurred_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_ucsc_mapping_history_term_time` (`term_id`,`occurred_at`,`id`),
  KEY `ix_ucsc_mapping_history_requirement` (`requirement_id`,`occurred_at`,`id`),
  KEY `ix_ucsc_mapping_history_allocation` (`allocation_id`,`occurred_at`,`id`),
  KEY `ix_ucsc_mapping_history_actor` (`actor_user_id`),
  CONSTRAINT `fk_ucsc_mapping_history_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ucsc_mapping_history_term` FOREIGN KEY (`term_id`) REFERENCES `ucsc_workload_terms` (`id`),
  CONSTRAINT `ck_ucsc_mapping_history_action` CHECK (`action` in ('mapped','synchronized','unmapped','support_added','support_released','review_required')),
  CONSTRAINT `ck_ucsc_mapping_history_before_json` CHECK (`before_values` is null or json_valid(`before_values`) = 1),
  CONSTRAINT `ck_ucsc_mapping_history_after_json` CHECK (`after_values` is null or json_valid(`after_values`) = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ucsc_workload_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `term_id` bigint(20) unsigned NOT NULL,
  `actor_user_id` int(11) DEFAULT NULL,
  `entity_type` varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `entity_id` bigint(20) unsigned DEFAULT NULL,
  `action` varchar(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `reason` varchar(500) DEFAULT NULL,
  `before_values` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `after_values` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `occurred_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_ucsc_event_term_time` (`term_id`,`occurred_at`,`id`),
  KEY `ix_ucsc_event_entity` (`entity_type`,`entity_id`,`id`),
  KEY `ix_ucsc_event_actor` (`actor_user_id`),
  CONSTRAINT `fk_ucsc_event_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ucsc_event_term` FOREIGN KEY (`term_id`) REFERENCES `ucsc_workload_terms` (`id`),
  CONSTRAINT `ck_ucsc_event_before_json` CHECK (`before_values` is null or json_valid(`before_values`) = 1),
  CONSTRAINT `ck_ucsc_event_after_json` CHECK (`after_values` is null or json_valid(`after_values`) = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `urgency_replacements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `task_assignment_id` int(11) NOT NULL,
  `handled_by_coordinator_id` int(11) NOT NULL,
  `new_instructor_id` int(11) NOT NULL,
  `reason` text DEFAULT NULL,
  `status` enum('Handled','Completed') DEFAULT 'Handled',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `task_assignment_id` (`task_assignment_id`),
  KEY `handled_by_coordinator_id` (`handled_by_coordinator_id`),
  KEY `new_instructor_id` (`new_instructor_id`),
  CONSTRAINT `urgency_replacements_ibfk_1` FOREIGN KEY (`task_assignment_id`) REFERENCES `task_assignments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `urgency_replacements_ibfk_2` FOREIGN KEY (`handled_by_coordinator_id`) REFERENCES `users` (`id`),
  CONSTRAINT `urgency_replacements_ibfk_3` FOREIGN KEY (`new_instructor_id`) REFERENCES `instructors` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reference data only. No user accounts or activity.
START TRANSACTION;

INSERT INTO `academic_streams` (`id`, `name`, `code`, `description`, `created_at`) VALUES
(1, 'Computer Science', 'CS', 'Core Computer Science stream', CURRENT_TIMESTAMP),
(2, 'Information Systems', 'IS', 'Information Systems and Management stream', CURRENT_TIMESTAMP),
(3, 'Software Engineering', 'SE', 'Software Engineering specialization', CURRENT_TIMESTAMP);

INSERT INTO `departments` (`id`, `name`, `code`, `created_at`) VALUES
(1, 'University of Colombo School of Computing', 'UCSC', CURRENT_TIMESTAMP);

INSERT INTO `lecture_rooms` (`id`, `room_name`, `capacity`, `location`, `room_type`, `status`, `created_at`) VALUES
(1, 'Lecture Hall 1', 120, 'Ground Floor - Main Building', 'Lecture Hall', 'Available', CURRENT_TIMESTAMP),
(2, 'Lecture Hall 2', 80, 'First Floor - Main Building', 'Lecture Hall', 'Available', CURRENT_TIMESTAMP),
(3, 'Lecture Hall 3', 60, 'Second Floor - New Wing', 'Lecture Hall', 'Available', CURRENT_TIMESTAMP),
(4, 'Lab A', 40, 'Ground Floor - Lab Complex', 'Laboratory', 'Available', CURRENT_TIMESTAMP),
(5, 'Lab B', 35, 'First Floor - Lab Complex', 'Laboratory', 'Available', CURRENT_TIMESTAMP),
(6, 'Seminar Room 1', 25, 'Third Floor - Admin Block', 'Seminar Room', 'Available', CURRENT_TIMESTAMP);

INSERT INTO `roles` (`id`, `role_name`, `description`, `created_at`) VALUES
(1, 'System Administrator', 'Full system access, user and role management', CURRENT_TIMESTAMP),
(2, 'Instructor', 'View timetable, workload, record leave, request replacements', CURRENT_TIMESTAMP),
(3, 'Instructor Coordinator', 'Assign tasks, manage replacements, view availability and suggestions', CURRENT_TIMESTAMP),
(4, 'Chief Instructor Coordinator', 'Monitor overall workload, leave, allocations and reports', CURRENT_TIMESTAMP),
(5, 'Non-Academic Staff', 'Manage timetable records, room schedules, attendance, receive leave notifications', CURRENT_TIMESTAMP),
(6, 'Project Coordinator', 'Create and schedule presentation sessions, assign panel members', CURRENT_TIMESTAMP),
(7, 'Director / Department Head', 'Read-only monitoring of reports, workload distribution and overall coordination', CURRENT_TIMESTAMP);

INSERT INTO `system_settings` (`id`, `setting_key`, `setting_value`, `description`, `updated_at`) VALUES
(1, 'max_weekly_workload_hours', '40', 'Maximum recommended weekly workload hours for instructors', CURRENT_TIMESTAMP),
(2, 'default_presentation_duration', '3', 'Default duration in hours for presentation panels', CURRENT_TIMESTAMP),
(3, 'email_notifications_enabled', '1', 'Enable or disable email notifications system-wide', CURRENT_TIMESTAMP),
(4, 'academic_year', '2025/2026', 'Current academic year', CURRENT_TIMESTAMP),
(5, 'semester', 'Semester 1', 'Current semester', CURRENT_TIMESTAMP),
(6, 'site_name', 'Smart Instructor System - UCSC', 'Shown in browser tabs and page titles across the system.', CURRENT_TIMESTAMP),
(7, 'workload_warning_threshold', '80', 'Instructors at or above this percentage of their maximum weekly hours raise a workload alert.', CURRENT_TIMESTAMP),
(8, 'booking_start_time', '08:00', 'Room bookings cannot start before this time.', CURRENT_TIMESTAMP),
(9, 'booking_end_time', '18:00', 'Room bookings must end by this time.', CURRENT_TIMESTAMP),
(10, 'max_booking_duration_hours', '4', 'Maximum length of a single room booking.', CURRENT_TIMESTAMP),
(11, 'booking_advance_days', '30', 'How many days ahead rooms may be booked.', CURRENT_TIMESTAMP),
(12, 'max_leave_days_per_year', '21', 'Maximum leave days an instructor may record per calendar year (pending + confirmed). 0 disables the limit.', CURRENT_TIMESTAMP),
(13, 'session_timeout_minutes', '60', 'Minutes of inactivity before a user is signed out automatically.', CURRENT_TIMESTAMP),
(14, 'password_min_length', '12', 'Minimum password length when creating accounts or changing passwords.', CURRENT_TIMESTAMP),
(15, 'maintenance_mode', '0', 'While enabled, only administrators can sign in and use the system.', CURRENT_TIMESTAMP);

INSERT INTO `task_types` (`id`, `name`, `description`, `weight`, `is_presentation`, `created_at`) VALUES
(1, 'Lecture', 'Regular lecture session', 1.00, 0, CURRENT_TIMESTAMP),
(2, 'Tutorial', 'Tutorial or discussion session', 1.00, 0, CURRENT_TIMESTAMP),
(3, 'Lab Session', 'Practical laboratory session', 1.50, 0, CURRENT_TIMESTAMP),
(4, 'Presentation Panel', 'Final year project presentation panel', 0.00, 1, CURRENT_TIMESTAMP),
(5, 'Additional Duty', 'Extra administrative or coordination duty', 1.00, 0, CURRENT_TIMESTAMP),
(6, 'Meeting', 'Department or committee meeting', 0.50, 0, CURRENT_TIMESTAMP);

INSERT INTO `timetable_settings` (`id`, `active_semester`) VALUES (1, NULL);
COMMIT;
END$$
DELIMITER ;
