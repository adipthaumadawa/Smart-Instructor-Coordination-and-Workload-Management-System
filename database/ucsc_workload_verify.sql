-- Read-only MariaDB 10.4.32 metadata verification. Select the authorized schema first.
-- Expected: 6 tables, 59 columns, 28 indexes, 14 FKs and 12 CHECK definitions.
-- Audit payloads use the JSON alias representation, LONGTEXT with utf8mb4_bin,
-- plus named JSON_VALID checks. Verify both the representation and check clauses.
-- Expected parent result: three PASS rows. Legacy discrepancies are a separate baseline.
SELECT DATABASE() AS selected_schema, VERSION() AS server_version,
       @@SESSION.sql_mode AS sql_mode, @@SESSION.foreign_key_checks AS foreign_key_checks,
       @@SESSION.unique_checks AS unique_checks, @@SESSION.time_zone AS session_time_zone,
       @@SESSION.check_constraint_checks AS check_constraint_checks,
       CASE WHEN @@SESSION.foreign_key_checks = 1 AND @@SESSION.unique_checks = 1
                  AND @@SESSION.check_constraint_checks = 1
            THEN 'PASS' ELSE 'FAIL' END AS enforcement;
WITH parents AS (
    SELECT 'instructors' AS name UNION ALL SELECT 'users' UNION ALL SELECT 'timetable_requirements'
)
SELECT p.name AS parent_table, t.ENGINE, c.COLUMN_TYPE, c.IS_NULLABLE,
       CASE WHEN t.TABLE_TYPE = 'BASE TABLE' AND t.ENGINE = 'InnoDB'
              AND c.DATA_TYPE = 'int' AND c.COLUMN_TYPE NOT LIKE '%unsigned%'
              AND c.COLUMN_TYPE NOT LIKE '%zerofill%' AND c.IS_NULLABLE = 'NO'
              AND (SELECT COUNT(*) FROM information_schema.STATISTICS s
                   WHERE s.TABLE_SCHEMA = DATABASE() AND BINARY s.TABLE_NAME = BINARY p.name
                     AND s.INDEX_NAME = 'PRIMARY') = 1
              AND EXISTS (SELECT 1 FROM information_schema.STATISTICS s
                          WHERE s.TABLE_SCHEMA = DATABASE() AND BINARY s.TABLE_NAME = BINARY p.name
                            AND s.INDEX_NAME = 'PRIMARY' AND s.SEQ_IN_INDEX = 1 AND s.COLUMN_NAME = 'id')
            THEN 'PASS' ELSE 'FAIL' END AS verification
FROM parents p
LEFT JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = DATABASE() AND BINARY t.TABLE_NAME = BINARY p.name
LEFT JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = DATABASE()
    AND BINARY c.TABLE_NAME = BINARY p.name AND c.COLUMN_NAME = 'id'
ORDER BY p.name;

-- Expected pre-migration: ABSENT. After migration: PRESENT, six BASE TABLE rows,
-- all InnoDB / utf8mb4_unicode_ci. A view or subset is incompatible.
WITH expected_tables AS (
    SELECT 'ucsc_workload_terms' AS name UNION ALL SELECT 'ucsc_course_offerings'
    UNION ALL SELECT 'ucsc_activity_allocations' UNION ALL SELECT 'ucsc_term_roster'
    UNION ALL SELECT 'ucsc_timetable_links' UNION ALL SELECT 'ucsc_workload_events'
)
SELECT CASE WHEN COUNT(t.TABLE_NAME) = 0 THEN 'ABSENT'
            WHEN COUNT(t.TABLE_NAME) = 6 AND COUNT(e.name) = 6 THEN 'PRESENT'
            ELSE 'PARTIAL_OR_UNEXPECTED' END AS inventory,
       COUNT(t.TABLE_NAME) AS existing_objects,
       COUNT(CASE WHEN t.TABLE_TYPE = 'BASE TABLE' AND t.ENGINE = 'InnoDB'
                   AND t.TABLE_COLLATION = 'utf8mb4_unicode_ci' THEN 1 END) AS matching_tables
FROM information_schema.TABLES t
LEFT JOIN expected_tables e ON BINARY t.TABLE_NAME = BINARY e.name
WHERE t.TABLE_SCHEMA = DATABASE() AND LEFT(LOWER(t.TABLE_NAME), 5) = 'ucsc_';

-- Structural manifest. Empty result expected after migration. Before first apply,
-- missing expected rows are normal only if the inventory above is ABSENT.
-- Compare definitions below as well. This manifest checks CHECK presence and
-- generated storage. Enforcement is a separate session setting above.
WITH expected AS (
    SELECT 'table' AS object_kind, 'ucsc_workload_terms' AS table_name, 'ucsc_workload_terms' AS object_name, 'BASE TABLE|InnoDB|utf8mb4_unicode_ci' AS descriptor
    UNION ALL SELECT 'column', 'ucsc_workload_terms', 'id', 'bigint unsigned|NO|-|-|auto_increment'
    UNION ALL SELECT 'column', 'ucsc_workload_terms', 'academic_year', 'varchar(9)|NO|ascii_bin|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_terms', 'semester', 'smallint unsigned|NO|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_terms', 'revision', 'smallint unsigned|NO|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_terms', 'status', 'varchar(12)|NO|ascii_bin|draft|-'
    UNION ALL SELECT 'column', 'ucsc_workload_terms', 'formula_version', 'varchar(32)|NO|ascii_bin|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_terms', 'predecessor_id', 'bigint unsigned|YES|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_terms', 'source_sha256', 'char(64)|YES|ascii_bin|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_terms', 'source_policy', 'varchar(24)|NO|ascii_bin|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_terms', 'review_note', 'varchar(500)|YES|utf8mb4_unicode_ci|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_terms', 'created_by', 'int|YES|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_terms', 'published_by', 'int|YES|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_terms', 'created_at', 'datetime(6)|NO|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_terms', 'published_at', 'datetime(6)|YES|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_terms', 'current_publication_marker', 'tinyint unsigned|YES|-|-|STORED GENERATED'
    UNION ALL SELECT 'index', 'ucsc_workload_terms', 'PRIMARY', '0|id'
    UNION ALL SELECT 'index', 'ucsc_workload_terms', 'uq_ucsc_term_revision', '0|academic_year,semester,revision'
    UNION ALL SELECT 'index', 'ucsc_workload_terms', 'uq_ucsc_term_current', '0|academic_year,semester,current_publication_marker'
    UNION ALL SELECT 'index', 'ucsc_workload_terms', 'uq_ucsc_term_period_id', '0|academic_year,semester,id'
    UNION ALL SELECT 'index', 'ucsc_workload_terms', 'ix_ucsc_term_predecessor', '1|academic_year,semester,predecessor_id'
    UNION ALL SELECT 'index', 'ucsc_workload_terms', 'ix_ucsc_term_status', '1|academic_year,semester,status,revision'
    UNION ALL SELECT 'index', 'ucsc_workload_terms', 'ix_ucsc_term_creator', '1|created_by'
    UNION ALL SELECT 'index', 'ucsc_workload_terms', 'ix_ucsc_term_publisher', '1|published_by'
    UNION ALL SELECT 'fk', 'ucsc_workload_terms', 'fk_ucsc_term_predecessor', 'ucsc_workload_terms|academic_year,semester,predecessor_id|academic_year,semester,id|RESTRICT|RESTRICT'
    UNION ALL SELECT 'fk', 'ucsc_workload_terms', 'fk_ucsc_term_creator', 'users|created_by|id|SET NULL|RESTRICT'
    UNION ALL SELECT 'fk', 'ucsc_workload_terms', 'fk_ucsc_term_publisher', 'users|published_by|id|SET NULL|RESTRICT'
    UNION ALL SELECT 'check', 'ucsc_workload_terms', 'ck_ucsc_term_revision', 'PRESENT'
    UNION ALL SELECT 'check', 'ucsc_workload_terms', 'ck_ucsc_term_state', 'PRESENT'
    UNION ALL SELECT 'table', 'ucsc_course_offerings', 'ucsc_course_offerings', 'BASE TABLE|InnoDB|utf8mb4_unicode_ci'
    UNION ALL SELECT 'column', 'ucsc_course_offerings', 'id', 'bigint unsigned|NO|-|-|auto_increment'
    UNION ALL SELECT 'column', 'ucsc_course_offerings', 'term_id', 'bigint unsigned|NO|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_course_offerings', 'offering_key', 'varchar(64)|NO|ascii_bin|-|-'
    UNION ALL SELECT 'column', 'ucsc_course_offerings', 'course_code', 'varchar(64)|YES|utf8mb4_unicode_ci|-|-'
    UNION ALL SELECT 'column', 'ucsc_course_offerings', 'title', 'varchar(200)|NO|utf8mb4_unicode_ci|-|-'
    UNION ALL SELECT 'column', 'ucsc_course_offerings', 'weekly_lecture_hours', 'decimal(12,6)|YES|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_course_offerings', 'weekly_coursework_hours', 'decimal(12,6)|YES|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_course_offerings', 'student_count', 'int unsigned|YES|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_course_offerings', 'lecture_semester_override', 'decimal(18,6)|YES|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_course_offerings', 'coursework_semester_override', 'decimal(18,6)|YES|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_course_offerings', 'marking_semester_override', 'decimal(18,6)|YES|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_course_offerings', 'source_row', 'smallint unsigned|YES|-|-|-'
    UNION ALL SELECT 'index', 'ucsc_course_offerings', 'PRIMARY', '0|id'
    UNION ALL SELECT 'index', 'ucsc_course_offerings', 'uq_ucsc_offering_key', '0|term_id,offering_key'
    UNION ALL SELECT 'index', 'ucsc_course_offerings', 'uq_ucsc_offering_source', '0|term_id,source_row'
    UNION ALL SELECT 'index', 'ucsc_course_offerings', 'uq_ucsc_offering_term_id', '0|term_id,id'
    UNION ALL SELECT 'index', 'ucsc_course_offerings', 'ix_ucsc_offering_code', '1|term_id,course_code'
    UNION ALL SELECT 'fk', 'ucsc_course_offerings', 'fk_ucsc_offering_term', 'ucsc_workload_terms|term_id|id|RESTRICT|RESTRICT'
    UNION ALL SELECT 'check', 'ucsc_course_offerings', 'ck_ucsc_offering_inputs', 'PRESENT'
    UNION ALL SELECT 'check', 'ucsc_course_offerings', 'ck_ucsc_offering_overrides', 'PRESENT'
    UNION ALL SELECT 'table', 'ucsc_term_roster', 'ucsc_term_roster', 'BASE TABLE|InnoDB|utf8mb4_unicode_ci'
    UNION ALL SELECT 'column', 'ucsc_term_roster', 'term_id', 'bigint unsigned|NO|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_term_roster', 'instructor_id', 'int|NO|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_term_roster', 'coverage', 'varchar(12)|NO|ascii_bin|pending|-'
    UNION ALL SELECT 'column', 'ucsc_term_roster', 'confirmed_by', 'int|YES|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_term_roster', 'confirmed_at', 'datetime(6)|YES|-|-|-'
    UNION ALL SELECT 'index', 'ucsc_term_roster', 'PRIMARY', '0|term_id,instructor_id'
    UNION ALL SELECT 'index', 'ucsc_term_roster', 'ix_ucsc_roster_instructor', '1|instructor_id,term_id'
    UNION ALL SELECT 'index', 'ucsc_term_roster', 'ix_ucsc_roster_confirmer', '1|confirmed_by'
    UNION ALL SELECT 'fk', 'ucsc_term_roster', 'fk_ucsc_roster_term', 'ucsc_workload_terms|term_id|id|RESTRICT|RESTRICT'
    UNION ALL SELECT 'fk', 'ucsc_term_roster', 'fk_ucsc_roster_instructor', 'instructors|instructor_id|id|RESTRICT|RESTRICT'
    UNION ALL SELECT 'fk', 'ucsc_term_roster', 'fk_ucsc_roster_confirmer', 'users|confirmed_by|id|SET NULL|RESTRICT'
    UNION ALL SELECT 'check', 'ucsc_term_roster', 'ck_ucsc_roster_coverage', 'PRESENT'
    UNION ALL SELECT 'table', 'ucsc_activity_allocations', 'ucsc_activity_allocations', 'BASE TABLE|InnoDB|utf8mb4_unicode_ci'
    UNION ALL SELECT 'column', 'ucsc_activity_allocations', 'id', 'bigint unsigned|NO|-|-|auto_increment'
    UNION ALL SELECT 'column', 'ucsc_activity_allocations', 'term_id', 'bigint unsigned|NO|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_activity_allocations', 'offering_id', 'bigint unsigned|NO|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_activity_allocations', 'instructor_id', 'int|NO|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_activity_allocations', 'category', 'varchar(24)|NO|ascii_bin|-|-'
    UNION ALL SELECT 'column', 'ucsc_activity_allocations', 'occurrence_key', 'varchar(64)|NO|ascii_bin|-|-'
    UNION ALL SELECT 'column', 'ucsc_activity_allocations', 'lecture_mode', 'varchar(10)|YES|ascii_bin|-|-'
    UNION ALL SELECT 'column', 'ucsc_activity_allocations', 'lecture_fraction', 'decimal(9,8)|YES|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_activity_allocations', 'lecture_literal_hours', 'decimal(18,6)|YES|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_activity_allocations', 'manual_retained', 'tinyint unsigned|NO|-|0|-'
    UNION ALL SELECT 'column', 'ucsc_activity_allocations', 'source_ref', 'varchar(64)|YES|ascii_bin|-|-'
    UNION ALL SELECT 'index', 'ucsc_activity_allocations', 'PRIMARY', '0|id'
    UNION ALL SELECT 'index', 'ucsc_activity_allocations', 'uq_ucsc_allocation_identity', '0|offering_id,category,occurrence_key,instructor_id'
    UNION ALL SELECT 'index', 'ucsc_activity_allocations', 'ix_ucsc_allocation_offering', '1|term_id,offering_id'
    UNION ALL SELECT 'index', 'ucsc_activity_allocations', 'ix_ucsc_allocation_roster', '1|term_id,instructor_id,offering_id'
    UNION ALL SELECT 'index', 'ucsc_activity_allocations', 'ix_ucsc_allocation_instructor', '1|instructor_id,offering_id'
    UNION ALL SELECT 'fk', 'ucsc_activity_allocations', 'fk_ucsc_allocation_offering', 'ucsc_course_offerings|term_id,offering_id|term_id,id|RESTRICT|RESTRICT'
    UNION ALL SELECT 'fk', 'ucsc_activity_allocations', 'fk_ucsc_allocation_roster', 'ucsc_term_roster|term_id,instructor_id|term_id,instructor_id|RESTRICT|RESTRICT'
    UNION ALL SELECT 'check', 'ucsc_activity_allocations', 'ck_ucsc_allocation_category', 'PRESENT'
    UNION ALL SELECT 'check', 'ucsc_activity_allocations', 'ck_ucsc_allocation_retention', 'PRESENT'
    UNION ALL SELECT 'check', 'ucsc_activity_allocations', 'ck_ucsc_allocation_fraction', 'PRESENT'
    UNION ALL SELECT 'check', 'ucsc_activity_allocations', 'ck_ucsc_allocation_lecture', 'PRESENT'
    UNION ALL SELECT 'table', 'ucsc_timetable_links', 'ucsc_timetable_links', 'BASE TABLE|InnoDB|utf8mb4_unicode_ci'
    UNION ALL SELECT 'column', 'ucsc_timetable_links', 'requirement_id', 'int|NO|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_timetable_links', 'offering_id', 'bigint unsigned|NO|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_timetable_links', 'category', 'varchar(24)|NO|ascii_bin|-|-'
    UNION ALL SELECT 'column', 'ucsc_timetable_links', 'occurrence_key', 'varchar(64)|NO|ascii_bin|-|-'
    UNION ALL SELECT 'column', 'ucsc_timetable_links', 'linked_by', 'int|YES|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_timetable_links', 'linked_at', 'datetime(6)|NO|-|-|-'
    UNION ALL SELECT 'index', 'ucsc_timetable_links', 'PRIMARY', '0|requirement_id'
    UNION ALL SELECT 'index', 'ucsc_timetable_links', 'ix_ucsc_link_occurrence', '1|offering_id,category,occurrence_key'
    UNION ALL SELECT 'index', 'ucsc_timetable_links', 'ix_ucsc_link_actor', '1|linked_by'
    UNION ALL SELECT 'fk', 'ucsc_timetable_links', 'fk_ucsc_link_requirement', 'timetable_requirements|requirement_id|id|CASCADE|RESTRICT'
    UNION ALL SELECT 'fk', 'ucsc_timetable_links', 'fk_ucsc_link_offering', 'ucsc_course_offerings|offering_id|id|RESTRICT|RESTRICT'
    UNION ALL SELECT 'fk', 'ucsc_timetable_links', 'fk_ucsc_link_actor', 'users|linked_by|id|SET NULL|RESTRICT'
    UNION ALL SELECT 'check', 'ucsc_timetable_links', 'ck_ucsc_link_category', 'PRESENT'
    UNION ALL SELECT 'table', 'ucsc_workload_events', 'ucsc_workload_events', 'BASE TABLE|InnoDB|utf8mb4_unicode_ci'
    UNION ALL SELECT 'column', 'ucsc_workload_events', 'id', 'bigint unsigned|NO|-|-|auto_increment'
    UNION ALL SELECT 'column', 'ucsc_workload_events', 'term_id', 'bigint unsigned|NO|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_events', 'actor_user_id', 'int|YES|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_events', 'entity_type', 'varchar(24)|NO|ascii_bin|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_events', 'entity_id', 'bigint unsigned|YES|-|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_events', 'action', 'varchar(24)|NO|ascii_bin|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_events', 'reason', 'varchar(500)|YES|utf8mb4_unicode_ci|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_events', 'before_values', 'longtext|YES|utf8mb4_bin|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_events', 'after_values', 'longtext|YES|utf8mb4_bin|-|-'
    UNION ALL SELECT 'column', 'ucsc_workload_events', 'occurred_at', 'datetime(6)|NO|-|-|-'
    UNION ALL SELECT 'index', 'ucsc_workload_events', 'PRIMARY', '0|id'
    UNION ALL SELECT 'index', 'ucsc_workload_events', 'ix_ucsc_event_term_time', '1|term_id,occurred_at,id'
    UNION ALL SELECT 'index', 'ucsc_workload_events', 'ix_ucsc_event_entity', '1|entity_type,entity_id,id'
    UNION ALL SELECT 'index', 'ucsc_workload_events', 'ix_ucsc_event_actor', '1|actor_user_id'
    UNION ALL SELECT 'fk', 'ucsc_workload_events', 'fk_ucsc_event_term', 'ucsc_workload_terms|term_id|id|RESTRICT|RESTRICT'
    UNION ALL SELECT 'fk', 'ucsc_workload_events', 'fk_ucsc_event_actor', 'users|actor_user_id|id|SET NULL|RESTRICT'
    UNION ALL SELECT 'check', 'ucsc_workload_events', 'ck_ucsc_event_before_json', 'PRESENT'
    UNION ALL SELECT 'check', 'ucsc_workload_events', 'ck_ucsc_event_after_json', 'PRESENT'
), actual AS (
    SELECT 'table' AS object_kind, t.TABLE_NAME AS table_name, t.TABLE_NAME AS object_name,
           CONCAT(t.TABLE_TYPE,'|',COALESCE(t.ENGINE,'-'),'|',COALESCE(t.TABLE_COLLATION,'-')) AS descriptor
    FROM information_schema.TABLES t
    WHERE t.TABLE_SCHEMA = DATABASE() AND LEFT(LOWER(t.TABLE_NAME), 5) = 'ucsc_'
    UNION ALL
    SELECT 'column', c.TABLE_NAME, c.COLUMN_NAME, CONCAT(
        CASE WHEN c.DATA_TYPE IN ('tinyint','smallint','int','bigint')
             THEN CONCAT(c.DATA_TYPE,IF(c.COLUMN_TYPE LIKE '%unsigned%',' unsigned',''),
                                      IF(c.COLUMN_TYPE LIKE '%zerofill%',' zerofill',''))
             ELSE c.COLUMN_TYPE END,
        '|',c.IS_NULLABLE,'|',COALESCE(c.COLLATION_NAME,'-'),
        '|',CASE WHEN c.COLUMN_DEFAULT IS NULL OR BINARY c.COLUMN_DEFAULT = 'NULL' THEN '-'
                 WHEN LEFT(c.COLUMN_DEFAULT, 1) = CHAR(39) AND RIGHT(c.COLUMN_DEFAULT, 1) = CHAR(39)
                   THEN SUBSTRING(c.COLUMN_DEFAULT, 2, CHAR_LENGTH(c.COLUMN_DEFAULT) - 2)
                 ELSE c.COLUMN_DEFAULT END,
        '|',CASE WHEN UPPER(c.EXTRA) IN ('STORED GENERATED','PERSISTENT GENERATED')
                      AND c.IS_GENERATED = 'ALWAYS' THEN 'STORED GENERATED'
                 ELSE COALESCE(NULLIF(c.EXTRA,''),'-') END)
    FROM information_schema.COLUMNS c
    WHERE c.TABLE_SCHEMA = DATABASE() AND LEFT(LOWER(c.TABLE_NAME),5)='ucsc_'
    UNION ALL
    SELECT 'index', s.TABLE_NAME, s.INDEX_NAME,
           CONCAT(s.NON_UNIQUE,'|',GROUP_CONCAT(CONCAT(COALESCE(s.COLUMN_NAME,'<expression>'),
                  IF(s.SUB_PART IS NULL,'',CONCAT('(',s.SUB_PART,')')),
                  IF(s.COLLATION = 'D',' DESC','')) ORDER BY s.SEQ_IN_INDEX SEPARATOR ','))
    FROM information_schema.STATISTICS s
    WHERE s.TABLE_SCHEMA = DATABASE() AND LEFT(LOWER(s.TABLE_NAME),5)='ucsc_'
    GROUP BY s.TABLE_NAME,s.INDEX_NAME,s.NON_UNIQUE
    UNION ALL
    SELECT 'fk', k.TABLE_NAME, k.CONSTRAINT_NAME, CONCAT(
        IF(k.REFERENCED_TABLE_SCHEMA = DATABASE(), '', CONCAT(k.REFERENCED_TABLE_SCHEMA,'.')),
        k.REFERENCED_TABLE_NAME,'|',GROUP_CONCAT(k.COLUMN_NAME ORDER BY k.ORDINAL_POSITION SEPARATOR ','),'|',
        GROUP_CONCAT(k.REFERENCED_COLUMN_NAME ORDER BY k.ORDINAL_POSITION SEPARATOR ','),'|',
        IF(r.DELETE_RULE = 'NO ACTION','RESTRICT',r.DELETE_RULE),'|',
        IF(r.UPDATE_RULE = 'NO ACTION','RESTRICT',r.UPDATE_RULE))
    FROM information_schema.KEY_COLUMN_USAGE k
    JOIN information_schema.REFERENTIAL_CONSTRAINTS r
      ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.TABLE_NAME = k.TABLE_NAME
     AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
    WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL
      AND LEFT(LOWER(k.TABLE_NAME),5)='ucsc_'
    GROUP BY k.TABLE_NAME,k.CONSTRAINT_NAME,k.REFERENCED_TABLE_SCHEMA,k.REFERENCED_TABLE_NAME,
             r.DELETE_RULE,r.UPDATE_RULE
    UNION ALL
    SELECT 'check', c.TABLE_NAME, c.CONSTRAINT_NAME, 'PRESENT'
    FROM information_schema.CHECK_CONSTRAINTS c
    WHERE c.CONSTRAINT_SCHEMA = DATABASE() AND LEFT(LOWER(c.TABLE_NAME),5)='ucsc_'
), manifest_rows AS (
    SELECT BINARY object_kind AS object_kind,BINARY table_name AS table_name,
           BINARY object_name AS object_name,descriptor,'expected' AS manifest_side FROM expected
    UNION ALL
    SELECT BINARY object_kind AS object_kind,BINARY table_name AS table_name,
           BINARY object_name AS object_name,descriptor,'actual' AS manifest_side FROM actual
), comparison AS (
    SELECT object_kind,table_name,object_name,
           MAX(CASE WHEN manifest_side='expected' THEN descriptor END) AS expected_descriptor,
           MAX(CASE WHEN manifest_side='actual' THEN descriptor END) AS actual_descriptor,
           SUM(manifest_side='expected') AS expected_count,
           SUM(manifest_side='actual') AS actual_count
    FROM manifest_rows
    GROUP BY object_kind,table_name,object_name
)
SELECT manifest_output.marker, manifest_output.object_kind, manifest_output.table_name,
       manifest_output.object_name, manifest_output.expected_descriptor,
       manifest_output.actual_descriptor, manifest_output.finding
FROM (
    SELECT 0 AS sort_order, '__UCSC_MANIFEST_DIFF_BEGIN__' AS marker,
           NULL AS object_kind,NULL AS table_name,NULL AS object_name,
           NULL AS expected_descriptor,NULL AS actual_descriptor,NULL AS finding
    UNION ALL
    SELECT 1,'DIFF',object_kind,table_name,object_name,expected_descriptor,actual_descriptor,
           CASE WHEN expected_count=0 THEN 'unexpected'
                WHEN actual_count=0 THEN 'missing' ELSE 'different' END
    FROM comparison
    WHERE expected_count<>1 OR actual_count<>1
       OR NOT (BINARY expected_descriptor <=> BINARY actual_descriptor)
    UNION ALL
    SELECT 2,'__UCSC_MANIFEST_DIFF_END__',NULL,NULL,NULL,NULL,NULL,NULL
) AS manifest_output
ORDER BY manifest_output.sort_order,manifest_output.object_kind,
         manifest_output.table_name,manifest_output.object_name;

-- Expected definition: stored CASE, 1 for published, NULL otherwise.
SELECT TABLE_NAME,COLUMN_NAME,EXTRA,GENERATION_EXPRESSION
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ucsc_workload_terms'
  AND COLUMN_NAME = 'current_publication_marker';

-- Expected predicates: compare with the named CHECKs in migration SQL.
SELECT c.TABLE_NAME, c.CONSTRAINT_NAME, c.CHECK_CLAUSE
FROM information_schema.CHECK_CONSTRAINTS c
WHERE c.CONSTRAINT_SCHEMA = DATABASE()
  AND c.TABLE_NAME IN ('ucsc_workload_terms','ucsc_course_offerings','ucsc_activity_allocations',
                       'ucsc_term_roster','ucsc_timetable_links','ucsc_workload_events')
ORDER BY c.TABLE_NAME,c.CONSTRAINT_NAME;

-- Legacy inventory. These are absent in the checked-in export and are not migration changes.
WITH legacy AS (
    SELECT 'timetables' AS table_name, 'requirement_id' AS column_name
    UNION ALL SELECT 'timetable_requirements','student_year'
    UNION ALL SELECT 'leave_records','duration_type'
    UNION ALL SELECT 'leave_records','half_day_session'
    UNION ALL SELECT 'leave_task_reassignments',NULL
)
SELECT l.table_name,l.column_name,
       CASE WHEN t.TABLE_NAME IS NULL THEN 'table absent or not visible'
            WHEN l.column_name IS NOT NULL AND c.COLUMN_NAME IS NULL THEN 'column absent or not visible'
            ELSE 'present' END AS finding,
       c.COLUMN_TYPE,c.IS_NULLABLE,t.ENGINE
FROM legacy l
LEFT JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = l.table_name
LEFT JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = DATABASE()
    AND c.TABLE_NAME = l.table_name AND c.COLUMN_NAME = l.column_name
ORDER BY l.table_name,l.column_name;
