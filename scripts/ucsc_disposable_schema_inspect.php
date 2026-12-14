<?php
declare(strict_types=1);

/**
 * Read-only schema inventory for the UCSC disposable integration database.
 * No arbitrary SQL input is accepted. All object names and metadata statements
 * are fixed in this file; PDO is configured for silent, native prepares.
 */
const INSPECT_DATABASE = 'ucsc_workload_disposable_42';
const INSPECT_ACCOUNT = 'ucsc_test@localhost';
const INSPECT_SOCKET = '/opt/lampp/var/mysql/mysql.sock';
const INSPECT_PORT = 3307;
const INSPECT_SERVER_PREFIX = '10.4.32-MariaDB';
const INSPECT_REPORT = __DIR__ . '/../docs/UCSC_MILESTONE_06_1_2_DISPOSABLE_SCHEMA_VERIFICATION.md';
const INSPECT_TABLES = [
    'timetables', 'timetable_requirements', 'timetable_slots', 'timetable_settings',
    'ucsc_workload_terms', 'ucsc_course_offerings', 'ucsc_term_roster',
    'ucsc_activity_allocations', 'ucsc_timetable_links', 'ucsc_workload_events',
    'users', 'instructors', 'academic_streams',
];
const INSPECT_PRIVILEGES = ['SELECT','INSERT','UPDATE','DELETE','CREATE','ALTER','DROP','REFERENCES','INDEX','CREATE VIEW','SHOW VIEW'];
const RUNTIME_START = '<!-- BEGIN GENERATED DISPOSABLE RUNTIME METADATA -->';
const RUNTIME_END = '<!-- END GENERATED DISPOSABLE RUNTIME METADATA -->';

function inspectFail(string $message): never { throw new RuntimeException($message); }

/** Fixed query registry. Unknown query identifiers are rejected. */
function metadataRows(PDO $pdo, string $queryKey): array
{
    $queries = [
        'environment' => 'SELECT CURRENT_USER() AS account, DATABASE() AS selected_db, VERSION() AS server_version, @@port AS server_port, @@socket AS server_socket, @@SESSION.foreign_key_checks AS fk_checks, @@SESSION.unique_checks AS unique_checks, @@SESSION.check_constraint_checks AS check_checks',
        'tables' => "SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = :schema AND TABLE_NAME IN (" . implode(',', array_map(static fn($i) => ':table'.$i, array_keys(INSPECT_TABLES))) . ') ORDER BY TABLE_NAME',
        'columns' => 'SELECT TABLE_NAME, ORDINAL_POSITION, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, GENERATION_EXPRESSION, CHARACTER_SET_NAME, COLLATION_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = :schema AND TABLE_NAME IN (' . implode(',', array_map(static fn($i) => ':table'.$i, array_keys(INSPECT_TABLES))) . ') ORDER BY TABLE_NAME, ORDINAL_POSITION',
        'indexes' => 'SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, COLLATION, SUB_PART, NULLABLE, INDEX_TYPE, NULL AS EXPRESSION FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = :schema AND TABLE_NAME IN (' . implode(',', array_map(static fn($i) => ':table'.$i, array_keys(INSPECT_TABLES))) . ') ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX',
        'key_usage' => 'SELECT TABLE_NAME, CONSTRAINT_NAME, CONSTRAINT_TYPE, COLUMN_NAME, ORDINAL_POSITION, POSITION_IN_UNIQUE_CONSTRAINT, REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE k LEFT JOIN information_schema.TABLE_CONSTRAINTS tc USING (CONSTRAINT_SCHEMA, TABLE_NAME, CONSTRAINT_NAME) WHERE k.CONSTRAINT_SCHEMA = :schema AND k.TABLE_NAME IN (' . implode(',', array_map(static fn($i) => ':table'.$i, array_keys(INSPECT_TABLES))) . ') ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION',
        'referential' => 'SELECT CONSTRAINT_NAME, TABLE_NAME, REFERENCED_TABLE_NAME, UPDATE_RULE, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = :schema AND TABLE_NAME IN (' . implode(',', array_map(static fn($i) => ':table'.$i, array_keys(INSPECT_TABLES))) . ') ORDER BY TABLE_NAME, CONSTRAINT_NAME',
        'checks' => 'SELECT tc.TABLE_NAME, tc.CONSTRAINT_NAME, cc.CHECK_CLAUSE FROM information_schema.TABLE_CONSTRAINTS tc JOIN information_schema.CHECK_CONSTRAINTS cc ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME WHERE tc.CONSTRAINT_SCHEMA = :schema AND tc.CONSTRAINT_TYPE = \'CHECK\' AND tc.TABLE_NAME IN (' . implode(',', array_map(static fn($i) => ':table'.$i, array_keys(INSPECT_TABLES))) . ') ORDER BY tc.TABLE_NAME, tc.CONSTRAINT_NAME',
        'triggers' => 'SELECT TRIGGER_NAME, EVENT_MANIPULATION, EVENT_OBJECT_TABLE, ACTION_TIMING, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = :schema AND EVENT_OBJECT_TABLE IN (' . implode(',', array_map(static fn($i) => ':table'.$i, array_keys(INSPECT_TABLES))) . ') ORDER BY EVENT_OBJECT_TABLE, TRIGGER_NAME',
        'grants' => 'SHOW GRANTS FOR CURRENT_USER',
    ];
    if (!array_key_exists($queryKey, $queries)) inspectFail('Blocked non-allowlisted metadata query.');
    $sql = $queries[$queryKey];
    $stmt = $pdo->prepare($sql);
    if ($stmt === false) inspectFail('Metadata query could not be prepared.');
    if ($queryKey !== 'environment' && $queryKey !== 'grants') {
        if (!$stmt->bindValue(':schema', INSPECT_DATABASE, PDO::PARAM_STR)) inspectFail('Metadata schema binding failed.');
        foreach (array_values(INSPECT_TABLES) as $i => $table) {
            if (!$stmt->bindValue(':table'.$i, $table, PDO::PARAM_STR)) inspectFail('Metadata table binding failed.');
        }
    }
    if (!$stmt->execute()) inspectFail('Metadata query failed.');
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === false) inspectFail('Metadata result could not be read.');
    return $rows;
}

/** Fixed identifier whitelist for SHOW CREATE; no request or command input is used. */
function showCreate(PDO $pdo, string $table): string
{
    if (!in_array($table, INSPECT_TABLES, true)) inspectFail('Blocked non-allowlisted table identifier.');
    $stmt = $pdo->query('SHOW CREATE TABLE `'.$table.'`');
    if ($stmt === false) inspectFail('SHOW CREATE TABLE metadata query failed.');
    $row = $stmt->fetch(PDO::FETCH_NUM);
    if (!is_array($row) || !isset($row[1])) inspectFail('SHOW CREATE TABLE returned no definition.');
    return preg_replace('/\sAUTO_INCREMENT=\d+/i', '', (string)$row[1]) ?? (string)$row[1];
}

function validateGrantRows(array $rows): void
{
    $seen = [];
    $expectedDbScope = '`ucsc\\_workload\\_disposable\\_42`.*';
    foreach ($rows as $row) {
        $line = (string)reset($row);
        if (preg_match('/\bWITH\s+GRANT\s+OPTION\b/i', $line)) inspectFail('Grant scope check failed.');
        if (!preg_match('/^GRANT (.+?) ON (.+?) TO `ucsc_test`@`localhost`(?: (.*))?$/D', $line, $match)) inspectFail('Grant identity/scope check failed.');
        $privileges = array_map(static fn($p) => strtoupper(trim($p)), explode(',', $match[1]));
        $scope = $match[2];
        $suffix = $match[3] ?? null;
        if ($scope === '*.*') {
            $auth = $suffix === null || preg_match('/^IDENTIFIED (?:BY PASSWORD|VIA mysql_native_password USING) \'\*[0-9A-Fa-f]{40}\'$/D', $suffix) === 1;
            if ($privileges !== ['USAGE'] || !$auth || isset($seen[$scope])) inspectFail('Global grant scope check failed.');
        } elseif ($scope === $expectedDbScope) {
            if ($suffix !== null || isset($seen[$scope]) || count($privileges) !== count(INSPECT_PRIVILEGES)
                || array_diff($privileges, INSPECT_PRIVILEGES) || array_diff(INSPECT_PRIVILEGES, $privileges)) inspectFail('Database grant scope check failed.');
        } else {
            inspectFail('Unexpected grant scope.');
        }
        $seen[$scope] = true;
    }
    if (count($seen) !== 2 || !isset($seen['*.*'], $seen[$expectedDbScope])) inspectFail('Incomplete grant scope.');
}

function securePasswordPrompt(): string
{
    $tty = @fopen('/dev/tty', 'r+');
    if ($tty === false) inspectFail('Open this script from a local interactive terminal.');
    $saved = []; exec('stty -g < /dev/tty 2>/dev/null', $saved, $code);
    $state = trim(implode("\n", $saved));
    if ($code !== 0 || $state === '') { fclose($tty); inspectFail('Secure terminal input is unavailable.'); }
    exec('stty -echo < /dev/tty 2>/dev/null', $ignored, $echoCode);
    if ($echoCode !== 0) { exec('stty '.escapeshellarg($state).' < /dev/tty 2>/dev/null'); fclose($tty); inspectFail('Could not disable terminal echo.'); }
    $restored = false;
    $restore = static function () use ($state, &$restored): void {
        if (!$restored) { exec('stty '.escapeshellarg($state).' < /dev/tty 2>/dev/null'); $restored = true; }
    };
    register_shutdown_function($restore);
    try { fwrite($tty, 'Password for restricted disposable-schema account: '); $password = fgets($tty); }
    finally { $restore(); fwrite($tty, "\n"); fclose($tty); }
    if ($password === false || rtrim($password, "\r\n") === '') inspectFail('No password was entered.');
    return rtrim($password, "\r\n");
}

function markdownTable(array $rows, array $columns): string
{
    if (!$rows) return "_None._\n";
    $out = '| '.implode(' | ', $columns).' |'."\n|".implode('|', array_fill(0, count($columns), '---'))."|\n";
    foreach ($rows as $row) {
        $cells = [];
        foreach ($columns as $column) {
            $value = $row[$column] ?? null;
            if ($column === 'COLUMN_DEFAULT' && preg_match('/password|passwd|secret|credential|token/i', (string)($row['COLUMN_NAME'] ?? ''))) $value = $value === null ? null : '[REDACTED]';
            if ($column === 'ACTION_STATEMENT' && $value !== null) {
                $value = preg_replace("/'(?:''|\\\\.|[^'\\\\])*'/s", "'[literal]'", (string)$value) ?? '[REDACTED]';
                if (preg_match('/password|passwd|secret|credential/i', (string)$value)) $value = '[REDACTED: sensitive trigger statement]';
            }
            $cell = $value === null ? 'NULL' : (string)$value;
            $cell = str_replace(["\r", "\n", '|'], [' ', ' ', '\\|'], $cell);
            $cells[] = '`'.$cell.'`';
        }
        $out .= '| '.implode(' | ', $cells).' |'."\n";
    }
    return $out;
}

function hasColumn(array $columns, string $table, string $column): bool
{
    foreach ($columns as $row) {
        if ($row['TABLE_NAME'] === $table && $row['COLUMN_NAME'] === $column) return true;
    }
    return false;
}

function updateRuntimeReportBlock(string $block): void
{
    $current = is_file(INSPECT_REPORT) ? file_get_contents(INSPECT_REPORT) : false;
    if ($current === false) inspectFail('Could not read the fixed Markdown report path.');
    $wrapped = RUNTIME_START."\n".$block."\n".RUNTIME_END;
    $start = strpos($current, RUNTIME_START);
    $end = strpos($current, RUNTIME_END);
    if ($start !== false && $end !== false && $end >= $start) {
        $end += strlen(RUNTIME_END);
        $current = substr($current, 0, $start).$wrapped.substr($current, $end);
    } else {
        $current = rtrim($current)."\n\n".$wrapped."\n";
    }
    if (file_put_contents(INSPECT_REPORT, $current, LOCK_EX) === false) inspectFail('Could not update the fixed Markdown report.');
}

function runInspection(): never
{
    $phase = 'password prompt';
    $pdo = null;
    try {
        $password = securePasswordPrompt();
        $phase = 'restricted database connection';
        $dsn = 'mysql:unix_socket='.INSPECT_SOCKET.';dbname='.INSPECT_DATABASE.';charset=utf8mb4';
        try { $pdo = new PDO($dsn, 'ucsc_test', $password, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_SILENT, PDO::ATTR_EMULATE_PREPARES=>false]); }
        catch (Throwable $ignored) { unset($password); inspectFail('Restricted database authentication failed.'); }
        unset($password);

        $phase = 'identity and endpoint verification';
        $envRows = metadataRows($pdo, 'environment');
        $env = $envRows[0] ?? [];
        if (($env['account'] ?? null) !== INSPECT_ACCOUNT || ($env['selected_db'] ?? null) !== INSPECT_DATABASE
            || !str_starts_with((string)($env['server_version'] ?? ''), INSPECT_SERVER_PREFIX)
            || (int)($env['server_port'] ?? 0) !== INSPECT_PORT || ($env['server_socket'] ?? null) !== INSPECT_SOCKET) {
            inspectFail('Authenticated identity, selected target, or MariaDB endpoint did not match the allowlist.');
        }
        if ((int)$env['fk_checks'] !== 1 || (int)$env['unique_checks'] !== 1 || (int)$env['check_checks'] !== 1) inspectFail('Database constraint enforcement is not fully enabled.');
        $phase = 'grant verification';
        validateGrantRows(metadataRows($pdo, 'grants'));

        $phase = 'schema metadata collection';
        $tables = metadataRows($pdo, 'tables');
        $found = array_column($tables, 'TABLE_NAME');
        foreach (INSPECT_TABLES as $required) if (!in_array($required, $found, true)) inspectFail('A required table was missing from metadata visibility.');
        $columns = metadataRows($pdo, 'columns');
        $indexes = metadataRows($pdo, 'indexes');
        $keyUsage = metadataRows($pdo, 'key_usage');
        $referential = metadataRows($pdo, 'referential');
        $checks = metadataRows($pdo, 'checks');
        $triggers = metadataRows($pdo, 'triggers');
        $ddl = [];
        foreach (INSPECT_TABLES as $table) $ddl[$table] = showCreate($pdo, $table);

        $comparison = "## Comparison with checked-in SQL and accepted architecture\n\n";
        $comparison .= '- **'.(hasColumn($columns,'timetables','requirement_id') ? 'DISCREPANCY' : 'VERIFIED').':** `timetables.requirement_id` '.(hasColumn($columns,'timetables','requirement_id') ? 'exists at runtime but is absent from the checked-in base export.' : 'is absent at runtime, matching the checked-in export.')."\n";
        $comparison .= '- **'.(hasColumn($columns,'timetable_requirements','student_year') ? 'DISCREPANCY' : 'VERIFIED').':** `timetable_requirements.student_year` '.(hasColumn($columns,'timetable_requirements','student_year') ? 'exists at runtime but is absent from the checked-in base table definition.' : 'is absent at runtime, matching the checked-in base definition.')."\n";
        $comparison .= '- **'.(hasColumn($columns,'timetable_requirements','finalized') ? 'VERIFIED' : 'DISCREPANCY').':** `timetable_requirements.finalized` '.(hasColumn($columns,'timetable_requirements','finalized') ? 'exists at runtime as required by the checked-in ALTER and current coordinator code.' : 'is missing at runtime despite the checked-in ALTER and current coordinator code dependency.')."\n";
        foreach (['ucsc_workload_terms','ucsc_course_offerings','ucsc_activity_allocations','ucsc_term_roster','ucsc_timetable_links','ucsc_workload_events'] as $table) {
            $comparison .= '- **VERIFIED:** `'.$table.'` exists in the disposable runtime; its exact observed structure is listed in this report and should be checked against `database/ucsc_workload_migration.sql`.'."\n";
        }
        $comparison .= '- **VERIFIED:** allocation provenance columns in runtime: `manual_retained` '.(hasColumn($columns,'ucsc_activity_allocations','manual_retained')?'present':'absent').'; `source_ref` '.(hasColumn($columns,'ucsc_activity_allocations','source_ref')?'present':'absent').'. Neither column alone proves timetable ownership.'."\n";

        $stamp = gmdate('Y-m-d H:i:s').' UTC';
        $md = "## Actual disposable runtime metadata — VERIFIED\n\n"
            . "- **VERIFIED:** Account `ucsc_test@localhost`; database `ucsc_workload_disposable_42`; MariaDB `".htmlspecialchars((string)$env['server_version'], ENT_QUOTES, 'UTF-8')."`; port `".(int)$env['server_port']."`; XAMPP socket `".INSPECT_SOCKET."`.\n"
            . "- **VERIFIED:** Account `ucsc_test@localhost`; database `ucsc_workload_disposable_42`; MariaDB `".htmlspecialchars((string)$env['server_version'], ENT_QUOTES, 'UTF-8')."`; port `".(int)$env['server_port']."`; XAMPP socket `".INSPECT_SOCKET."`.\n"
            . "- **VERIFIED:** Foreign-key, unique and CHECK enforcement enabled. Grant parser accepted only global USAGE and the exact approved disposable-schema privilege set.\n"
            . "- **VERIFIED:** Metadata query allowlist returned all thirteen expected operational, academic, and FK-parent tables. No application rows were queried.\n"
            . "- Collected at `".$stamp."`. Disposable schema evidence only; this is not evidence about `smart_instructor_system` or production.\n\n"
            . $comparison . "\n## Table engines and collations\n\n".markdownTable($tables, ['TABLE_NAME','TABLE_TYPE','ENGINE','TABLE_COLLATION'])
            . "\n## Column definitions\n\n".markdownTable($columns, ['TABLE_NAME','ORDINAL_POSITION','COLUMN_NAME','COLUMN_TYPE','IS_NULLABLE','COLUMN_DEFAULT','EXTRA','GENERATION_EXPRESSION','CHARACTER_SET_NAME','COLLATION_NAME','DATA_TYPE'])
            . "\n## Indexes\n\n".markdownTable($indexes, ['TABLE_NAME','INDEX_NAME','NON_UNIQUE','SEQ_IN_INDEX','COLUMN_NAME','COLLATION','SUB_PART','NULLABLE','INDEX_TYPE','EXPRESSION'])
            . "\n## Key-column constraints\n\n".markdownTable($keyUsage, ['TABLE_NAME','CONSTRAINT_NAME','CONSTRAINT_TYPE','COLUMN_NAME','ORDINAL_POSITION','POSITION_IN_UNIQUE_CONSTRAINT','REFERENCED_TABLE_SCHEMA','REFERENCED_TABLE_NAME','REFERENCED_COLUMN_NAME'])
            . "\n## Referential actions\n\n".markdownTable($referential, ['CONSTRAINT_NAME','TABLE_NAME','REFERENCED_TABLE_NAME','UPDATE_RULE','DELETE_RULE'])
            . "\n## CHECK constraints\n\n".markdownTable($checks, ['TABLE_NAME','CONSTRAINT_NAME','CHECK_CLAUSE'])
            . "\n## Triggers\n\n".markdownTable($triggers, ['TRIGGER_NAME','EVENT_MANIPULATION','EVENT_OBJECT_TABLE','ACTION_TIMING','ACTION_STATEMENT'])
            . "\n## SHOW CREATE TABLE definitions\n\n";
        foreach ($ddl as $table => $definition) $md .= "### `".$table."`\n\n```sql\n".$definition."\n```\n\n";
        $md .= "## Special column checks\n\n";
        foreach (['timetable_requirements'=>['student_year','finalized'],'timetables'=>['requirement_id']] as $table => $names) {
            foreach ($names as $name) {
                $match = array_values(array_filter($columns, static fn($r) => $r['TABLE_NAME']===$table && $r['COLUMN_NAME']===$name));
                $md .= '- **VERIFIED:** `'.$table.'.'.$name.'` '.($match ? 'is present: `'.htmlspecialchars((string)$match[0]['COLUMN_TYPE'], ENT_QUOTES, 'UTF-8').'`, nullable=`'.$match[0]['IS_NULLABLE'].'`, default=`'.htmlspecialchars((string)($match[0]['COLUMN_DEFAULT'] ?? 'NULL'), ENT_QUOTES, 'UTF-8').'`.' : 'is absent from visible column metadata.')."\n";
            }
        }
        $md .= "\n**Scope limitation:** disposable schema only. This runtime evidence does not establish production structure. No application rows were queried.\n";
        updateRuntimeReportBlock($md);
        fwrite(STDOUT, "PASS: restricted disposable schema inspected. Report: docs/UCSC_MILESTONE_06_1_2_DISPOSABLE_SCHEMA_VERIFICATION.md\n");
        exit(0);
    } catch (Throwable $error) {
        if (is_string($password ?? null)) unset($password);
        $safe = "## Actual disposable runtime metadata — UNVERIFIED\n\n**STOP:** Runtime metadata collection stopped during `".htmlspecialchars($phase, ENT_QUOTES, 'UTF-8')."`. No schema conclusion is drawn from an incomplete inspection. No business records were queried and no database-changing statement is in the allowlist.\n\nResolve the local authentication/metadata issue and rerun from an interactive terminal; do not use root or the working database.";
        try { updateRuntimeReportBlock($safe); } catch (Throwable $ignored) { /* preserve the existing report */ }
        fwrite(STDERR, "STOP: ".($error instanceof PDOException ? 'database metadata operation failed.' : $error->getMessage())."\n");
        exit(1);
    }
}

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) runInspection();
