-- Milestone 6.2 normal rollback is application-level disablement only.
-- Preserve allocations, origins, support rows and mapping history. Do not run DDL.
-- This file contains no executable statements.

-- If a separately approved disposable-test teardown is ever required, first
-- take and verify a structure/data backup, confirm the selected schema is the
-- explicitly authorized disposable database, and obtain explicit operator
-- confirmation. Only then may the commented reverse-order teardown below be
-- reviewed and enabled. Never use it on the working/production schema.

-- USE ucsc_workload_disposable_42;
-- DROP TABLE ucsc_timetable_mapping_history;
-- DROP TABLE ucsc_allocation_timetable_sources;
-- ALTER TABLE ucsc_activity_allocations DROP CONSTRAINT ck_ucsc_allocation_origin;
-- ALTER TABLE ucsc_activity_allocations DROP COLUMN origin;
