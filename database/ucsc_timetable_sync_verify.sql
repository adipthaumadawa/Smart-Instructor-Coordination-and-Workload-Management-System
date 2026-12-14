-- Read-only structural verification for the proposed Milestone 6.2 extension.
-- Does not query application rows or mutate schema/data.
SELECT DATABASE() AS selected_schema, VERSION() AS server_version,
       @@SESSION.foreign_key_checks AS foreign_key_checks,
       @@SESSION.unique_checks AS unique_checks,
       @@SESSION.check_constraint_checks AS check_constraint_checks;

SELECT TABLE_NAME,TABLE_TYPE,ENGINE,TABLE_COLLATION
FROM information_schema.TABLES
WHERE TABLE_SCHEMA=DATABASE()
  AND BINARY TABLE_NAME IN ('ucsc_activity_allocations','ucsc_allocation_timetable_sources','ucsc_timetable_mapping_history')
ORDER BY TABLE_NAME;

SELECT TABLE_NAME,ORDINAL_POSITION,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,
       EXTRA,CHARACTER_SET_NAME,COLLATION_NAME
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA=DATABASE()
  AND BINARY TABLE_NAME IN ('ucsc_activity_allocations','ucsc_allocation_timetable_sources','ucsc_timetable_mapping_history')
ORDER BY TABLE_NAME,ORDINAL_POSITION;

SELECT TABLE_NAME,INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA=DATABASE()
  AND BINARY TABLE_NAME IN ('ucsc_activity_allocations','ucsc_allocation_timetable_sources','ucsc_timetable_mapping_history')
ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX;

SELECT TABLE_NAME,CONSTRAINT_NAME,CONSTRAINT_TYPE
FROM information_schema.TABLE_CONSTRAINTS
WHERE CONSTRAINT_SCHEMA=DATABASE()
  AND BINARY TABLE_NAME IN ('ucsc_activity_allocations','ucsc_allocation_timetable_sources','ucsc_timetable_mapping_history')
ORDER BY TABLE_NAME,CONSTRAINT_TYPE,CONSTRAINT_NAME;

SELECT TABLE_NAME,CONSTRAINT_NAME,CHECK_CLAUSE
FROM information_schema.CHECK_CONSTRAINTS
WHERE CONSTRAINT_SCHEMA=DATABASE()
  AND BINARY TABLE_NAME IN ('ucsc_activity_allocations','ucsc_allocation_timetable_sources','ucsc_timetable_mapping_history')
ORDER BY TABLE_NAME,CONSTRAINT_NAME;

SELECT TABLE_NAME,CONSTRAINT_NAME,COLUMN_NAME,ORDINAL_POSITION,
       REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME
FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL
  AND BINARY TABLE_NAME IN ('ucsc_activity_allocations','ucsc_allocation_timetable_sources','ucsc_timetable_mapping_history')
ORDER BY TABLE_NAME,CONSTRAINT_NAME,ORDINAL_POSITION;

SELECT CONSTRAINT_NAME,TABLE_NAME,REFERENCED_TABLE_NAME,UPDATE_RULE,DELETE_RULE
FROM information_schema.REFERENTIAL_CONSTRAINTS
WHERE CONSTRAINT_SCHEMA=DATABASE()
  AND BINARY TABLE_NAME IN ('ucsc_activity_allocations','ucsc_allocation_timetable_sources','ucsc_timetable_mapping_history')
ORDER BY TABLE_NAME,CONSTRAINT_NAME;

-- Expected after separately authorized migration: origin column and CHECK;
-- source relation with allocation/requirement RESTRICT FKs; durable history with
-- term RESTRICT and actor SET NULL FKs; all three tables InnoDB. No row content
-- is selected. The script intentionally reports metadata rather than applying
-- an expected manifest because live baselines must first be reviewed manually.
-- Expected extension totals: 2 new tables, 15 new columns, 8 new indexes
-- (including the two primary keys), 5 new foreign keys and 4 new CHECKs.
-- Combined with the approved original academic schema: 8 academic tables,
-- 74 columns, 36 indexes, 19 foreign keys and 16 CHECK constraints.
