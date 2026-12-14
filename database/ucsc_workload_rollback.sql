-- UCSC NORMAL ROLLBACK: disable academic readers and writers, synchronization,
-- imports, publication and ranking in the application, then revert code if
-- needed. Keep all six tables and audit history. This file executes only SELECT.
SELECT DATABASE() AS selected_schema,
       'No SQL teardown performed; preserve all academic data' AS rollback_action;

-- DISPOSABLE TEST TEARDOWN ONLY (inert template).
-- Requires explicit authorization, verified backup/export and restore rehearsal,
-- no active writers, and a confirmed disposable schema with the exact name
-- ucsc_workload_disposable_42. Never use this name for application databases.
-- Compare the target with ucsc_workload_verify.sql before using any of the
-- statements below. If recovery from a partial install is authorized, select only
-- the objects confirmed to belong to this attempt and retain reverse order.
-- The schema qualification is intentional. Do not substitute the live schema.
--
-- DROP TABLE ucsc_workload_disposable_42.ucsc_workload_events;
-- DROP TABLE ucsc_workload_disposable_42.ucsc_timetable_links;
-- DROP TABLE ucsc_workload_disposable_42.ucsc_activity_allocations;
-- DROP TABLE ucsc_workload_disposable_42.ucsc_term_roster;
-- DROP TABLE ucsc_workload_disposable_42.ucsc_course_offerings;
-- DROP TABLE ucsc_workload_disposable_42.ucsc_workload_terms;
