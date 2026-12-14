# Local database setup

Use this guide from the repository root. Choose **upgrade** for a database you already use or **install** for a new developer. Do not import an SQL file over an existing database. Leave the original UCSC disposable-only runners and their test database alone.

## 1. Pick your local MariaDB server

Use a Linux terminal with PHP 8.2, PDO MySQL, `stty`, `/dev/fd`, and the MariaDB `mariadb` and `mariadb-dump` clients on PATH. For XAMPP, put your own installation's bin directory first on PATH. Use MariaDB **10.4.32** with case-sensitive table names and InnoDB. Other versions and MySQL stop for review. No server upgrade is performed.

```bash
command -v php mariadb mariadb-dump
php -m | grep -i pdo_mysql
read -rp 'Local MariaDB port: ' SIC_DB_PORT
read -rp 'Absolute socket path (Enter for TCP 127.0.0.1): ' SIC_DB_SOCKET
read -rp 'Local MariaDB administrator username: ' admin
export SIC_DB_PORT SIC_DB_SOCKET
```

Use the port and socket shown by `SELECT VERSION(), @@port, @@socket;` on the intended server. A blank socket uses loopback TCP. A supplied socket must match the server exactly. Use a trusted local installation with a private home and temporary directory outside the checkout and web root. Run the commands as your normal OS user. Only enter passwords at hidden prompts. Socket-authenticated accounts can press Enter if the current OS identity is authorized.

The database administrator must be able to inspect all objects including mysql.proc and mysql.event, export the source, create a new isolated database and create, grant and remove temporary local accounts. Each generated account is restricted to one exact schema and removed when its step finishes. If the process is killed, have your DBA review leftover accounts. Do not give these privileges to the web application.

## 2. Existing developers

Pause local application writes and background jobs until verification finishes. Allow space for the backup and a restored copy. Preserve local configuration and uploads outside the checkout before pulling. This update stops tracking a previously committed avatar.

```bash
umask 077
local_copy=$(mktemp -d "$HOME/sic-local.XXXXXXXX") || exit 1
if [ -d uploads ]; then cp -a uploads "$local_copy/"; fi
if [ -f config/db.php ]; then cp -p config/db.php "$local_copy/"; fi
git switch main
git pull --ff-only origin main
if [ -d "$local_copy/uploads" ]; then cp -an "$local_copy/uploads/." uploads/; fi
```

Resolve any Git conflicts before continuing. Enter your actual database name, for example `smart_instructor_system`. Lowercase letters, digits and underscores are supported. The first character must be a letter.

```bash
read -rp 'Existing database: ' db
php scripts/team_database.php check "$db" "$admin"
```

**35 tables, 0 pending** means you are done with the database. A typical 27-table installation reports ten pending tables. Review the list, then run the following only on your own local database.

```bash
php scripts/team_database.php upgrade "$db" "$admin" "upgrade-$db" &&
php scripts/team_database.php check "$db" "$admin"
```

The upgrade automatically performs these steps:

1. Write a full single-database SQL backup and SHA-256 checksum to a new private directory under your home. The dump includes routines, events and triggers. Never upload this plaintext copy.
2. Restore into a new `sicrestore…` database. Compare every original row including duplicate counts, table definitions, indexes, constraints and planned changes. Rehearse with a restricted account. The isolated database is retained for private review.
3. Recheck the original database against the verified baseline. Stop on drift. Apply the same changes using a different restricted account without global privileges.
4. Verify every original column and relationship, then report zero pending changes. An already-current database skips DDL. No academic records are created, synchronized or published.

To make a backup separately, run `php scripts/team_database.php backup "$db" "$admin"`. Verify it from the printed directory with `sha256sum -c SHA256SUMS`. A backup-only command does not test a restore. Upgrade always takes and restores its own fresh backup.

### What changes

The migration adds eight UCSC tables. It preserves existing student_year values, adds a nullable student_year if absent and adds finalized with a default of 0 if missing. Existing bookings gain nullable required_capacity and remarks. Both coordinator pages use lecture_rooms, booked_by_user_id and the shared booking statuses.

The planner also handles the reviewed startup schema's missing timetable links, settings, password recovery tables, leave reassignments, duration and session fields and two older status enums. Review historic half-days and timetable locks before accepting defaults. No historical links are inferred. Missing core tables, unexpected constraints, a partial academic schema, unmanaged triggers, routines, events, server compatibility errors or unfamiliar definitions require review. Do not force a migration or disable integrity checks.

## 3. New developers

Complete step 1, then run:

```bash
php scripts/team_database.php install new "$admin"
read -rp 'New sicclean database name printed above: ' db
php scripts/team_database.php check "$db" "$admin"
```

The installer always creates a new database with a unique name. It loads the reviewed lookup rows and schema, adds all eight academic tables and prompts for your first administrator email and a unique 12–72 byte password. Keep the printed database name for the application. There is no shared administrator password.

## 4. Connect the application

Use a separate application account restricted to SELECT, INSERT, UPDATE and DELETE on your exact application schema. Have the DBA escape underscores in schema grants. Do not use the restore database or migration credentials for the app.

```bash
test -f config/db.php || cp config/db.example.php config/db.php
```

Supply DB_HOST=127.0.0.1, DB_PORT, DB_NAME, DB_USER and DB_PASS privately through the local PHP/Apache environment. For a Unix socket also set DB_SOCKET to its absolute path. DB_NAME must match the chosen database. These application settings are separate from the terminal's SIC_DB_PORT and SIC_DB_SOCKET. Existing custom config/db.php files must load config.php and use the same database as DB_NAME. Keep credentials outside Git and the document root. Allow the web server to write uploaded avatars only where needed.

Sign in and check the pages for your roles, especially both booking forms, timetable records, leave, assignments and workload views. Confirm the final check reports 35 tables and zero pending changes before reopening writes.

## 5. If something stops

Keep writes paused. Record the stage and protect the backup, earlier application files and any partial database. MariaDB DDL may commit in parts. Do not rerun blindly, overwrite an existing database or run disposable rollback SQL. The rehearsal copy may already be migrated.

For recovery, have your DBA create a **different empty database** with utf8mb4_unicode_ci and an account scoped only to that new database. Use only a verified backup created by this tool. In the same Bash session:

```bash
read -rp 'Private backup directory: ' backup
read -rp 'New empty recovery database: ' recovery
read -rp 'Restricted restore username: ' restore_user
args=(--no-defaults --protocol=TCP --host=127.0.0.1 --port="$SIC_DB_PORT")
if [ -n "$SIC_DB_SOCKET" ]; then args=(--no-defaults --protocol=SOCKET --socket="$SIC_DB_SOCKET"); fi
(cd "$backup" && sha256sum -c SHA256SUMS) &&
[ "$recovery" != "$db" ] &&
[ "$(mariadb "${args[@]}" -u "$restore_user" -p -NB "$recovery" -e 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')" = 0 ] &&
mariadb "${args[@]}" -u "$restore_user" -p "$recovery" < "$backup/full.sql"
```

Verify the restored rows and schema privately. Switch the previous app version to the recovery database only after checking access and reconciling any later writes. Never commit backups, account files, logs or private recovery tooling.
