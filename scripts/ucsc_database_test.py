#!/usr/bin/env python3
"""Run Milestone 4.3.6 on the empty, restricted XAMPP test schema."""
import argparse
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
from contextlib import contextmanager
import getpass
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
import threading
import time
import warnings

ROOT = Path(__file__).resolve().parents[1]
CLIENT = "/opt/lampp/bin/mysql"
SOCKET = "/opt/lampp/var/mysql/mysql.sock"
SCHEMA = "ucsc_workload_disposable_42"
ACCOUNT = "ucsc_test@localhost"
WORKING = "smart_instructor_system"
ACADEMIC = (
    "ucsc_workload_terms", "ucsc_course_offerings", "ucsc_term_roster",
    "ucsc_activity_allocations", "ucsc_timetable_links", "ucsc_workload_events",
)
GRANTS = {
    "SELECT", "INSERT", "UPDATE", "DELETE", "CREATE", "ALTER", "DROP",
    "REFERENCES", "INDEX", "CREATE VIEW", "SHOW VIEW",
}
MANIFEST = {"table": 6, "column": 59, "index": 28, "fk": 14, "check": 12}
ENFORCEMENT = ("foreign_key_checks", "unique_checks", "check_constraint_checks")
LEGACY_ITEMS = {
    ("timetables", "requirement_id"), ("timetable_requirements", "student_year"),
    ("leave_records", "duration_type"), ("leave_records", "half_day_session"),
    ("leave_task_reassignments", "NULL"),
}
IDENTITY_SQL = (
    "SELECT CURRENT_USER(), VERSION(), @@socket, @@port, DATABASE(), "
    "@@SESSION.foreign_key_checks, @@SESSION.unique_checks, @@SESSION.check_constraint_checks;"
)


class TestFailure(Exception):
    """An error whose message is safe to include in the report."""


def require(condition, message):
    if not condition:
        raise TestFailure(message)


def identifier(name):
    require(re.fullmatch(r"[a-z][a-z0-9_]*", name), "Unexpected database identifier")
    return "`" + name + "`"


def quote_password(password):
    require(password and not any(ord(ch) < 32 or ord(ch) == 127 for ch in password),
            "Enter a nonempty password without control characters")
    return password.replace("\\", "\\\\").replace('"', '\\"')


@contextmanager
def client_credentials():
    # The file descriptor has no filesystem name. Closing it releases the file
    # even if the runner exits through an error or signal.
    flags = getattr(os, "MFD_CLOEXEC", 0)
    fd = os.memfd_create("ucsc-mariadb-client", flags)
    try:
        os.fchmod(fd, 0o600)
        with warnings.catch_warnings():
            warnings.simplefilter("error", getpass.GetPassWarning)
            password = getpass.getpass(f"Local password for {ACCOUNT}: ")
        options = ('[client]\npassword="' + quote_password(password) + '"\n').encode()
        del password
        require(os.write(fd, options) == len(options), "Could not prepare client options")
        del options
        os.lseek(fd, 0, os.SEEK_SET)
        yield fd
    finally:
        os.close(fd)


class Client:
    def __init__(self, fd):
        self.fd = fd

    def run(self, sql, *, working_probe=False):
        schema = WORKING if working_probe else SCHEMA
        require(not working_probe or sql == "SELECT 1;", "Working schema is only an access probe")
        return subprocess.run(
            [CLIENT, f"--defaults-file=/proc/self/fd/{self.fd}",
             "--protocol=SOCKET", f"--socket={SOCKET}", "--user=ucsc_test",
             f"--database={schema}", "--batch", "--raw", "--skip-column-names",
             "--skip-reconnect", "--local-infile=0", "--abort-source-on-error",
             "--default-character-set=utf8mb4"],
            input=sql, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
            text=True, encoding="utf-8", errors="replace", timeout=30,
            pass_fds=(self.fd,), env={"PATH": "/usr/bin:/bin", "LC_ALL": "C"},
        )

    def sql(self, sql, label, *, expected=None, detail=None, working_probe=False):
        result = self.run(sql, working_probe=working_probe)
        code = re.search(r"\bERROR (\d+)\b", result.stderr)
        number = int(code[1]) if code else None
        if expected is None:
            require(result.returncode == 0, f"{label}: client exit {result.returncode}, MariaDB error {number}")
        else:
            require(result.returncode != 0 and number == expected
                    and (detail is None or detail in result.stderr),
                    f"{label}: expected MariaDB {expected}, got exit {result.returncode}, error {number}")
        return result.stdout


def rows(output):
    return [line.split("\t") for line in output.splitlines()]


def authenticate(client):
    result = rows(client.sql(IDENTITY_SQL, "Restricted authentication"))
    require(len(result) == 1 and len(result[0]) == 8, "Unexpected identity response format")
    account, version, socket, port, database, *settings = result[0]
    require(account == ACCOUNT and re.fullmatch(r"10\.4\.32-MariaDB[\w.\-+]*", version)
            and socket == SOCKET and port == "3307" and database == SCHEMA,
            "Unexpected server, socket, port, account or selected schema")
    require(settings == ["1", "1", "1"], "Session enforcement is disabled")
    validate_grants(client.sql("SHOW GRANTS FOR CURRENT_USER;", "Restricted grants"))
    client.sql("SELECT 1;", "Working database access denial", expected=1044, working_probe=True)
    return {"account": account, "version": version, "socket": socket, "port": port,
            "schema": database, "working_schema_denial": 1044, "grants": sorted(GRANTS)}


def validate_grants(output):
    seen = set()
    pattern = re.compile(r"GRANT (.+?) ON (.+?) TO `ucsc_test`@`localhost`(?: (.*))?")
    for line in output.splitlines():
        match = pattern.fullmatch(line)
        require(match is not None, "Unexpected role, proxy grant or grantee")
        privilege, scope, suffix = match.groups()
        if scope == "*.*":
            allowed_auth_clause = suffix is None or re.fullmatch(
                r"IDENTIFIED (?:BY PASSWORD|VIA mysql_native_password USING) '[*][0-9A-Fa-f]{40}'", suffix
            )
            require(privilege == "USAGE" and allowed_auth_clause and scope not in seen,
                    "Unexpected global privilege or authentication clause")
        else:
            exact_scope = "`" + SCHEMA.replace("_", r"\_") + "`.*"
            require(scope == exact_scope and suffix is None and scope not in seen
                    and set(privilege.split(", ")) == GRANTS,
                    "Unexpected test grants or wildcard schema scope")
        seen.add(scope)
    require(len(seen) == 2 and "*.*" in seen, "Incomplete account grant verification")


def verifier_queries(script):
    # The checked-in verifier consists of seven read-only result sets. Its SQL
    # literals do not contain semicolons and comments are full-line only.
    queries = [part.strip() for part in re.sub(r"(?m)^\s*--[^\n]*", "", script).split(";") if part.strip()]
    require(len(queries) == 7 and all(re.match(r"^(SELECT|WITH)\b", part) for part in queries),
            "Unexpected verifier structure")
    for query in queries:
        unquoted = re.sub(r"'(?:''|[^'])*'", "", query)
        require(not re.search(r"\b(?:CREATE|ALTER|DROP|INSERT|UPDATE|DELETE|TRUNCATE|INTO|SET|CALL|EXECUTE|PREPARE|LOCK)\b",
                              unquoted, re.I), "Verifier contains an unexpected SQL operation")
    return [f"SELECT 'ucsc_result_{i}';\n{query};" for i, query in enumerate(queries)]


def expression(value):
    # MariaDB may quote identifiers, insert charset prefixes and re-parenthesize
    # expressions. Compare tokens here and exercise the predicates separately.
    value = re.sub(r"_\w+(?=')", "", value)
    return re.findall(r"'[^']*'|\w+|>=|<=|<>|[=<>+-]", value.replace("`", "").lower())


def verify(client, verifier, migration, installed):
    output = client.sql("\n".join(verifier_queries(verifier)), "Read-only verifier")
    sections = re.split(r"(?m)^ucsc_result_[0-6]\n", output)
    require(len(sections) == 8 and not sections[0], "Unexpected verifier result format")
    env, parents, inventory, diff, generated, checks, legacy = map(rows, sections[1:])
    require(len(env) == 1 and env[0][0] == SCHEMA and env[0][-1] == "PASS",
            "Verifier environment or enforcement failed")
    require(len(parents) == 3 and {row[0] for row in parents} ==
            {"instructors", "users", "timetable_requirements"} and all(row[-1] == "PASS" for row in parents),
            "Parent verification failed")
    require(inventory == ([["PRESENT", "6", "6"]] if installed else [["ABSENT", "0", "0"]]),
            "Unexpected academic inventory")
    require(len(legacy) == 5 and {(row[0], row[1]) for row in legacy} == LEGACY_ITEMS
            and all(row[2] == "present" for row in legacy), "Legacy structure differs from the baseline")
    if installed:
        require(not diff, "Post-migration manifest differs; inspect with the read-only verifier")
        require(len(generated) == 1 and generated[0][:3] ==
                [ACADEMIC[0], "current_publication_marker", "STORED GENERATED"]
                and expression(generated[0][3]) ==
                expression("CASE WHEN status = 'published' THEN 1 ELSE NULL END"),
                "Unexpected publication marker definition")
        # Capture single-line and multi-line predicates with balanced parentheses.
        declared = {}
        for match in re.finditer(r"CONSTRAINT (ck_\w+) CHECK \(", migration):
            depth = 1
            for offset, char in enumerate(migration[match.end():], match.end()):
                depth += (char == "(") - (char == ")")
                if depth == 0:
                    declared[match[1]] = expression(migration[match.end():offset])
                    break
        require(len(checks) == len(declared) == 12 and
                {row[1]: expression(row[2]) for row in checks} == declared,
                "CHECK clause definitions differ")
    else:
        require(Counter(row[0] for row in diff) == MANIFEST
                and all(row[-1] == "missing" for row in diff) and not generated and not checks,
                "Unexpected pre-migration manifest differences")
    return {"inventory": inventory[0][0], "manifest_differences": len(diff), "legacy": legacy}


def snapshot(client):
    schema = "TABLE_SCHEMA = DATABASE()"
    tables = rows(client.sql(f"SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES "
                             f"WHERE {schema} ORDER BY TABLE_NAME;", "Schema inventory"))
    require(tables and all(kind == "BASE TABLE" for _, kind in tables),
            "Unexpected views or other schema objects")
    definitions = {}
    counts = {}
    for table, _ in tables:
        name = identifier(table)
        definition = client.sql(f"SHOW CREATE TABLE {name};", f"Structure for {table}")
        returned, sep, create = definition.rstrip("\n").partition("\t")
        require(sep and returned == table and create.startswith(f"CREATE TABLE {name} ("),
                "Unexpected SHOW CREATE TABLE result")
        definitions[table] = create
        counts[table] = int(client.sql(f"SELECT COUNT(*) FROM {name};", f"Count for {table}").strip())
    constraints = rows(client.sql(
        "SELECT TABLE_NAME, CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS "
        "WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'FOREIGN KEY' "
        "ORDER BY TABLE_NAME, CONSTRAINT_NAME;", "Foreign key inventory"))
    return definitions, counts, constraints


def normalized_ddl(ddl):
    # Fixture transactions may advance auto-increment even after a rollback.
    return re.sub(r" AUTO_INCREMENT=\d+\b", "", ddl)


def assert_baseline(before, after, installed):
    definitions, counts, foreign_keys = after
    expected = set(ACADEMIC) if installed else set()
    require(set(definitions) - set(before[0]) == expected, "Unexpected tables after operation")
    require({name: normalized_ddl(definitions[name]) for name in before[0] if name in definitions}
            == {name: normalized_ddl(ddl) for name, ddl in before[0].items()},
            "Legacy structure changed")
    require({name: counts[name] for name in before[1]} == before[1]
            and all(count == 0 for count in counts.values()), "Unexpected operational or synthetic rows remain")
    require([row for row in foreign_keys if row[0] not in expected] == before[2]
            and len(foreign_keys) == (53 if installed else 39), "Foreign key inventory changed")


def migration_sql(migration, target=SCHEMA, preamble=""):
    require(target in (SCHEMA, "ucsc_wrong_target", None), "Unsafe migration target variable")
    value = "NULL" if target is None else f"'{target}'"
    return f"SET @ucsc_expected_schema = {value};\n{preamble}\n{migration}"


def safety_tests(client, migration, baseline, record):
    def reject(label, *, target=SCHEMA, preamble="", detail):
        client.sql(migration_sql(migration, target, preamble), label, expected=1644, detail=detail)
        record(label, expected_error=1644)

    reject("Missing expected target", target=None, detail="target schema is not explicitly authorized")
    reject("Wrong expected target", target="ucsc_wrong_target", detail="target schema is not explicitly authorized")
    for flag in ENFORCEMENT:
        reject(f"Disabled {flag}", preamble=f"SET SESSION {flag} = 0;",
               detail="enforcement must be enabled")

    # Rename a known-empty parent in this schema only and always put it back.
    # Its existing referencing tables stay in place.
    client.sql("RENAME TABLE timetable_requirements TO ucsc_test_parent_hold;", "Hold verified empty parent")
    try:
        reject("Missing parent", detail="parent keys do not match")
        client.sql("CREATE TABLE timetable_requirements (id INT UNSIGNED PRIMARY KEY) ENGINE=InnoDB;",
                   "Create incompatible synthetic parent")
        try:
            reject("Incompatible parent", detail="parent keys do not match")
        finally:
            client.sql("DROP TABLE timetable_requirements;", "Remove synthetic parent")
    finally:
        client.sql("RENAME TABLE ucsc_test_parent_hold TO timetable_requirements;", "Restore verified parent")

    fixtures = [
        ("Partial installation", "CREATE TABLE ucsc_workload_terms (id INT PRIMARY KEY) ENGINE=InnoDB;",
         "DROP TABLE ucsc_workload_terms;"),
        ("Unexpected academic view", "CREATE VIEW ucsc_test_unexpected_view AS SELECT 1 AS id;",
         "DROP VIEW ucsc_test_unexpected_view;"),
    ]
    for label, create, drop in fixtures:
        client.sql(create, f"Create synthetic fixture for {label}")
        try:
            reject(label, detail="academic objects already exist")
        finally:
            client.sql(drop, f"Remove synthetic fixture for {label}")
        assert_baseline(baseline, snapshot(client), False)
    record("Partial-state rehearsal restored the structure-only baseline")


# A fresh, zero-row database is required. Every ordinary fixture runs in an
# explicit transaction. Closing the client rolls it back even on expected error.
FIXTURE = """
INSERT INTO roles(id, role_name) VALUES (91001, 'Synthetic UCSC role');
INSERT INTO departments(id, name, code) VALUES (91001, 'Synthetic department', 'TEST42');
INSERT INTO academic_streams(id, name, code) VALUES (91001, 'Synthetic stream', 'TEST42');
INSERT INTO users(id, username, email, password, full_name, role_id) VALUES
 (91001, 'ucsc_fixture_instructor', 'instructor@example.invalid', 'not-a-login', 'Synthetic Instructor', 91001),
 (91002, 'ucsc_fixture_actor', 'actor@example.invalid', 'not-a-login', 'Synthetic Actor', 91001);
INSERT INTO instructors(id, user_id, employee_id, first_name, last_name, department_id, academic_stream_id)
 VALUES (91001, 91001, 'SYNTHETIC42', 'Synthetic', 'Instructor', 91001, 91001);
INSERT INTO timetable_requirements(id, day_of_week, start_time, end_time, subject)
 VALUES (91001, 'Monday', '09:00', '10:00', 'Synthetic requirement');
INSERT INTO ucsc_workload_terms(id, academic_year, semester, revision, formula_version, source_policy, created_at)
 VALUES (91001, '2098/2099', 1, 1, 'fixture-v1', 'native', UTC_TIMESTAMP(6)),
        (91002, '2098/2099', 2, 1, 'fixture-v1', 'native', UTC_TIMESTAMP(6));
INSERT INTO ucsc_course_offerings
 (id, term_id, offering_key, title, weekly_lecture_hours, marking_semester_override)
 VALUES (91001, 91001, 'fixture', 'Synthetic offering', NULL, 0),
        (91002, 91002, 'fixture', 'Another synthetic offering', 0, NULL);
INSERT INTO ucsc_term_roster(term_id, instructor_id) VALUES (91001, 91001);
"""
ALLOCATION = (
    "INSERT INTO ucsc_activity_allocations "
    "(term_id,offering_id,instructor_id,category,occurrence_key,lecture_mode,lecture_fraction,lecture_literal_hours) VALUES "
)
FULL = ALLOCATION + "(91001,91001,91001,'lecture','slot-a','full',0.3,NULL);"
EVENT = ("INSERT INTO ucsc_workload_events(term_id,actor_user_id,entity_type,action,"
         "before_values,after_values,occurred_at) VALUES ")
STATE = "status='published', published_at=UTC_TIMESTAMP(6)"
CHECK_ERROR = 4025


def constraint_tests(client, record):
    def run(label, sql, *, output="", error=None, detail=None):
        actual = client.sql("START TRANSACTION;\n" + FIXTURE + sql + "\nROLLBACK;",
                            label, expected=error, detail=detail)
        require(actual.strip() == output, f"{label}: unexpected verification result")
        record(label, expected_error=error)

    run("Same-term roster, full/fraction/literal and unresolved draft lecture", FULL + ALLOCATION +
        "(91001,91001,91001,'lecture','slot-b','fraction',0.3,NULL),"
        "(91001,91001,91001,'lecture','slot-c','literal',NULL,0),"
        "(91001,91001,91001,'lecture','slot-d',NULL,NULL,NULL);"
        "SELECT COUNT(*) FROM ucsc_activity_allocations WHERE term_id=91001;", output="4")
    run("Duplicate allocation", FULL + FULL, error=1062, detail="uq_ucsc_allocation_identity")
    run("Missing roster member", ALLOCATION + "(91001,91001,91088,'lecture','a','full',NULL,NULL);",
        error=1452, detail="fk_ucsc_allocation_roster")
    run("Cross-term roster", ALLOCATION + "(91002,91002,91001,'lecture','a','full',NULL,NULL);",
        error=1452, detail="fk_ucsc_allocation_roster")
    run("Cross-term offering", ALLOCATION + "(91001,91002,91001,'lecture','a','full',NULL,NULL);",
        error=1452, detail="fk_ucsc_allocation_offering")
    run("Missing term FK", "UPDATE ucsc_course_offerings SET term_id=91999 WHERE id=91001;",
        error=1452, detail="fk_ucsc_offering_term")
    for label, category, mode, fraction, literal, check in (
        ("Invalid lecture mode", "lecture", "'bad'", "NULL", "NULL", "lecture"),
        ("Missing contribution fraction", "lecture", "'fraction'", "NULL", "NULL", "lecture"),
        ("Out-of-range contribution", "lecture", "'fraction'", "1.01", "NULL", "fraction"),
        ("Negative contribution", "lecture", "'fraction'", "-0.01", "NULL", "fraction"),
        ("Negative lecture literal", "lecture", "'literal'", "NULL", "-1", "lecture"),
        ("Non-lecture with a lecture mode", "tutorial", "'full'", "NULL", "NULL", "lecture"),
        ("Full lecture with a literal", "lecture", "'full'", "NULL", "10", "lecture"),
    ):
        run(label, ALLOCATION + f"(91001,91001,91001,'{category}','a',{mode},{fraction},{literal});",
            error=CHECK_ERROR, detail="ck_ucsc_allocation_" + check)
    run("Negative weekly input", "UPDATE ucsc_course_offerings SET weekly_lecture_hours=-1 WHERE id=91001;",
        error=CHECK_ERROR, detail="ck_ucsc_offering_inputs")
    run("Negative intermediate override", "UPDATE ucsc_course_offerings SET marking_semester_override=-1 WHERE id=91001;",
        error=CHECK_ERROR, detail="ck_ucsc_offering_overrides")
    run("Missing versus explicit zero",
        "SELECT weekly_lecture_hours IS NULL, marking_semester_override=0 "
        "FROM ucsc_course_offerings WHERE id=91001;"
        "SELECT weekly_lecture_hours=0, marking_semester_override IS NULL "
        "FROM ucsc_course_offerings WHERE id=91002;", output="1\t1\n1\t1")

    successor = ("INSERT INTO ucsc_workload_terms "
                 "(id,academic_year,semester,revision,formula_version,source_policy,created_at,predecessor_id) "
                 "VALUES (91003,'2098/2099',1,2,'fixture-v1','native',UTC_TIMESTAMP(6),91001);")
    publish = f"UPDATE ucsc_workload_terms SET {STATE} WHERE id=91001;"
    run("Cross-period predecessor", successor.replace(",91001);", ",91002);"),
        error=1452, detail="fk_ucsc_term_predecessor")
    run("One current publication per period", successor + publish +
        f"UPDATE ucsc_workload_terms SET {STATE} WHERE id=91003;",
        error=1062, detail="uq_ucsc_term_current")
    run("Preserve historical revision and allocation", successor + FULL + publish +
        "UPDATE ucsc_workload_terms SET status='superseded' WHERE id=91001;" +
        f"UPDATE ucsc_workload_terms SET {STATE} WHERE id=91003;"
        "SELECT COUNT(*) FROM ucsc_workload_terms WHERE id=91001 AND status='superseded';"
        "SELECT COUNT(*) FROM ucsc_activity_allocations WHERE term_id=91001;"
        "SELECT predecessor_id FROM ucsc_workload_terms WHERE id=91003;", output="1\n1\n91001")

    run("Valid and NULL JSON in both fields", EVENT +
        "(91001,91002,'term','fixture',NULL,'{\"ok\":true}',UTC_TIMESTAMP(6)),"
        "(91001,91002,'term','fixture','[]',NULL,UTC_TIMESTAMP(6));"
        "SELECT COUNT(*) FROM ucsc_workload_events;", output="2")
    for column, before, after in (("before", "'{'", "NULL"), ("after", "NULL", "'{'")):
        run(f"Malformed {column} JSON", EVENT +
            f"(91001,91002,'term','fixture',{before},{after},UTC_TIMESTAMP(6));",
            error=CHECK_ERROR, detail=f"ck_ucsc_event_{column}_json")
    run("Actor deletion preserves event", EVENT +
        "(91001,91002,'term','fixture',NULL,NULL,UTC_TIMESTAMP(6));"
        "DELETE FROM users WHERE id=91002;"
        "SELECT COUNT(*) FROM ucsc_workload_events WHERE term_id=91001 AND actor_user_id IS NULL;", output="1")
    run("Instructor deletion protected", "DELETE FROM instructors WHERE id=91001;",
        error=1451, detail="fk_ucsc_roster_instructor")
    run("Requirement deletion cascades only to academic link", FULL +
        "INSERT INTO ucsc_timetable_links(requirement_id,offering_id,category,occurrence_key,linked_at) "
        "VALUES (91001,91001,'lecture','slot-a',UTC_TIMESTAMP(6));"
        "DELETE FROM timetable_requirements WHERE id=91001;"
        "SELECT COUNT(*) FROM ucsc_timetable_links WHERE offering_id=91001;"
        "SELECT COUNT(*) FROM ucsc_activity_allocations WHERE offering_id=91001;"
        "SELECT COUNT(*) FROM ucsc_course_offerings WHERE id=91001;", output="0\n1\n1")


def publication_race(client, record):
    # Both sessions submit a published revision of the same empty synthetic
    # period. The successful writer holds the unique key until COMMIT.
    ready = threading.Barrier(2, timeout=10)

    def attempt(revision):
        ready.wait()
        started = time.monotonic()
        result = client.run(
            "START TRANSACTION; "
            "INSERT INTO ucsc_workload_terms "
            "(id,academic_year,semester,revision,status,formula_version,source_policy,created_at,published_at) "
            f"VALUES ({92000 + revision},'2096/2097',1,{revision},'published','fixture-v1','native',"
            "UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)); DO SLEEP(1); COMMIT;"
        )
        return result, time.monotonic() - started

    with ThreadPoolExecutor(max_workers=2) as pool:
        results = list(pool.map(attempt, (1, 2)))
    successes = [result for result, _ in results if result.returncode == 0]
    duplicates = [elapsed for result, elapsed in results if result.returncode != 0
                  and re.search(r"\bERROR 1062\b", result.stderr)
                  and "uq_ucsc_term_current" in result.stderr]
    require(len(successes) == len(duplicates) == 1,
            "Concurrent publication did not produce one success and one duplicate-key rejection")
    require(client.sql("SELECT COUNT(*) FROM ucsc_workload_terms WHERE academic_year='2096/2097' "
                       "AND semester=1 AND status='published';", "Verify race winner").strip() == "1",
            "Concurrent publication did not leave exactly one published row")
    client.sql("DELETE FROM ucsc_workload_terms WHERE id IN (92001,92002) "
               "AND academic_year='2096/2097' AND formula_version='fixture-v1';", "Remove synthetic race rows")
    require(duplicates[0] >= 0.5, "Could not establish publication contention")
    record("Concurrent publication", accepted=1, duplicates=1, expected_error=1062,
           rejected_elapsed_seconds=round(duplicates[0], 3))


def baseline_artifact(before, directory):
    definitions = before[0]
    parents = {}
    for name, ddl in definitions.items():
        parents[name] = set(re.findall(r"REFERENCES `([a-z][a-z0-9_]*)` \(", ddl)) - {name}
        require(parents[name] <= set(definitions), "Baseline includes an external FK dependency")
    remaining = set(definitions)
    ordered = []
    while remaining:
        batch = sorted(table for table in remaining if not parents[table] & remaining)
        require(batch, "Baseline contains a foreign-key cycle; no safe replay order")
        ordered.extend(batch)
        remaining.difference_update(batch)
    text = "-- Structure only. Review before restoring to the disposable schema.\n"
    text += "\n\n".join(definitions[table] + ";" for table in ordered) + "\n"
    (directory / "baseline-structure.sql").write_text(text, encoding="utf-8")
    return hashlib.sha256(text.encode()).hexdigest()


def suite(client, directory, record, reset):
    migration = (ROOT / "database/ucsc_workload_migration.sql").read_text(encoding="utf-8")
    verifier = (ROOT / "database/ucsc_workload_verify.sql").read_text(encoding="utf-8")
    rollback = (ROOT / "database/ucsc_workload_rollback.sql").read_text(encoding="utf-8")
    record("Restricted connection and isolation", **authenticate(client))
    record("Pre-migration verifier", **verify(client, verifier, migration, False))
    before = snapshot(client)
    require(len(before[0]) == 27 and len(before[2]) == 39 and not any(before[1].values()),
            "The disposable baseline must contain 27 tables, 39 FKs and zero rows")
    fixture_tables = {"roles", "departments", "academic_streams", "users", "instructors", "timetable_requirements"}
    require(fixture_tables <= before[0].keys()
            and all("ENGINE=InnoDB" in before[0][name] for name in fixture_tables),
            "Synthetic operational fixture tables must be transactional")
    record("Recoverable structure-only baseline", tables=27, foreign_keys=39, rows=before[1],
           sha256=baseline_artifact(before, directory))

    safety_tests(client, migration, before, record)
    require(verify(client, verifier, migration, False)["inventory"] == "ABSENT",
            "Pre-migration safety fixtures remain")
    # A failing migration raises immediately. Never attempt automatic DDL recovery.
    client.sql(migration_sql(migration), "UCSC migration")
    record("Migration batch completed")
    record("Post-migration verifier", **verify(client, verifier, migration, True), **MANIFEST)
    migrated = snapshot(client)
    assert_baseline(before, migrated, True)
    record("Operational metadata and row counts unchanged", tables=len(migrated[0]), foreign_keys=53)
    client.sql(migration_sql(migration), "Complete rerun", expected=1644, detail="academic objects already exist")
    record("Complete rerun rejected", expected_error=1644)

    constraint_tests(client, record)
    publication_race(client, record)
    assert_baseline(before, snapshot(client), True)
    record("Fixture cleanup verified", remaining_rows=0)

    # A transaction checks that normal rollback preserves an existing academic
    # record as well as its schema. The fixture itself never commits.
    test_rollback = (
        "START TRANSACTION;\n" + FIXTURE + rollback +
        "\nSELECT COUNT(*) FROM ucsc_workload_terms WHERE id IN (91001, 91002);\nROLLBACK;"
    )
    output = rows(client.sql(test_rollback, "Normal rollback"))
    require(len(output) == 2 and output[0][0] == SCHEMA and output[1] == ["2"],
            "Normal rollback failed its data-preservation check")
    assert_baseline(before, snapshot(client), True)
    record("Normal rollback preserved academic schema and fixture records")

    if reset:
        require(input(f"Type {SCHEMA} to remove the six empty UCSC tables: ") == SCHEMA,
                "Explicit reset confirmation not provided; installation left intact")
        authenticate(client)
        assert_baseline(before, snapshot(client), True)
        for table in reversed(ACADEMIC):
            client.sql(f"DROP TABLE {identifier(table)};", f"Disposable teardown of {table}")
        assert_baseline(before, snapshot(client), False)
        record("Authorized reset restored the pre-migration structure-only baseline",
               **verify(client, verifier, migration, False))
    else:
        record("Optional destructive reset", status="skipped", reason="No --reset option")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--reset", action="store_true",
                        help="offer a typed confirmation to remove the six empty UCSC tables after testing")
    args = parser.parse_args()
    if not os.isatty(0) or not os.isatty(2):
        parser.error("Run in a local interactive terminal")
    branch = subprocess.run(
        ["git", "branch", "--show-current"], cwd=ROOT, text=True, capture_output=True, check=False
    )
    if branch.returncode or branch.stdout.strip() != "feature/ucsc-workload-integration":
        parser.error("Expected branch feature/ucsc-workload-integration")
    os.umask(0o077)
    directory = Path(tempfile.mkdtemp(prefix="ucsc-db-test-", dir="/tmp"))
    report = directory / "results.json"
    results = {"status": "running", "checks": []}

    def save():
        report.write_text(json.dumps(results, indent=2) + "\n", encoding="utf-8")

    def record(label, **details):
        results["checks"].append({"test": label, "status": "passed", **details})
        save()
        print(f"{results['checks'][-1]['status']}: {label}", flush=True)

    print(f"Sanitized results: {report}", flush=True)
    try:
        with client_credentials() as fd:
            suite(Client(fd), directory, record, args.reset)
        results["status"] = "passed"
    except (TestFailure, getpass.GetPassWarning) as error:
        # Do not emit database stderr (SHOW GRANTS may expose a verifier).
        results.update(status="stopped", reason=str(error))
    except (OSError, subprocess.TimeoutExpired, KeyboardInterrupt, EOFError, ValueError, threading.BrokenBarrierError) as error:
        results.update(status="stopped", reason=type(error).__name__)
    finally:
        save()
    print(f"Run {results['status']}. Review {report}.")
    return 0 if results["status"] == "passed" else 1


if __name__ == "__main__":
    raise SystemExit(main())
