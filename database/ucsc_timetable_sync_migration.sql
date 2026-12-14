-- Proposed additive Milestone 6.2 schema extension for MariaDB 10.4.32.
-- Validation record: successfully executed against the isolated
-- ucsc_workload_disposable_42 database on MariaDB 10.4.32.
-- This disposable execution does not authorize production execution. Production
-- use requires separate review, target-specific preflight and explicit approval.
-- This is not the legacy timetable_requirements.finalized remediation.
-- Run only with a reviewed backup and the restricted/fail-fast procedure from
-- docs/UCSC_MILESTONE_06_2_TIMETABLE_SYNC.md.

-- Caller must set @ucsc_sync_expected_schema explicitly in this session.
-- The entire preflight occurs before any DDL. Use the XAMPP mysql client in
-- batch mode without --force; stop on any error and inspect partial DDL state.
DELIMITER $$
BEGIN NOT ATOMIC
    DECLARE parent_count INT DEFAULT 0;
    DECLARE origin_count INT DEFAULT 0;
    DECLARE new_object_count INT DEFAULT 0;
    DECLARE academic_view_count INT DEFAULT 0;
    DECLARE unexpected_academic_count INT DEFAULT 0;
    DECLARE base_columns INT DEFAULT 0;
    DECLARE base_indexes INT DEFAULT 0;
    DECLARE base_foreign_keys INT DEFAULT 0;
    DECLARE base_checks INT DEFAULT 0;
    DECLARE parent_primary_keys INT DEFAULT 0;

    IF DATABASE() IS NULL OR @ucsc_sync_expected_schema IS NULL
       OR BINARY DATABASE() <> BINARY @ucsc_sync_expected_schema
       OR BINARY DATABASE() <> 'ucsc_workload_disposable_42' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UCSC sync: target schema is not explicitly authorized';
    END IF;
    IF VERSION() NOT LIKE '10.4.32-MariaDB%' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UCSC sync: expected MariaDB 10.4.32';
    END IF;
    IF @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1
       OR @@SESSION.check_constraint_checks <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UCSC sync: integrity checks must be enabled';
    END IF;

    SELECT COUNT(*) INTO parent_count
    FROM information_schema.TABLES t
    WHERE t.TABLE_SCHEMA = DATABASE() AND t.ENGINE = 'InnoDB'
      AND BINARY t.TABLE_NAME IN ('ucsc_workload_terms','ucsc_course_offerings',
          'ucsc_activity_allocations','ucsc_term_roster','ucsc_timetable_links',
          'ucsc_workload_events','timetable_requirements','users','instructors');
    IF parent_count <> 9 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UCSC sync: required parent tables or keys are missing';
    END IF;

    SELECT COUNT(*) INTO base_columns FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('ucsc_workload_terms','ucsc_course_offerings',
      'ucsc_activity_allocations','ucsc_term_roster','ucsc_timetable_links','ucsc_workload_events');
    SELECT COUNT(DISTINCT TABLE_NAME,INDEX_NAME) INTO base_indexes FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('ucsc_workload_terms','ucsc_course_offerings',
      'ucsc_activity_allocations','ucsc_term_roster','ucsc_timetable_links','ucsc_workload_events');
    SELECT COUNT(DISTINCT TABLE_NAME,CONSTRAINT_NAME) INTO base_foreign_keys FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL AND TABLE_NAME IN
      ('ucsc_workload_terms','ucsc_course_offerings','ucsc_activity_allocations','ucsc_term_roster','ucsc_timetable_links','ucsc_workload_events');
    SELECT COUNT(*) INTO base_checks FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_TYPE='CHECK' AND TABLE_NAME IN
      ('ucsc_workload_terms','ucsc_course_offerings','ucsc_activity_allocations','ucsc_term_roster','ucsc_timetable_links','ucsc_workload_events');
    IF base_columns<>59 OR base_indexes<>28 OR base_foreign_keys<>14 OR base_checks<>12 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UCSC sync: academic base schema differs from the verified migration; inspect and stop';
    END IF;

    SELECT COUNT(*) INTO parent_primary_keys FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA=DATABASE() AND INDEX_NAME='PRIMARY' AND SEQ_IN_INDEX=1 AND NON_UNIQUE=0
      AND COLUMN_NAME='id' AND TABLE_NAME IN ('timetable_requirements','users','instructors');
    IF parent_primary_keys<>3 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UCSC sync: required parent primary-key indexes are incompatible';
    END IF;

    SELECT COUNT(*) INTO parent_count
    FROM information_schema.COLUMNS c
    WHERE c.TABLE_SCHEMA=DATABASE() AND (
       (c.TABLE_NAME='ucsc_activity_allocations' AND c.COLUMN_NAME='id' AND c.COLUMN_TYPE='bigint(20) unsigned' AND c.IS_NULLABLE='NO')
       OR (c.TABLE_NAME='ucsc_activity_allocations' AND c.COLUMN_NAME='manual_retained' AND c.COLUMN_TYPE='tinyint(3) unsigned' AND c.IS_NULLABLE='NO')
       OR (c.TABLE_NAME='ucsc_workload_terms' AND c.COLUMN_NAME='id' AND c.COLUMN_TYPE='bigint(20) unsigned' AND c.IS_NULLABLE='NO')
       OR (c.TABLE_NAME='ucsc_course_offerings' AND c.COLUMN_NAME='id' AND c.COLUMN_TYPE='bigint(20) unsigned' AND c.IS_NULLABLE='NO')
       OR (c.TABLE_NAME='timetable_requirements' AND c.COLUMN_NAME='id' AND c.COLUMN_TYPE='int(11)' AND c.IS_NULLABLE='NO')
       OR (c.TABLE_NAME='users' AND c.COLUMN_NAME='id' AND c.COLUMN_TYPE='int(11)' AND c.IS_NULLABLE='NO')
       OR (c.TABLE_NAME='instructors' AND c.COLUMN_NAME='id' AND c.COLUMN_TYPE='int(11)' AND c.IS_NULLABLE='NO')
    );
    IF parent_count <> 7 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UCSC sync: parent key types do not match reviewed schema';
    END IF;

    SELECT COUNT(*) INTO parent_count
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ucsc_activity_allocations'
      AND INDEX_NAME='uq_ucsc_allocation_identity' AND NON_UNIQUE=0
      AND ((SEQ_IN_INDEX=1 AND COLUMN_NAME='offering_id')
        OR (SEQ_IN_INDEX=2 AND COLUMN_NAME='category')
        OR (SEQ_IN_INDEX=3 AND COLUMN_NAME='occurrence_key')
        OR (SEQ_IN_INDEX=4 AND COLUMN_NAME='instructor_id'));
    IF parent_count <> 4 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UCSC sync: allocation duplicate-prevention key does not match';
    END IF;

    SELECT COUNT(*) INTO origin_count FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ucsc_activity_allocations' AND COLUMN_NAME='origin';
    SELECT COUNT(*) INTO new_object_count FROM information_schema.TABLES
    WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME IN
      ('ucsc_allocation_timetable_sources','ucsc_timetable_mapping_history');
    SELECT COUNT(*) INTO academic_view_count FROM information_schema.TABLES
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='VIEW' AND BINARY LEFT(TABLE_NAME,5)=BINARY 'ucsc_';
    SELECT COUNT(*) INTO unexpected_academic_count FROM information_schema.TABLES
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND BINARY LEFT(TABLE_NAME,5)=BINARY 'ucsc_'
      AND BINARY TABLE_NAME NOT IN ('ucsc_workload_terms','ucsc_course_offerings','ucsc_activity_allocations',
        'ucsc_term_roster','ucsc_timetable_links','ucsc_workload_events',
        'ucsc_allocation_timetable_sources','ucsc_timetable_mapping_history');
    IF origin_count <> 0 OR new_object_count <> 0 OR academic_view_count <> 0 OR unexpected_academic_count <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'UCSC sync: complete or partial extension already exists; inspect and stop';
    END IF;

    ALTER TABLE ucsc_activity_allocations
        ADD COLUMN origin VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin
            NOT NULL DEFAULT 'legacy_unknown' AFTER manual_retained,
        ADD CONSTRAINT ck_ucsc_allocation_origin
            CHECK (origin IN ('manual','imported','timetable','legacy_unknown'));

    CREATE TABLE ucsc_allocation_timetable_sources (
        allocation_id BIGINT UNSIGNED NOT NULL,
        requirement_id INT NOT NULL,
        linked_by INT NULL,
        linked_at DATETIME(6) NOT NULL,
        PRIMARY KEY (allocation_id, requirement_id),
        KEY ix_ucsc_source_requirement (requirement_id, allocation_id),
        KEY ix_ucsc_source_actor (linked_by),
        CONSTRAINT fk_ucsc_source_allocation FOREIGN KEY (allocation_id)
            REFERENCES ucsc_activity_allocations (id) ON DELETE RESTRICT,
        CONSTRAINT fk_ucsc_source_requirement FOREIGN KEY (requirement_id)
            REFERENCES timetable_requirements (id) ON DELETE RESTRICT,
        CONSTRAINT fk_ucsc_source_actor FOREIGN KEY (linked_by)
            REFERENCES users (id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

    -- Historical snapshots deliberately have no FK to a timetable requirement,
    -- offering or allocation: a source may be deleted while its history survives.
    CREATE TABLE ucsc_timetable_mapping_history (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        term_id BIGINT UNSIGNED NOT NULL,
        requirement_id INT NOT NULL,
        allocation_id BIGINT UNSIGNED NULL,
        action VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        before_values LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
        after_values LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
        reason VARCHAR(500) NULL,
        actor_user_id INT NULL,
        occurred_at DATETIME(6) NOT NULL,
        PRIMARY KEY (id),
        KEY ix_ucsc_mapping_history_term_time (term_id, occurred_at, id),
        KEY ix_ucsc_mapping_history_requirement (requirement_id, occurred_at, id),
        KEY ix_ucsc_mapping_history_allocation (allocation_id, occurred_at, id),
        KEY ix_ucsc_mapping_history_actor (actor_user_id),
        CONSTRAINT fk_ucsc_mapping_history_term FOREIGN KEY (term_id)
            REFERENCES ucsc_workload_terms (id) ON DELETE RESTRICT,
        CONSTRAINT fk_ucsc_mapping_history_actor FOREIGN KEY (actor_user_id)
            REFERENCES users (id) ON DELETE SET NULL,
        CONSTRAINT ck_ucsc_mapping_history_action CHECK (action IN (
            'mapped','synchronized','unmapped','support_added','support_released','review_required'
        )),
        CONSTRAINT ck_ucsc_mapping_history_before_json CHECK
            (before_values IS NULL OR JSON_VALID(before_values) = 1),
        CONSTRAINT ck_ucsc_mapping_history_after_json CHECK
            (after_values IS NULL OR JSON_VALID(after_values) = 1)
    ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
END$$
DELIMITER ;
