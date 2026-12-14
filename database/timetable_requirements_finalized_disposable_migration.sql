-- Separate legacy-schema remediation for the disposable integration database.
-- DO NOT EXECUTE without explicit migration approval and verified backup.
-- Never run against the working/production database.
-- The runner must use mysql --batch --skip-column-names without --force,
-- set @ucsc_finalized_expected_schema explicitly, and abort on the first error.
DELIMITER $$
BEGIN NOT ATOMIC
    DECLARE table_count INT DEFAULT 0;
    DECLARE column_count INT DEFAULT 0;
    DECLARE status_count INT DEFAULT 0;

    IF DATABASE() IS NULL OR @ucsc_finalized_expected_schema IS NULL
       OR BINARY DATABASE() <> BINARY @ucsc_finalized_expected_schema
       OR BINARY DATABASE() <> 'ucsc_workload_disposable_42' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'finalized remediation: target schema is not explicitly authorized';
    END IF;
    IF VERSION() NOT LIKE '10.4.32-MariaDB%' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'finalized remediation: expected MariaDB 10.4.32';
    END IF;
    IF @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1
       OR @@SESSION.check_constraint_checks <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'finalized remediation: integrity checks must be enabled';
    END IF;

    SELECT COUNT(*) INTO table_count FROM information_schema.TABLES
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='timetable_requirements'
      AND TABLE_TYPE='BASE TABLE' AND ENGINE='InnoDB';
    SELECT COUNT(*) INTO column_count FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='timetable_requirements'
      AND COLUMN_NAME='finalized';
    SELECT COUNT(*) INTO status_count FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='timetable_requirements'
      AND COLUMN_NAME='status' AND COLUMN_TYPE='enum(''Open'',''Partially Staffed'',''Fully Staffed'')';
    IF table_count<>1 OR column_count<>0 OR status_count<>1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'finalized remediation: table missing, incompatible or column already present; inspect and stop';
    END IF;

    ALTER TABLE timetable_requirements
      ADD COLUMN finalized TINYINT(1) NOT NULL DEFAULT 0 AFTER status;
END$$
DELIMITER ;
