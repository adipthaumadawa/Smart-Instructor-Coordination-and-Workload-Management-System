<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

function ensure(bool $ok, string $why): void {
    if (!$ok) throw new RuntimeException($why);
}

function contract(): array {
    return json_decode(file_get_contents(__DIR__.'/../database/unified_schema.json'), true, 512, JSON_THROW_ON_ERROR);
}

// SHOW CREATE output from MariaDB 10.4.32. Ignore counters and declaration order,
// retaining composite key order, constraint names, defaults and referential actions.
function definitions(array $lines): array {
    $parts = [];
    foreach ($lines as $line) {
        $line = rtrim(trim($line), ',');
        if (str_starts_with($line, ') ENGINE=')) {
            $line = preg_replace('/ AUTO_INCREMENT=\d+/', '', $line);
        }
        $parts[] = $line;
    }
    sort($parts);
    return $parts;
}

function validateTarget(string $db): void {
    ensure(preg_match('/^[a-z][a-z0-9_]{0,63}$/D',$db)===1
        && !str_starts_with($db,'ucsc_')
        && !in_array($db,['mysql','information_schema','performance_schema','sys','phpmyadmin'],true),
        'Invalid or reserved target');
}

// Loopback only. Require the intended port even for socket connections.
function endpoint(string $port, string $socket): array {
    ensure(preg_match('/^[1-9][0-9]{0,4}$/D',$port)===1 && (int)$port<=65535,
        'Set SIC_DB_PORT to the local MariaDB port');
    ensure($socket==='' || ($socket[0]==='/' && !preg_match('/[;[:cntrl:]]/',$socket)),
        'SIC_DB_SOCKET must be an absolute Unix socket path');
    return [$port,$socket];
}

function localEndpoint(): array {
    return endpoint((string)getenv('SIC_DB_PORT'),(string)getenv('SIC_DB_SOCKET'));
}

function verifyEndpoint(PDO $p,?string $db): void {
    if ($db!==null) validateTarget($db);
    [$port,$socket]=localEndpoint();
    $row=$p->query('SELECT DATABASE(),@@port,@@socket,VERSION(),@@skip_networking')->fetch(PDO::FETCH_NUM);
    ensure($row[0]===$db && (string)$row[1]===$port && ($socket==='' ? !$row[4] : $socket===$row[2]),
        'Wrong schema, port or socket');
    ensure(str_starts_with($row[3],'10.4.32-MariaDB'), 'Unsupported server. Expected MariaDB 10.4.32');
    ensure((bool)$p->query('SELECT @@foreign_key_checks AND @@unique_checks AND @@check_constraint_checks
        AND @@lower_case_table_names=0 AND @@sql_quote_show_create=1')->fetchColumn(),
        'Unexpected server or enforcement settings');
}

function inspectAccount(PDO $p, string $db): void {
    verifyEndpoint($p,$db);
    $scope = ' ON `'.str_replace('_', '\\_', $db).'`.* TO ';
    $found = false;
    foreach ($p->query('SHOW GRANTS') as [$grant]) {
        if (str_starts_with($grant,'GRANT USAGE ON *.* TO ') && !str_contains($grant,'WITH GRANT OPTION')) continue;
        $parts = explode($scope, $grant);
        ensure(count($parts) === 2 && str_starts_with($grant,'GRANT ') && !str_contains($grant,'WITH GRANT OPTION'), 'Account must have only exact schema grants');
        $rights = explode(', ',substr($parts[0],6));
        ensure(!array_diff($rights,['SELECT','INSERT','CREATE','ALTER','REFERENCES','INDEX','TRIGGER'])
            && !array_diff(['SELECT','CREATE','ALTER','INDEX','TRIGGER'],$rights), 'Unexpected migration privileges');
        $found = true;
    }
    ensure($found, 'Missing restricted grant');
    ensure(!$p->query('SHOW TRIGGERS')->fetch(), 'Triggers require manual review');
}

function plan(PDO $p): array {
    $tables = $p->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $current = [];
    foreach ($tables as $t) {
        ensure(preg_match('/^[a-z_]+$/D',$t)===1,'Unexpected object name');
        $current[$t] = explode("\n",$p->query("SHOW CREATE TABLE `$t`")->fetch()[1]);
    }
    $changes = schemaPlan($current);
    foreach (['leave_records','replacement_requests'] as $t) {
        ensure(!$p->query("SELECT 1 FROM $t WHERE status=0 LIMIT 1")->fetch(),"Invalid $t status");
    }
    ensure((int)$p->query('SELECT COUNT(*) FROM roles WHERE id BETWEEN 1 AND 7')->fetchColumn()===7,'Missing application role IDs');
    if (!str_contains($changes['timetable_requirements']??'', 'ADD COLUMN `finalized`')) {
        ensure(!$p->query('SELECT 1 FROM timetable_requirements WHERE finalized NOT IN (0,1) LIMIT 1')->fetch(),'Invalid finalized flag');
    }
    return $changes;
}

function schemaPlan(array $current): array {
    $schema = contract();
    $tables = array_keys($current);
    $academic = ['ucsc_workload_terms','ucsc_course_offerings','ucsc_term_roster',
        'ucsc_activity_allocations','ucsc_timetable_links','ucsc_workload_events',
        'ucsc_allocation_timetable_sources','ucsc_timetable_mapping_history'];
    ensure(!array_diff($tables,array_keys($schema)), 'Unexpected table or view');
    ensure(in_array(count(array_intersect($tables,$academic)),[0,8],true), 'Partial UCSC schema');
    $optional = ['password_resets','password_reset_requests','leave_task_reassignments','timetable_settings'];
    $add = [
        'timetable_requirements'=>['finalized','student_year'],
        'lecture_hall_bookings'=>['required_capacity','remarks'],
        'leave_records'=>['duration_type','half_day_session'],
        'timetables'=>['requirement_id'],
    ];
    $changes = [];
    foreach ($schema as $t=>$lines) {
        if (!in_array($t,$tables,true)) {
            ensure(in_array($t,array_merge($optional,$academic),true), "Missing base table $t");
            continue;
        }
        $actual = definitions($current[$t]);
        $expected = definitions($lines);
        $extra = array_values(array_diff($actual,$expected));
        $missing = array_values(array_diff($expected,$actual));
        if ($t === 'timetable_settings' && $extra === [') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci']
            && $missing === [') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci']) continue;
        if ($t === 'leave_records') {
            $legacy = ["`duration` enum('Full Day','Half Day') NOT NULL DEFAULT 'Full Day'",
                       "`half_day_period` enum('Morning','Afternoon') DEFAULT NULL"];
            if (!array_diff($legacy,$extra)) {
                ensure(!array_filter($missing,fn($d)=>preg_match('/^`(duration_type|half_day_session)`/',$d)), 'Legacy leave values require manual reconciliation');
                $extra = array_diff($extra,$legacy);
            }
        }
        $ops = [];
        foreach ($missing as $def) {
            if (preg_match('/^`(\w+)` /',$def,$m) && in_array($m[1],$add[$t]??[],true)) {
                $ops[] = "ADD COLUMN $def".($m[1]==='finalized'?' AFTER status':'');
            } elseif (in_array($t,['leave_records','replacement_requests'],true) && str_starts_with($def,'`status` enum(')) {
                $old = str_replace(",'Cancelled'",'',$def);
                ensure(in_array($old,$extra,true),"Unexpected $t status");
                $extra = array_diff($extra,[$old]);
                $ops[] = "MODIFY COLUMN $def";
            } elseif ($t==='timetables' && preg_match('/^(KEY|CONSTRAINT) `timetables_requirement_fk`/',$def)) {
                ensure(in_array('`requirement_id` int(11) DEFAULT NULL',$missing,true),'Partial timetable link');
                $ops[] = "ADD $def";
            } else {
                throw new RuntimeException("Unexpected definition in $t");
            }
        }
        ensure(!$extra,"Unexpected columns, keys or options in $t");
        if ($ops) {
            // Columns must precede their indexes and constraints.
            $order = ['COLUMN'=>0,'KEY'=>1,'CONSTRAINT'=>2];
            usort($ops,fn($a,$b)=>($order[explode(' ',$a)[1]]??3) <=> ($order[explode(' ',$b)[1]]??3));
            $changes[$t] = "ALTER TABLE `$t` ".implode(', ',$ops);
        }
    }
    foreach (array_merge($optional,$academic) as $t) {
        if (!in_array($t,$tables,true)) $changes[$t] = implode("\n",$schema[$t]);
    }
    return $changes;
}

// A dump can load with foreign_key_checks=0. Validate even composite relationships.
function verifyLinks(PDO $p): void {
    $groups = [];
    foreach ($p->query("SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
        FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL") as [$t,$key,$c,$parent,$id]) {
        $groups[$t][$key][$parent][$c]=$id;
    }
    foreach ($groups as $t=>$keys) foreach ($keys as $parents) foreach ($parents as $parent=>$pairs) {
        $on = $present = [];
        foreach ($pairs as $c=>$id) {
            $on[]="a.`$c`=b.`$id`";
            $present[]="a.`$c` IS NOT NULL";
        }
        $sql="SELECT 1 FROM `$t` a LEFT JOIN `$parent` b ON ".implode(' AND ',$on).
            ' WHERE '.implode(' AND ',$present)." AND b.`$id` IS NULL LIMIT 1";
        ensure(!$p->query($sql)->fetch(),"Orphan in $t");
    }
}

function snapshot(PDO $p, array $projection=[]): array {
    if (!$projection) {
        foreach ($p->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $projection[$t]=$p->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_COLUMN);
        }
    }
    $result=[];
    foreach ($projection as $t=>$columns) {
        $hashes=[];
        foreach ($p->query('SELECT `'.implode('`,`',$columns)."` FROM `$t`",PDO::FETCH_NUM) as $row) {
            $hashes[]=hash('sha256',serialize($row));
        }
        sort($hashes);
        $result[$t]=[count($hashes),hash('sha256',implode('',$hashes))];
    }
    return [$projection,$result];
}

function installBase(PDO $p): void {
    ensure(!$p->query('SHOW TABLES')->fetch(),'Install requires empty database');
    ensure($p->query('SELECT @@collation_database')->fetchColumn()==='utf8mb4_unicode_ci',
        'Install requires utf8mb4_unicode_ci');
    $sql=str_replace("\r\n","\n",file_get_contents(__DIR__.'/../database/smart_instructor_system.sql'));
    ensure(hash('sha256',$sql)==='18364d58897a71fcba1f7675dc12a79f2b8202e70f953cdda5ccfd2d04194767','Unreviewed installer');
    $sql=substr($sql,strpos($sql,'CREATE TABLE `academic_streams`'));
    ensure(!preg_match('/^\s*(DROP\b|USE\b|CREATE DATABASE|INSERT INTO `users`)/im',$sql),'Unsafe installer');
    foreach (preg_split('/;\s*\n/', $sql) as $q) if (trim($q)!=='') $p->exec($q);
}

// SHOW EVENTS requires EVENT, which would also allow scheduling database writes.
// Keep the full inventory on a separate read-only session on the same local server.
function verifyWorkingInventory(PDO $inventory, string $db): void {
    $inventory->exec('START TRANSACTION READ ONLY');
    try {
        verifyEndpoint($inventory,$db);
        foreach (['FUNCTION','PROCEDURE'] as $type) {
            ensure(!$inventory->query("SHOW $type STATUS WHERE Db=DATABASE()")->fetch(),'Review routines');
        }
        ensure(!$inventory->query('SHOW EVENTS')->fetch(),'Review events');
        // Filtered SHOW output from a low-visibility account is insufficient.
        foreach (['proc','event'] as $table) {
            ensure(!$inventory->query("SELECT 1 FROM mysql.`$table` WHERE db=DATABASE() LIMIT 1")->fetch(),
                'Review stored objects');
        }
    } finally {
        $inventory->exec('ROLLBACK');
    }
}

function runMigration(PDO $p,string $db,string $mode,string $confirmation,?PDO $inventory=null): void {
    validateTarget($db);
    ensure(in_array($mode,['check','trial','install','apply'],true),'Unknown operation');
    inspectAccount($p,$db);
    $trial=preg_match('/^sicrestore[a-f0-9]{12}$/D',$db);
    if ($mode==='trial') ensure((bool)$trial,'Trial requires a fresh restore target');
    if ($mode==='install') ensure((bool)preg_match('/^sicclean[a-f0-9]{12}$/D',$db),'Use a new clean target');
    if ($mode!=='check') ensure($confirmation==="$mode-$db",'Explicit target confirmation required');
    if ($mode==='apply') {
        ensure(!$trial,'Use trial on a restore');
        ensure($inventory!==null && $inventory!==$p,'Separate inventory connection required');
        verifyWorkingInventory($inventory,$db);
        ensure(getenv('SIC_VERIFIED_RESTORE')==="backup-and-trial-verified-$db",'Verified backup and trial required');
    }
    ensure((int)$p->query("SELECT GET_LOCK(SHA2('sic.$db',256),0)")->fetchColumn()===1,'Migration already running');
    try {
        if ($mode==='install') installBase($p);
        $changes=plan($p);
        verifyLinks($p);
        echo count($changes)." pending tables ".implode(', ',array_keys($changes)).PHP_EOL;
        if ($mode==='check') return;
        [$projection,$before]=snapshot($p);
        foreach ($changes as $table=>$sql) {
            echo "Applying $table\n";
            $p->exec($sql);
        }
        ensure(!plan($p),'Incomplete migration');
        verifyLinks($p);
        ensure(snapshot($p,$projection)[1]===$before,'Original records changed');
        echo count($before)." original tables matched. Schema and foreign keys verified.\n";
    } finally {
        $p->query("SELECT RELEASE_LOCK(SHA2('sic.$db',256))");
    }
}

function secretPrompt(string $label): string {
    $tty=@fopen('/dev/tty','r+');
    ensure((bool)$tty,'Local interactive terminal required');
    fwrite($tty,"$label (hidden) ");
    exec('stty -echo < /dev/tty',$out,$status);
    ensure(!$status,'Cannot hide input');
    try {
        $line=fgets($tty);
        ensure($line!==false,'Input cancelled');
        return rtrim($line,"\r\n");
    } finally {
        exec('stty echo < /dev/tty');
        fwrite($tty,"\n");
        fclose($tty);
    }
}

function connectLocal(?string $db,string $user,string $password): PDO {
    if ($db!==null) validateTarget($db);
    [$port,$socket]=localEndpoint();
    $target=$socket==='' ? "host=127.0.0.1;port=$port" : "unix_socket=$socket";
    if ($db!==null) $target.=";dbname=$db";
    $p=new PDO("mysql:$target;charset=utf8mb4",$user,$password,
        [PDO::ATTR_EMULATE_PREPARES=>false,PDO::MYSQL_ATTR_MULTI_STATEMENTS=>false]);
    verifyEndpoint($p,$db);
    return $p;
}

function createFirstAdmin(PDO $p,string $email,string $password): void {
    ensure(!$p->query('SELECT 1 FROM users LIMIT 1')->fetch(),'Users already present');
    $stmt=$p->prepare("INSERT INTO users (username,email,password,full_name,role_id,status)
        VALUES ('admin',?,?,'System Administrator',1,'active')");
    $stmt->execute([$email,password_hash($password,PASSWORD_DEFAULT)]);
}

function firstAdminInput(): array {
    fwrite(STDERR,'First administrator email: ');
    $email=trim((string)fgets(STDIN));
    ensure(strlen($email)<=100 && filter_var($email,FILTER_VALIDATE_EMAIL),'Invalid email');
    $password=secretPrompt('New administrator password');
    ensure(strlen($password)>=12 && strlen($password)<=72 && hash_equals($password,secretPrompt('Repeat password')),
        'Passwords must match and be 12 to 72 bytes');
    return [$email,$password];
}
