<?php
declare(strict_types=1);

require_once __DIR__.'/../includes/ucsc/WorkloadRepository.php';
require_once __DIR__.'/../includes/ucsc/WorkloadService.php';

const TARGET_DB='ucsc_workload_disposable_42';
const EXPECTED_USER='ucsc_test@localhost';
const EXPECTED_VERSION='10.4.32-MariaDB';
const EXPECTED_SOCKET='/opt/lampp/var/mysql/mysql.sock';
const EXPECTED_PORT=3307;
const REQUIRED_DATABASE_PRIVILEGES=['SELECT','INSERT','UPDATE','DELETE','CREATE','ALTER','DROP','REFERENCES','INDEX','CREATE VIEW','SHOW VIEW'];

function failTest(string $message): never { throw new RuntimeException($message); }
function assertTest(bool $condition,string $message): void { if (!$condition) failTest($message); }
function bindParameters(PDOStatement $stmt,array $params,string $failure='Query parameter binding failed.'): void {
    $position=1;
    foreach ($params as $key=>$value) {
        $parameter=is_int($key)?$position++:$key;
        $type=match(true) { $value===null=>PDO::PARAM_NULL,is_bool($value)=>PDO::PARAM_BOOL,is_int($value)=>PDO::PARAM_INT,default=>PDO::PARAM_STR };
        if (!$stmt->bindValue($parameter,$value,$type)) failTest($failure);
    }
}
function queryRows(PDO $pdo,string $sql,array $params=[]): array {
    $stmt=$pdo->prepare($sql); if ($stmt===false) failTest('Preflight query preparation failed.');
    bindParameters($stmt,$params,'Preflight parameter binding failed.');
    if (!$stmt->execute()) failTest('Preflight query execution failed.');
    $rows=$stmt->fetchAll(PDO::FETCH_ASSOC); if ($rows===false) failTest('Preflight result retrieval failed.');
    return $rows;
}
function queryScalar(PDO $pdo,string $sql,array $params=[]): mixed {
    $rows=queryRows($pdo,$sql,$params); if (!$rows) return null; $row=$rows[0]; return reset($row);
}
function validateGrantLines(array $lines): void {
    $seen=[];
    $expectedScope='`'.str_replace('_','\\_',TARGET_DB).'`.*';
    foreach ($lines as $line) {
        if (!is_string($line) || preg_match('/\bWITH\s+GRANT\s+OPTION\b/i',$line)) failTest('Unexpected grant option or malformed grant.');
        if (!preg_match('/^GRANT (.+?) ON (.+?) TO `ucsc_test`@`localhost`(?: (.*))?$/D',$line,$m)) {
            failTest('Unexpected role, proxy grant or grantee.');
        }
        $privilegeText=$m[1]; $scope=$m[2]; $suffix=$m[3]??null;
        $privileges=array_map(static fn($p)=>strtoupper(trim($p)),explode(',',$privilegeText));
        if ($scope==='*.*') {
            $authClause=$suffix===null || preg_match('/^IDENTIFIED (?:BY PASSWORD|VIA mysql_native_password USING) \'\*[0-9A-Fa-f]{40}\'$/D',$suffix)===1;
            if ($privileges!==['USAGE'] || !$authClause || isset($seen[$scope])) failTest('Unexpected global privilege scope.');
        } elseif ($scope===$expectedScope) {
            if ($suffix!==null || isset($seen[$scope]) || count($privileges)!==count(REQUIRED_DATABASE_PRIVILEGES)
                || array_diff($privileges,REQUIRED_DATABASE_PRIVILEGES) || array_diff(REQUIRED_DATABASE_PRIVILEGES,$privileges)) {
                failTest('Unexpected database privilege set or schema scope.');
            }
        } else {
            failTest('Unexpected database scope or wildcard grant.');
        }
        $seen[$scope]=true;
    }
    if (count($seen)!==2 || !isset($seen['*.*'],$seen[$expectedScope])) failTest('Incomplete restricted account grants.');
}
function assertScopedGrants(PDO $pdo): void {
    $rows=queryRows($pdo,'SHOW GRANTS FOR CURRENT_USER;');
    validateGrantLines(array_map(static fn($row)=>(string)reset($row),$rows));
}
function assertEnvironment(PDO $pdo): void {
    $row=queryRows($pdo,'SELECT CURRENT_USER() AS account, DATABASE() AS selected_db, VERSION() AS server_version, @@port AS server_port, @@socket AS server_socket, @@SESSION.foreign_key_checks AS fk_checks, @@SESSION.unique_checks AS unique_checks, @@SESSION.check_constraint_checks AS check_checks')[0]??null;
    assertTest($row!==null,'Server identity query returned no row.');
    assertTest($row['account']===EXPECTED_USER,'Authenticated database account is not authorized.');
    assertTest($row['selected_db']===TARGET_DB,'Selected database is not the disposable target.');
    assertTest(str_starts_with((string)$row['server_version'],EXPECTED_VERSION),'Unexpected MariaDB server version.');
    assertTest((int)$row['server_port']===EXPECTED_PORT && $row['server_socket']===EXPECTED_SOCKET,'Unexpected MariaDB endpoint.');
    assertTest((int)$row['fk_checks']===1 && (int)$row['unique_checks']===1 && (int)$row['check_checks']===1,'Required integrity enforcement is disabled.');
    assertScopedGrants($pdo);
}
function assertMigratedSchema(PDO $pdo): void {
    $tables=['ucsc_workload_terms','ucsc_course_offerings','ucsc_activity_allocations','ucsc_term_roster','ucsc_timetable_links','ucsc_workload_events'];
    $total=(int)queryScalar($pdo,"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=:db AND TABLE_TYPE='BASE TABLE'",[':db'=>TARGET_DB]);
    assertTest($total===33,'Disposable database table count differs from verified baseline.');
    $ph=implode(',',array_fill(0,count($tables),'?'));
    $found=(int)queryScalar($pdo,"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_TYPE='BASE TABLE' AND TABLE_NAME IN ($ph)",array_merge([TARGET_DB],$tables));
    assertTest($found===6,'Expected academic tables are not all present.');
    $innodb=(int)queryScalar($pdo,"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_TYPE='BASE TABLE' AND ENGINE='InnoDB' AND TABLE_NAME IN ($ph)",array_merge([TARGET_DB],$tables));
    assertTest($innodb===6,'Academic tables are not all InnoDB.');
    $columns=(int)queryScalar($pdo,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME IN ($ph)",array_merge([TARGET_DB],$tables));
    assertTest($columns===59,'Academic column count differs from accepted migration schema.');
    $fks=(int)queryScalar($pdo,"SELECT COUNT(DISTINCT TABLE_NAME,CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=? AND TABLE_NAME IN ($ph) AND REFERENCED_TABLE_NAME IS NOT NULL",array_merge([TARGET_DB],$tables));
    assertTest($fks===14,'Academic foreign-key count differs from accepted migration schema.');
    $indexes=(int)queryScalar($pdo,"SELECT COUNT(DISTINCT TABLE_NAME,INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME IN ($ph)",array_merge([TARGET_DB],$tables));
    assertTest($indexes===28,'Academic index count differs from accepted migration schema.');
    $checks=(int)queryScalar($pdo,"SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=? AND TABLE_NAME IN ($ph) AND CONSTRAINT_TYPE='CHECK'",array_merge([TARGET_DB],$tables));
    assertTest($checks===12,'Academic CHECK constraint count differs from accepted migration schema.');
    $allFks=(int)queryScalar($pdo,'SELECT COUNT(DISTINCT TABLE_NAME,CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=:db AND REFERENCED_TABLE_NAME IS NOT NULL',[':db'=>TARGET_DB]);
    assertTest($allFks===53,'Database foreign-key count differs from verified baseline.');
    $parent=(int)queryScalar($pdo,"SELECT COUNT(*) FROM information_schema.COLUMNS c INNER JOIN information_schema.STATISTICS s ON s.TABLE_SCHEMA=c.TABLE_SCHEMA AND s.TABLE_NAME=c.TABLE_NAME AND s.COLUMN_NAME=c.COLUMN_NAME AND s.INDEX_NAME='PRIMARY' AND s.SEQ_IN_INDEX=1 WHERE c.TABLE_SCHEMA=:db AND c.TABLE_NAME='instructors' AND c.COLUMN_NAME='id' AND c.DATA_TYPE='int' AND c.COLUMN_TYPE NOT LIKE '%unsigned%' AND c.IS_NULLABLE='NO'",[':db'=>TARGET_DB]);
    assertTest($parent===1,'Instructor parent foreign-key definition is incompatible.');
}
function tableRowCounts(PDO $pdo): array {
    $tables=queryRows($pdo,"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=:db AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME",[':db'=>TARGET_DB]);
    $counts=[];
    foreach($tables as $row) {
        $name=(string)$row['TABLE_NAME'];
        if(!preg_match('/^[a-z][a-z0-9_]*$/D',$name)) failTest('Unexpected table identifier in disposable schema.');
        $counts[$name]=(int)queryScalar($pdo,'SELECT COUNT(*) FROM `'.$name.'`');
    }
    ksort($counts); return $counts;
}
function verifyEmptyBaseline(PDO $pdo): array {
    $counts=tableRowCounts($pdo);
    assertTest(count($counts)===33,'Disposable baseline does not contain the verified 33 tables.');
    assertTest(!array_filter($counts,static fn($count)=>$count!==0),'Disposable baseline is not empty; no writes were attempted.');
    $affected=['roles','departments','academic_streams','users','instructors','timetable_requirements',
        'ucsc_workload_terms','ucsc_course_offerings','ucsc_term_roster','ucsc_activity_allocations','ucsc_timetable_links'];
    $placeholders=implode(',',array_fill(0,count($affected),'?'));
    $engines=queryRows($pdo,"SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME IN ($placeholders)",array_merge([TARGET_DB],$affected));
    assertTest(count($engines)===count($affected) && !array_filter($engines,static fn($row)=>$row['ENGINE']!=='InnoDB'),'A table receiving synthetic fixture records is not InnoDB.');
    return $counts;
}
function insertSyntheticParents(PDO $pdo): void {
    $passwordMarker=bin2hex(random_bytes(32)); // Synthetic, transaction-local, never used to authenticate or printed.
    $statements=[
        ["INSERT INTO roles(id,role_name) VALUES (91001,'Synthetic UCSC test role')",[]],
        ["INSERT INTO departments(id,name,code) VALUES (91001,'Synthetic department','TEST52')",[]],
        ["INSERT INTO academic_streams(id,name,code) VALUES (91001,'Synthetic stream','TEST52')",[]],
        ["INSERT INTO users(id,username,email,password,full_name,role_id) VALUES (91001,'ucsc_fixture_instructor','instructor@example.invalid',:pwd1,'Synthetic Instructor',91001),(91002,'ucsc_fixture_actor','actor@example.invalid',:pwd2,'Synthetic Actor',91001)",[":pwd1"=>$passwordMarker,":pwd2"=>$passwordMarker]],
        ["INSERT INTO instructors(id,user_id,employee_id,first_name,last_name,department_id,academic_stream_id) VALUES (91001,91001,'SYNTHETIC52','Synthetic','Instructor',91001,91001)",[]],
        ["INSERT INTO timetable_requirements(id,day_of_week,start_time,end_time,subject,academic_stream_id) VALUES (91001,'Monday','09:00:00','10:00:00','Synthetic requirement',91001)",[]],
    ];
    foreach($statements as [$sql,$params]) {
        $stmt=$pdo->prepare($sql); if($stmt===false) failTest('Synthetic parent statement preparation failed.');
        bindParameters($stmt,$params,'Synthetic parent parameter binding failed.');
        if(!$stmt->execute()) failTest('Synthetic parent insert failed.');
    }
    unset($passwordMarker);
}
function insertTerm(PDO $pdo,string $year,int $semester,int $revision,string $status,?string $predecessor): string {
    $published=$status==='draft'?null:date('Y-m-d H:i:s');
    $sql='INSERT INTO ucsc_workload_terms (academic_year,semester,revision,status,formula_version,predecessor_id,source_policy,created_at,published_at) VALUES (:year,:semester,:revision,:status,:formula,:predecessor,:policy,CURRENT_TIMESTAMP(6),:published)';
    $st=$pdo->prepare($sql); if (!$st) failTest('Synthetic term statement preparation failed.');
    $binds=[':year'=>[$year,PDO::PARAM_STR],':semester'=>[$semester,PDO::PARAM_INT],':revision'=>[$revision,PDO::PARAM_INT],':status'=>[$status,PDO::PARAM_STR],':formula'=>['ucsc-v1',PDO::PARAM_STR],':predecessor'=>[$predecessor,$predecessor===null?PDO::PARAM_NULL:PDO::PARAM_STR],':policy'=>['synthetic-test',PDO::PARAM_STR],':published'=>[$published,$published===null?PDO::PARAM_NULL:PDO::PARAM_STR]];
    foreach($binds as $key=>[$value,$type]) if(!$st->bindValue($key,$value,$type)) failTest('Synthetic term parameter binding failed.');
    if(!$st->execute()) failTest('Synthetic term insert failed.');
    return (string)$pdo->lastInsertId();
}
function insertOffering(PDO $pdo,string $termId,string $key,?string $lecture,?string $course,?int $students,?string $lectureOverride,?string $courseOverride,?string $markingOverride): string {
    $st=$pdo->prepare('INSERT INTO ucsc_course_offerings (term_id,offering_key,course_code,title,weekly_lecture_hours,weekly_coursework_hours,student_count,lecture_semester_override,coursework_semester_override,marking_semester_override,source_row) VALUES (:term,:key,NULL,:title,:lecture,:course,:students,:lo,:co,:mo,NULL)');
    if(!$st) failTest('Synthetic offering statement preparation failed.');
    $params=[':term'=>[$termId,PDO::PARAM_STR],':key'=>[$key,PDO::PARAM_STR],':title'=>['Synthetic validation offering',PDO::PARAM_STR],':lecture'=>[$lecture,$lecture===null?PDO::PARAM_NULL:PDO::PARAM_STR],':course'=>[$course,$course===null?PDO::PARAM_NULL:PDO::PARAM_STR],':students'=>[$students,$students===null?PDO::PARAM_NULL:PDO::PARAM_INT],':lo'=>[$lectureOverride,$lectureOverride===null?PDO::PARAM_NULL:PDO::PARAM_STR],':co'=>[$courseOverride,$courseOverride===null?PDO::PARAM_NULL:PDO::PARAM_STR],':mo'=>[$markingOverride,$markingOverride===null?PDO::PARAM_NULL:PDO::PARAM_STR]];
    foreach($params as $key=>[$value,$type]) if(!$st->bindValue($key,$value,$type)) failTest('Synthetic offering parameter binding failed.');
    if(!$st->execute()) failTest('Synthetic offering insert failed.'); return (string)$pdo->lastInsertId();
}
function insertRoster(PDO $pdo,string $term,string $instructor,string $coverage): void {
    $st=$pdo->prepare('INSERT INTO ucsc_term_roster (term_id,instructor_id,coverage,confirmed_by,confirmed_at) VALUES (:term,:instructor,:coverage,NULL,:confirmed)');
    if(!$st) failTest('Synthetic roster statement preparation failed.');
    $confirmed=$coverage==='confirmed'?date('Y-m-d H:i:s'):null;
    foreach([':term'=>[$term,PDO::PARAM_STR],':instructor'=>[(int)$instructor,PDO::PARAM_INT],':coverage'=>[$coverage,PDO::PARAM_STR],':confirmed'=>[$confirmed,$confirmed===null?PDO::PARAM_NULL:PDO::PARAM_STR]] as $key=>[$value,$type]) if(!$st->bindValue($key,$value,$type)) failTest('Synthetic roster parameter binding failed.');
    if(!$st->execute()) failTest('Synthetic roster insert failed.');
}
function insertAllocation(PDO $pdo,string $term,string $offering,string $instructor,string $category,string $occurrence): void {
    $st=$pdo->prepare('INSERT INTO ucsc_activity_allocations (term_id,offering_id,instructor_id,category,occurrence_key,lecture_mode,lecture_fraction,lecture_literal_hours,manual_retained,source_ref) VALUES (:term,:offering,:instructor,:category,:occurrence,NULL,NULL,NULL,0,NULL)');
    if(!$st) failTest('Synthetic allocation statement preparation failed.');
    foreach([':term'=>[$term,PDO::PARAM_STR],':offering'=>[$offering,PDO::PARAM_STR],':instructor'=>[(int)$instructor,PDO::PARAM_INT],':category'=>[$category,PDO::PARAM_STR],':occurrence'=>[$occurrence,PDO::PARAM_STR]] as $key=>[$value,$type]) if(!$st->bindValue($key,$value,$type)) failTest('Synthetic allocation parameter binding failed.');
    if(!$st->execute()) failTest('Synthetic allocation insert failed.');
}
function insertLink(PDO $pdo,string $requirement,string $offering,string $actor,string $occurrence): void {
    $st=$pdo->prepare('INSERT INTO ucsc_timetable_links (requirement_id,offering_id,category,occurrence_key,linked_by,linked_at) VALUES (:requirement,:offering,:category,:occurrence,:actor,UTC_TIMESTAMP(6))');
    if(!$st) failTest('Synthetic link statement preparation failed.');
    foreach([':requirement'=>[(int)$requirement,PDO::PARAM_INT],':offering'=>[$offering,PDO::PARAM_STR],':category'=>['practical',PDO::PARAM_STR],':occurrence'=>[$occurrence,PDO::PARAM_STR],':actor'=>[(int)$actor,PDO::PARAM_INT]] as $key=>[$value,$type]) if(!$st->bindValue($key,$value,$type)) failTest('Synthetic link parameter binding failed.');
    if(!$st->execute()) failTest('Synthetic link insert failed.');
}
function runRuntimeTests(PDO $pdo): int {
    $baseline=verifyEmptyBaseline($pdo);
    $repo=new UcscWorkloadRepository($pdo); $service=new UcscWorkloadService($repo);
    $year=(string)random_int(2100,2180).'-'.(string)(random_int(2100,2180)+1);
    // Ensure a nine-character, unique academic-period key; it is synthetic and never printed.
    $year=substr($year,0,4).'-'.str_pad((string)(((int)substr($year,0,4))+1),4,'0',STR_PAD_LEFT);
    assertTest((int)queryScalar($pdo,'SELECT COUNT(*) FROM ucsc_workload_terms WHERE academic_year=:year',[':year'=>$year])===0,'Synthetic academic-year key already exists; stop without writes.');

    $testCount=0;
    // Harmless SELECT errors and genuine empty results must remain distinguishable.
    $queryFailed=false;
    try {
        $bad=$pdo->prepare('SELECT * FROM `ucsc_mariadb_readonly_missing_probe_52`');
        if($bad===false) $queryFailed=true;
        elseif($bad->execute()===false) $queryFailed=true;
    } catch(Throwable $ignored) { $queryFailed=true; }
    assertTest($queryFailed,'Expected a harmless read-only missing-table query to fail.'); $testCount++;
    assertTest(queryRows($pdo,'SELECT 1 AS result WHERE 1=0')===[],'Genuine empty SELECT result was not preserved.'); $testCount++;

    assertTest($service->getPublishedSemesterDistribution($year,1,1)===null && !$pdo->inTransaction(),'Service-owned successful read transaction did not close cleanly.'); $testCount++;
    try { $service->getSemesterDistribution('2147483647',1); failTest('Missing-term lookup unexpectedly succeeded.'); }
    catch(OutOfBoundsException $expected) { assertTest(!$pdo->inTransaction(),'Service-owned transaction was not cleaned up after failure.'); }
    $testCount++;

    $repo->beginConsistentReadTransaction();
    try {
        insertSyntheticParents($pdo);
        $instructor='91001'; $actor='91002'; $requirement='91001';
        $old=insertTerm($pdo,$year,1,1,'superseded',null);
        $current=insertTerm($pdo,$year,1,2,'published',$old);
        $confirmed=insertTerm($pdo,$year,2,1,'published',null);
        $pendingEmpty=insertTerm($pdo,$year,3,1,'published',null);
        $oldCourse=insertOffering($pdo,$old,'synthetic-old','2.000000','1.000000',8,null,null,null);
        $currentCourse=insertOffering($pdo,$current,'synthetic-current','2.125000','2.500000',230,'0.000000',null,'0.000000');
        $emptyCourse=insertOffering($pdo,$current,'synthetic-empty',null,null,null,null,null,null);
        insertOffering($pdo,$confirmed,'synthetic-confirmed','1.000000',null,null,null,null,null);
        insertRoster($pdo,$old,$instructor,'confirmed');
        insertRoster($pdo,$current,$instructor,'pending');
        insertRoster($pdo,$confirmed,$instructor,'confirmed');
        insertRoster($pdo,$pendingEmpty,$instructor,'pending');
        insertAllocation($pdo,$old,$oldCourse,$instructor,'practical','old-activity');
        insertAllocation($pdo,$current,$currentCourse,$instructor,'practical','current-activity');
        insertLink($pdo,$requirement,$currentCourse,$actor,'current-activity');

        assertTest($pdo->inTransaction(),'Fixture transaction unexpectedly ended before reads.'); $testCount++;
        $selected=$repo->findPublishedTerm($year,1,2);
        assertTest($selected!==null && $selected['id']===$current && $repo->findPublishedTerm($year,1,1)===null,'Exact current versus superseded revision lookup failed.'); $testCount++;
        $oldRows=$repo->listCourseOfferings($old,1); $newRows=$repo->listCourseOfferings($current,2);
        assertTest(count($oldRows)===1 && count($newRows)===2,'Term/revision offering isolation failed.'); $testCount++;
        assertTest($newRows[$currentCourse]['weekly_coursework_hours']==='2.500000' && $newRows[$currentCourse]['lecture_semester_override']==='0.000000' && $newRows[$currentCourse]['marking_semester_override']==='0.000000' && $newRows[$currentCourse]['student_count']===230,'MariaDB DECIMAL, numeric-string student count, NULL and zero normalization failed.'); $testCount++;
        assertTest($newRows[$emptyCourse]['weekly_lecture_hours']===null && $newRows[$emptyCourse]['student_count']===null,'Missing database values were not preserved.'); $testCount++;
        $currentAlloc=$repo->listInstructorAllocations($current,2,(int)$instructor);
        assertTest(count($currentAlloc)===1 && $currentAlloc[0]['offering_id']===$currentCourse,'Allocation term/revision and instructor parameter binding failed.'); $testCount++;
        $pending=$service->getInstructorSemesterSummary($current,2,$instructor)['workload'];
        assertTest($pending['coverage_status']==='pending' && $pending['known_hours_by_category']['practical']==='37.5' && $pending['total_hours']===null,'Pending instructor partial-workload behavior failed.'); $testCount++;
        $zero=$service->getInstructorSemesterSummary($confirmed,1,$instructor)['workload'];
        assertTest($zero['workload_state']==='confirmed_zero' && $zero['total_hours']==='0','Confirmed zero workload behavior failed.'); $testCount++;
        $unavailable=$service->getInstructorSemesterSummary($pendingEmpty,1,$instructor)['workload'];
        assertTest($unavailable['workload_state']==='coverage_pending' && $unavailable['total_hours']===null,'Pending empty roster member was treated as zero.'); $testCount++;
        $course=$service->getCourseWorkloadSummary($current,2,$currentCourse)['workload'];
        $dist=$service->getSemesterDistribution($current,2)['distribution'];
        $pub=$service->getPublishedSemesterDistribution($year,1,2);
        assertTest($selected['id']===$pub['term']['id'] && $pdo->inTransaction(),'Published selection changed within the caller-owned read snapshot.'); $testCount++;
        assertTest($course===$dist['courses'][$currentCourse] && $course===$pub['distribution']['courses'][$currentCourse] && $course['coverage_status']==='unverified' && $course['total_hours']===null && $course['hours']['practical']===null && $course['known_hours_by_category']['practical']==='37.5','Course coverage consistency failed across service methods.'); $testCount++;
        $empty=$dist['courses'][$emptyCourse];
        assertTest($empty['coverage_status']==='unavailable' && $empty['total_hours']===null && $empty['hours']['practical']===null,'Course without allocations was represented as zero.'); $testCount++;
        assertTest($pub['term']['id']===$current && $pub['term']['formula_version']==='ucsc-v1' && $dist['formula_version']==='ucsc-v1','Stored formula version/current published selection failed.'); $testCount++;
        $links=$repo->listTimetableActivityLinks($current,2);
        assertTest(count($links)===1 && $links[0]['requirement_id']===$requirement,'Synthetic timetable activity link query failed.'); $testCount++;
        // The exact term, offerings, allocations and roster were read while the same
        // helper-established REPEATABLE READ transaction remained active throughout.
        assertTest($pdo->inTransaction(),'Read service ended the caller-owned transaction.'); $testCount++;
        assertTest($pdo->rollBack(),'Unable to roll back synthetic fixtures.');
        assertTest(tableRowCounts($pdo)===$baseline,'One or more synthetic parent or academic records remained after rollback.'); $testCount++;
        return $testCount;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { try { $pdo->rollBack(); } catch (Throwable $ignored) {} }
        if (tableRowCounts($pdo)!==$baseline) failTest('Synthetic row-count baseline changed after rollback.');
        throw $error;
    }
}
function readPassword(): string {
    $tty=@fopen('/dev/tty','r+'); if ($tty===false) failTest('Open this script from an interactive local terminal.');
    $stateLines=[]; exec('stty -g < /dev/tty 2>/dev/null',$stateLines,$stateCode);
    $state=trim(implode("\n",$stateLines));
    if ($stateCode!==0 || $state==='') { fclose($tty); failTest('Could not securely configure terminal password input.'); }
    $modeLines=[]; exec('stty -echo < /dev/tty 2>/dev/null',$modeLines,$modeCode);
    if ($modeCode!==0) { exec('stty '.escapeshellarg($state).' < /dev/tty 2>/dev/null'); fclose($tty); failTest('Could not disable terminal echo for password input.'); }
    $restored=false;
    $restore=static function () use ($state,&$restored): void { if (!$restored) { exec('stty '.escapeshellarg($state).' < /dev/tty 2>/dev/null'); $restored=true; } };
    register_shutdown_function($restore);
    try { fwrite($tty,'Password for restricted local test account: '); $value=fgets($tty); }
    finally { $restore(); fwrite($tty,"\n"); fclose($tty); }
    if ($value===false || rtrim($value,"\r\n")==='') failTest('No password was entered.');
    return rtrim($value,"\r\n");
}

function runMariaDbRunner(): void {
    $pdo=null;
    try {
        $password=readPassword();
        $dsn='mysql:unix_socket='.EXPECTED_SOCKET.';dbname='.TARGET_DB.';charset=utf8mb4';
        try { $pdo=new PDO($dsn, 'ucsc_test', $password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_SILENT,PDO::ATTR_EMULATE_PREPARES=>false]); }
        catch(Throwable $ignored) { failTest('Restricted MariaDB authentication failed; connection details were withheld.'); }
        unset($password);
        assertEnvironment($pdo); echo "PASS authenticated disposable target and endpoint\n";
        assertMigratedSchema($pdo); echo "PASS migrated schema counts and foreign keys\n";
        $count=runRuntimeTests($pdo); echo "PASS synthetic repository/service runtime checks: $count\n";
        echo "No migration was run. Synthetic academic rows were rolled back.\n";
    } catch (Throwable $error) {
        if (is_string($password??null)) unset($password);
        if ($pdo instanceof PDO && $pdo->inTransaction()) { try { $pdo->rollBack(); } catch (Throwable $ignored) {} }
        $reason=$error instanceof PDOException?'Database operation failed; driver details withheld.':$error->getMessage();
        fwrite(STDERR,"STOP: ".$reason."\n"); exit(1);
    }
}

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) runMariaDbRunner();
