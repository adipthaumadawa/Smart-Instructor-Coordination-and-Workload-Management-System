-- UCSC workload schema, version 1. XAMPP MariaDB 10.4.32 target.
-- Use the XAMPP client in batch mode without --force. See the compatibility report.
-- Requires exclusive schema-change window and visibility of all target objects.
-- SAFETY HOLD: this guard currently permits both smart_instructor_system and
-- ucsc_workload_disposable_42. Do not invoke from automation or deployment.
-- Keep excluded until a separately reviewed production deployment guard and
-- process are approved. Disposable validation does not authorize production use.
-- Set @ucsc_expected_schema explicitly in the same session after authorization.
-- Run the verifier first. Skip a verified complete installation.
-- The server executes the guards and DDL in one compound statement; a guard
-- error exits that statement before any CREATE, even if a client continues.
-- DDL can still commit individually. Stop and inspect after any failure.

DELIMITER $$
BEGIN NOT ATOMIC
    DECLARE parent_matches INT DEFAULT 0;

    IF DATABASE() IS NULL OR @ucsc_expected_schema IS NULL
       OR BINARY DATABASE() <> BINARY @ucsc_expected_schema
       OR BINARY DATABASE() NOT IN ('smart_instructor_system', 'ucsc_workload_disposable_42') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UCSC: target schema is not explicitly authorized';
    END IF;

    IF VERSION() NOT LIKE '10.4.32-MariaDB%' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UCSC: expected MariaDB 10.4.32';
    END IF;

    IF @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1
       OR @@SESSION.check_constraint_checks <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UCSC: foreign key, unique and CHECK enforcement must be enabled';
    END IF;

    SELECT COUNT(*) INTO parent_matches
    FROM information_schema.TABLES t
    JOIN information_schema.COLUMNS c
      ON c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME AND c.COLUMN_NAME = 'id'
    JOIN information_schema.STATISTICS s
      ON s.TABLE_SCHEMA = t.TABLE_SCHEMA AND s.TABLE_NAME = t.TABLE_NAME
     AND s.INDEX_NAME = 'PRIMARY' AND s.SEQ_IN_INDEX = 1 AND s.COLUMN_NAME = 'id'
    WHERE t.TABLE_SCHEMA = DATABASE()
      AND BINARY t.TABLE_NAME IN ('instructors', 'users', 'timetable_requirements')
      AND t.TABLE_TYPE = 'BASE TABLE' AND t.ENGINE = 'InnoDB'
      AND c.DATA_TYPE = 'int' AND c.COLUMN_TYPE NOT LIKE '%unsigned%'
      AND c.COLUMN_TYPE NOT LIKE '%zerofill%' AND c.IS_NULLABLE = 'NO'
      AND NOT EXISTS (
          SELECT 1 FROM information_schema.STATISTICS extra_part
          WHERE extra_part.TABLE_SCHEMA = s.TABLE_SCHEMA AND extra_part.TABLE_NAME = s.TABLE_NAME
            AND extra_part.INDEX_NAME = 'PRIMARY' AND extra_part.SEQ_IN_INDEX > 1
      );

    IF parent_matches <> 3 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UCSC: required InnoDB signed INT parent keys do not match';
    END IF;

    IF EXISTS (
        SELECT 1 FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND LEFT(LOWER(TABLE_NAME), 5) = 'ucsc_'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UCSC: academic objects already exist; verify and stop';
    END IF;

    CREATE TABLE ucsc_workload_terms (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        academic_year VARCHAR(9) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        semester SMALLINT UNSIGNED NOT NULL,
        revision SMALLINT UNSIGNED NOT NULL,
        status VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'draft',
        formula_version VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        predecessor_id BIGINT UNSIGNED NULL,
        source_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
        source_policy VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        review_note VARCHAR(500) NULL,
        created_by INT NULL,
        published_by INT NULL,
        created_at DATETIME(6) NOT NULL,
        published_at DATETIME(6) NULL,
        current_publication_marker TINYINT UNSIGNED GENERATED ALWAYS AS (
            CASE WHEN status = 'published' THEN 1 ELSE NULL END
        ) PERSISTENT,
        PRIMARY KEY (id),
        UNIQUE KEY uq_ucsc_term_revision (academic_year, semester, revision),
        UNIQUE KEY uq_ucsc_term_current (academic_year, semester, current_publication_marker),
        UNIQUE KEY uq_ucsc_term_period_id (academic_year, semester, id),
        KEY ix_ucsc_term_predecessor (academic_year, semester, predecessor_id),
        KEY ix_ucsc_term_status (academic_year, semester, status, revision),
        KEY ix_ucsc_term_creator (created_by),
        KEY ix_ucsc_term_publisher (published_by),
        CONSTRAINT fk_ucsc_term_predecessor FOREIGN KEY (academic_year, semester, predecessor_id)
            REFERENCES ucsc_workload_terms (academic_year, semester, id),
        CONSTRAINT fk_ucsc_term_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
        CONSTRAINT fk_ucsc_term_publisher FOREIGN KEY (published_by) REFERENCES users (id) ON DELETE SET NULL,
        CONSTRAINT ck_ucsc_term_revision CHECK (revision >= 1),
        CONSTRAINT ck_ucsc_term_state CHECK (
            (status = 'draft' AND published_at IS NULL)
            OR (status IN ('published', 'superseded') AND published_at IS NOT NULL)
        )
    ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

    CREATE TABLE ucsc_course_offerings (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        term_id BIGINT UNSIGNED NOT NULL,
        offering_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        course_code VARCHAR(64) NULL,
        title VARCHAR(200) NOT NULL,
        weekly_lecture_hours DECIMAL(12,6) NULL,
        weekly_coursework_hours DECIMAL(12,6) NULL,
        student_count INT UNSIGNED NULL,
        lecture_semester_override DECIMAL(18,6) NULL,
        coursework_semester_override DECIMAL(18,6) NULL,
        marking_semester_override DECIMAL(18,6) NULL,
        source_row SMALLINT UNSIGNED NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_ucsc_offering_key (term_id, offering_key),
        UNIQUE KEY uq_ucsc_offering_source (term_id, source_row),
        UNIQUE KEY uq_ucsc_offering_term_id (term_id, id),
        KEY ix_ucsc_offering_code (term_id, course_code),
        CONSTRAINT fk_ucsc_offering_term FOREIGN KEY (term_id) REFERENCES ucsc_workload_terms (id),
        CONSTRAINT ck_ucsc_offering_inputs CHECK (
            (weekly_lecture_hours IS NULL OR weekly_lecture_hours >= 0)
            AND (weekly_coursework_hours IS NULL OR weekly_coursework_hours >= 0)
            AND (source_row IS NULL OR source_row >= 1)
        ),
        CONSTRAINT ck_ucsc_offering_overrides CHECK (
            (lecture_semester_override IS NULL OR lecture_semester_override >= 0)
            AND (coursework_semester_override IS NULL OR coursework_semester_override >= 0)
            AND (marking_semester_override IS NULL OR marking_semester_override >= 0)
        )
    ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

    CREATE TABLE ucsc_term_roster (
        term_id BIGINT UNSIGNED NOT NULL,
        instructor_id INT NOT NULL,
        coverage VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
        confirmed_by INT NULL,
        confirmed_at DATETIME(6) NULL,
        PRIMARY KEY (term_id, instructor_id),
        KEY ix_ucsc_roster_instructor (instructor_id, term_id),
        KEY ix_ucsc_roster_confirmer (confirmed_by),
        CONSTRAINT fk_ucsc_roster_term FOREIGN KEY (term_id) REFERENCES ucsc_workload_terms (id),
        CONSTRAINT fk_ucsc_roster_instructor FOREIGN KEY (instructor_id) REFERENCES instructors (id),
        CONSTRAINT fk_ucsc_roster_confirmer FOREIGN KEY (confirmed_by) REFERENCES users (id) ON DELETE SET NULL,
        CONSTRAINT ck_ucsc_roster_coverage CHECK (
            (coverage = 'pending' AND confirmed_at IS NULL)
            OR (coverage = 'confirmed' AND confirmed_at IS NOT NULL)
        )
    ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

    CREATE TABLE ucsc_activity_allocations (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        term_id BIGINT UNSIGNED NOT NULL,
        offering_id BIGINT UNSIGNED NOT NULL,
        instructor_id INT NOT NULL,
        category VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        occurrence_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        lecture_mode VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NULL,
        lecture_fraction DECIMAL(9,8) NULL,
        lecture_literal_hours DECIMAL(18,6) NULL,
        manual_retained TINYINT UNSIGNED NOT NULL DEFAULT 0,
        source_ref VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_ucsc_allocation_identity (offering_id, category, occurrence_key, instructor_id),
        KEY ix_ucsc_allocation_offering (term_id, offering_id),
        KEY ix_ucsc_allocation_roster (term_id, instructor_id, offering_id),
        KEY ix_ucsc_allocation_instructor (instructor_id, offering_id),
        CONSTRAINT fk_ucsc_allocation_offering FOREIGN KEY (term_id, offering_id)
            REFERENCES ucsc_course_offerings (term_id, id),
        CONSTRAINT fk_ucsc_allocation_roster FOREIGN KEY (term_id, instructor_id)
            REFERENCES ucsc_term_roster (term_id, instructor_id),
        CONSTRAINT ck_ucsc_allocation_category CHECK (category IN (
            'lecture', 'practical', 'tutorial', 'assignment_marking', 'lecture_coordination', 'project_coordination'
        )),
        CONSTRAINT ck_ucsc_allocation_retention CHECK (manual_retained IN (0, 1)),
        CONSTRAINT ck_ucsc_allocation_fraction CHECK (lecture_fraction IS NULL OR lecture_fraction BETWEEN 0 AND 1),
        CONSTRAINT ck_ucsc_allocation_lecture CHECK (
            (lecture_mode IS NULL AND lecture_fraction IS NULL AND lecture_literal_hours IS NULL)
            OR (
                category = 'lecture' AND lecture_mode IS NOT NULL AND (
                    (lecture_mode = 'full' AND lecture_literal_hours IS NULL)
                    OR (lecture_mode = 'fraction' AND lecture_fraction IS NOT NULL AND lecture_literal_hours IS NULL)
                    OR (lecture_mode = 'literal' AND lecture_literal_hours IS NOT NULL AND lecture_literal_hours >= 0)
                )
            )
        )
    ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

    CREATE TABLE ucsc_timetable_links (
        requirement_id INT NOT NULL,
        offering_id BIGINT UNSIGNED NOT NULL,
        category VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        occurrence_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        linked_by INT NULL,
        linked_at DATETIME(6) NOT NULL,
        PRIMARY KEY (requirement_id),
        KEY ix_ucsc_link_occurrence (offering_id, category, occurrence_key),
        KEY ix_ucsc_link_actor (linked_by),
        CONSTRAINT fk_ucsc_link_requirement FOREIGN KEY (requirement_id)
            REFERENCES timetable_requirements (id) ON DELETE CASCADE,
        CONSTRAINT fk_ucsc_link_offering FOREIGN KEY (offering_id) REFERENCES ucsc_course_offerings (id),
        CONSTRAINT fk_ucsc_link_actor FOREIGN KEY (linked_by) REFERENCES users (id) ON DELETE SET NULL,
        CONSTRAINT ck_ucsc_link_category CHECK (category IN (
            'lecture', 'practical', 'tutorial', 'assignment_marking', 'lecture_coordination', 'project_coordination'
        ))
    ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

    CREATE TABLE ucsc_workload_events (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        term_id BIGINT UNSIGNED NOT NULL,
        actor_user_id INT NULL,
        entity_type VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        entity_id BIGINT UNSIGNED NULL,
        action VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        reason VARCHAR(500) NULL,
        before_values LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
        after_values LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
        occurred_at DATETIME(6) NOT NULL,
        PRIMARY KEY (id),
        KEY ix_ucsc_event_term_time (term_id, occurred_at, id),
        KEY ix_ucsc_event_entity (entity_type, entity_id, id),
        KEY ix_ucsc_event_actor (actor_user_id),
        CONSTRAINT fk_ucsc_event_term FOREIGN KEY (term_id) REFERENCES ucsc_workload_terms (id),
        CONSTRAINT fk_ucsc_event_actor FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE SET NULL,
        CONSTRAINT ck_ucsc_event_before_json CHECK (before_values IS NULL OR JSON_VALID(before_values) = 1),
        CONSTRAINT ck_ucsc_event_after_json CHECK (after_values IS NULL OR JSON_VALID(after_values) = 1)
    ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
END$$
DELIMITER ;
