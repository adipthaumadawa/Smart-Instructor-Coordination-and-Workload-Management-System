<?php
declare(strict_types=1);

require_once __DIR__.'/../includes/ucsc/TimetableSyncRepository.php';
require_once __DIR__.'/../includes/ucsc/TimetableSync.php';

const STAGE_DB='ucsc_workload_disposable_42';
const STAGE_ACCOUNT='ucsc_test@localhost';
const STAGE_SOCKET='/opt/lampp/var/mysql/mysql.sock';
const STAGE_PORT=3307;
const STAGE_CLIENT='/opt/lampp/bin/mysql';
const STAGE_VERSION='10.4.32-MariaDB';
const STAGE_BASE_TABLES=['ucsc_workload_terms','ucsc_course_offerings','ucsc_activity_allocations','ucsc_term_roster','ucsc_timetable_links','ucsc_workload_events'];
const STAGE_PRIVILEGES=['SELECT','INSERT','UPDATE','DELETE','CREATE','ALTER','DROP','REFERENCES','INDEX','CREATE VIEW','SHOW VIEW'];

function stageAssert(bool $ok,string $message): void { if(!$ok) throw new RuntimeException($message); }
function stageRows(PDO $pdo,string $sql,array $params=[]): array {
    $st=$pdo->prepare($sql); stageAssert($st instanceof PDOStatement,'Metadata statement preparation failed.');
    $pos=1;
    foreach($params as $k=>$v) {
        $key=is_int($k)?$pos++:$k;
        $type=match(true) { $v===null=>PDO::PARAM_NULL,is_int($v)=>PDO::PARAM_INT,default=>PDO::PARAM_STR };
        stageAssert($st->bindValue($key,$v,$type),'Metadata parameter binding failed.');
    }
    stageAssert($st->execute(),'Metadata query execution failed.');
    $rows=$st->fetchAll(PDO::FETCH_ASSOC); stageAssert(is_array($rows),'Metadata result retrieval failed.'); return $rows;
}
function stageScalar(PDO $pdo,string $sql,array $params=[]): mixed { $r=stageRows($pdo,$sql,$params); return $r?reset($r[0]):null; }
function stageValidateGrantLines(array $lines): void {
    $expectedDb='`'.str_replace('_','\\_',STAGE_DB).'`.*'; $seen=[];
    foreach($lines as $line) {
        if(!is_string($line)) throw new RuntimeException('Restricted grant verification failed.');
        if(preg_match('/\\bWITH\\s+GRANT\\s+OPTION\\b/i',$line) || !preg_match('/^GRANT (.+?) ON (.+?) TO `ucsc_test`@`localhost`(?: (.*))?$/D',$line,$m)) throw new RuntimeException('Restricted grant verification failed.');
        $priv=array_map(static fn($p)=>strtoupper(trim($p)),explode(',',$m[1])); $scope=$m[2]; $suffix=$m[3]??null;
        if($scope==='*.*') {
            $auth=$suffix===null || preg_match('/^IDENTIFIED (?:BY PASSWORD|VIA mysql_native_password USING) \'\\*[0-9A-Fa-f]{40}\'$/D',$suffix)===1;
            if($priv!==['USAGE'] || !$auth || isset($seen[$scope])) throw new RuntimeException('Unexpected global account grant.');
        } elseif($scope===$expectedDb) {
            sort($priv); $needed=STAGE_PRIVILEGES; sort($needed);
            if($suffix!==null || isset($seen[$scope]) || $priv!==$needed) throw new RuntimeException('Disposable database grant scope or privilege set differs.');
        } else throw new RuntimeException('Account has an unexpected database or role scope.');
        $seen[$scope]=true;
    }
    stageAssert(count($seen)===2 && isset($seen['*.*'],$seen[$expectedDb]),'Restricted account grants are incomplete.');
}
function stageGrantCheck(PDO $pdo): void {
    $rows=stageRows($pdo,'SHOW GRANTS FOR CURRENT_USER');
    stageValidateGrantLines(array_map(static fn($row)=>(string)reset($row),$rows));
}
function stageEnvironment(PDO $pdo): array {
    $row=stageRows($pdo,'SELECT CURRENT_USER() account,DATABASE() db,VERSION() version,@@port port,@@socket socket,@@SESSION.foreign_key_checks fk,@@SESSION.unique_checks uq,@@SESSION.check_constraint_checks ck')[0]??null;
    stageAssert(is_array($row),'Database identity query returned no row.');
    stageAssert($row['account']===STAGE_ACCOUNT,'Authenticated account is not the restricted test account.');
    stageAssert($row['db']===STAGE_DB,'Unexpected database selected; stopping before writes.');
    stageAssert(str_starts_with((string)$row['version'],STAGE_VERSION),'Unexpected database server version.');
    stageAssert((int)$row['port']===STAGE_PORT && $row['socket']===STAGE_SOCKET,'Unexpected MariaDB endpoint.');
    stageAssert((int)$row['fk']===1 && (int)$row['uq']===1 && (int)$row['ck']===1,'A database integrity enforcement setting is disabled.');
    stageGrantCheck($pdo);
    // Exact SHOW GRANTS scope is the non-invasive proof; do not query another schema.
    return ['account'=>STAGE_ACCOUNT,'database'=>STAGE_DB,'version'=>(string)$row['version'],'port'=>(int)$row['port'],'socket'=>STAGE_SOCKET,'enforcement'=>'enabled','other_database_access'=>'excluded_by_exact_grant_scope'];
}
function stageTableCounts(PDO $pdo): array {
    $names=stageRows($pdo,"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=:db AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME",[':db'=>STAGE_DB]); $out=[];
    foreach($names as $r) { $n=(string)$r['TABLE_NAME']; if(!preg_match('/^[a-z][a-z0-9_]*$/D',$n)) throw new RuntimeException('Unsafe table identifier in metadata.'); $out[$n]=(int)stageScalar($pdo,'SELECT COUNT(*) FROM `'.$n.'`'); }
    return $out;
}
function stageAssertFixtureEngines(PDO $pdo): void {
    $required=['roles','departments','academic_streams','users','instructors','timetable_requirements','timetable_slots',
        'ucsc_workload_terms','ucsc_course_offerings','ucsc_activity_allocations','ucsc_term_roster','ucsc_timetable_links',
        'ucsc_workload_events','ucsc_allocation_timetable_sources','ucsc_timetable_mapping_history'];
    $marks=implode(',',array_fill(0,count($required),'?'));
    $rows=stageRows($pdo,'SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_TYPE=\'BASE TABLE\' AND TABLE_NAME IN ('.$marks.')',array_merge([STAGE_DB],$required));
    $engines=[]; foreach($rows as $row) $engines[(string)$row['TABLE_NAME']]=strtoupper((string)$row['ENGINE']);
    foreach($required as $table) stageAssert(($engines[$table]??null)==='INNODB','Required synthetic fixture table is missing or not InnoDB: '.$table);
}
function stageSchema(PDO $pdo,bool $syncExpected): array {
    $tables=(int)stageScalar($pdo,"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=:db AND TABLE_TYPE='BASE TABLE'",[':db'=>STAGE_DB]);
    $fks=(int)stageScalar($pdo,'SELECT COUNT(DISTINCT TABLE_NAME,CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=:db AND REFERENCED_TABLE_NAME IS NOT NULL',[':db'=>STAGE_DB]);
    $acadTables=(int)stageScalar($pdo,"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=:db AND TABLE_TYPE='BASE TABLE' AND TABLE_NAME IN ('ucsc_workload_terms','ucsc_course_offerings','ucsc_activity_allocations','ucsc_term_roster','ucsc_timetable_links','ucsc_workload_events','ucsc_allocation_timetable_sources','ucsc_timetable_mapping_history')",[':db'=>STAGE_DB]);
    $academic=STAGE_BASE_TABLES;
    if($syncExpected) $academic=array_merge($academic,['ucsc_allocation_timetable_sources','ucsc_timetable_mapping_history']);
    $ph=implode(',',array_fill(0,count($academic),'?')); $args=array_merge([STAGE_DB],$academic);
    $columns=(int)stageScalar($pdo,'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME IN ('.$ph.')',$args);
    $indexes=(int)stageScalar($pdo,'SELECT COUNT(DISTINCT TABLE_NAME,INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME IN ('.$ph.')',$args);
    $academicFks=(int)stageScalar($pdo,'SELECT COUNT(DISTINCT TABLE_NAME,CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=? AND TABLE_NAME IN ('.$ph.') AND REFERENCED_TABLE_NAME IS NOT NULL',$args);
    $checks=(int)stageScalar($pdo,"SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=? AND TABLE_NAME IN ($ph) AND CONSTRAINT_TYPE='CHECK'",$args);
    $expected=$syncExpected?['tables'=>35,'fks'=>58,'academic_tables'=>8,'columns'=>74,'indexes'=>36,'academic_fks'=>19,'checks'=>16]:['tables'=>33,'fks'=>53,'academic_tables'=>6,'columns'=>59,'indexes'=>28,'academic_fks'=>14,'checks'=>12];
    $actual=['tables'=>$tables,'fks'=>$fks,'academic_tables'=>$acadTables,'columns'=>$columns,'indexes'=>$indexes,'academic_fks'=>$academicFks,'checks'=>$checks];
    stageAssert($actual===$expected,'Database structural counts do not match the verified '.($syncExpected?'synchronized':'base').' schema.');
    $views=(int)stageScalar($pdo,"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=:db AND TABLE_TYPE='VIEW' AND BINARY LEFT(TABLE_NAME,5)=BINARY 'ucsc_'",[':db'=>STAGE_DB]);
    stageAssert($views===0,'Unexpected UCSC view exists; inspect before any migration.');
    $origin=(int)stageScalar($pdo,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=:db AND TABLE_NAME='ucsc_activity_allocations' AND COLUMN_NAME='origin'",[':db'=>STAGE_DB]);
    $extension=(int)stageScalar($pdo,"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=:db AND TABLE_NAME IN ('ucsc_allocation_timetable_sources','ucsc_timetable_mapping_history')",[':db'=>STAGE_DB]);
    stageAssert($syncExpected ? ($origin===1 && $extension===2) : ($origin===0 && $extension===0),'Academic synchronization extension is partial or in an unexpected state.');
    $parents=(int)stageScalar($pdo,"SELECT COUNT(*) FROM information_schema.COLUMNS c WHERE c.TABLE_SCHEMA=:db AND c.TABLE_NAME IN ('instructors','users','timetable_requirements') AND c.COLUMN_NAME='id' AND c.DATA_TYPE='int' AND c.COLUMN_TYPE NOT LIKE '%unsigned%' AND c.IS_NULLABLE='NO' AND EXISTS (SELECT 1 FROM information_schema.STATISTICS s WHERE s.TABLE_SCHEMA=c.TABLE_SCHEMA AND s.TABLE_NAME=c.TABLE_NAME AND s.INDEX_NAME='PRIMARY' AND s.SEQ_IN_INDEX=1 AND s.COLUMN_NAME='id')",[':db'=>STAGE_DB]);
    stageAssert($parents===3,'Parent signed INT primary-key compatibility check failed.');
    $legacy=(int)stageScalar($pdo,"SELECT (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=:db1 AND TABLE_NAME='timetables' AND COLUMN_NAME='requirement_id' AND DATA_TYPE='int' AND IS_NULLABLE='YES') + (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=:db2 AND TABLE_NAME='timetable_requirements' AND COLUMN_NAME='student_year' AND DATA_TYPE='tinyint' AND IS_NULLABLE='YES') + (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=:db3 AND TABLE_NAME='leave_records' AND COLUMN_NAME='duration_type' AND DATA_TYPE='enum' AND IS_NULLABLE='NO') + (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=:db4 AND TABLE_NAME='leave_records' AND COLUMN_NAME='half_day_session' AND DATA_TYPE='enum' AND IS_NULLABLE='YES') + (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=:db5 AND TABLE_NAME='leave_task_reassignments' AND TABLE_TYPE='BASE TABLE')",[':db1'=>STAGE_DB,':db2'=>STAGE_DB,':db3'=>STAGE_DB,':db4'=>STAGE_DB,':db5'=>STAGE_DB]);
    stageAssert($legacy===5,'A previously verified legacy schema object is missing or incompatible.');
    return $actual;
}
function stageClientConfig(string $password): string {
    $dir=sys_get_temp_dir().'/ucsc-stage-a-'.bin2hex(random_bytes(8)); stageAssert(mkdir($dir,0700),'Unable to create private temporary directory.'); chmod($dir,0700);
    $path=$dir.'/client.cnf'; $contents="[client]\npassword=\"".str_replace(['\\','"'],['\\\\','\\"'],$password)."\"\n";
    $oldMask=umask(0077);
    try {
        stageAssert(file_put_contents($path,$contents,LOCK_EX)!==false,'Unable to create temporary client configuration.');
        stageAssert(chmod($path,0600) && (fileperms($path)&0777)===0600,'Temporary client configuration permissions are unsafe.');
        return $path;
    } catch(Throwable $e) { if(is_file($path)) @unlink($path); @rmdir($dir); throw $e; }
    finally { umask($oldMask); }
}
function stageRunSqlVerifier(string $config,string $file): string {
    $path=realpath(__DIR__.'/../database/'.$file); if($path===false) throw new RuntimeException('Read-only verification artifact is missing.');
    return stageRunClient($config,"SOURCE {$path};\n");
}
function stageMariaDbCommand(string $config): array {
    return [STAGE_CLIENT,'--defaults-file='.$config,'--protocol=SOCKET','--socket='.STAGE_SOCKET,
        '--port='.STAGE_PORT,'--user=ucsc_test','--batch','--skip-column-names',
        '--abort-source-on-error','--database='.STAGE_DB];
}
function stageRunClient(string $config,string $script): string {
    $p=proc_open(stageMariaDbCommand($config), [['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
    if(!is_resource($p)) throw new RuntimeException('Unable to start the XAMPP MariaDB client.');
    fwrite($pipes[0],$script); fclose($pipes[0]); $stdout=stream_get_contents($pipes[1]); fclose($pipes[1]); $stderr=stream_get_contents($pipes[2]); fclose($pipes[2]);
    $code=proc_close($p);
    if($code!==0) {
        $diagnostic=stageSafeMariaDbDiagnostic((string)$stderr);
        unset($stdout,$stderr);
        throw new RuntimeException('XAMPP MariaDB client failed: '.$diagnostic.' Statement text and result data omitted.');
    }
    unset($stderr); return (string)$stdout;
}
function stageSafeMariaDbDiagnostic(string $stderr): string {
    if(preg_match('/ERROR\s+(\d+)\s+\(([A-Z0-9]+)\)\s+at line\s+(\d+)/i',$stderr,$m)) return 'error '.$m[1].' SQLSTATE '.$m[2].' at line '.$m[3].'.';
    if(preg_match('/ERROR\s+(\d+)\s+\(([A-Z0-9]+)\)/i',$stderr,$m)) return 'error '.$m[1].' SQLSTATE '.$m[2].'.';
    return 'nonzero client exit; no server text retained.';
}
function stageAssertNoManifestDiff(string $output): void {
    $diffs=stageManifestDiffRows($output);
    stageAssert($diffs===[],'Academic schema manifest reported '.count($diffs).' missing, different, or unexpected objects.');
}
function stageManifestDiffRows(string $output): array {
    $marker='__UCSC_MANIFEST_DIFF_BEGIN__'; $endMarker='__UCSC_MANIFEST_DIFF_END__';
    $begins=0; $ends=0; $inside=false; $diffs=[];
    foreach(preg_split('/\r?\n/',$output) as $line) {
        $fields=explode("\t",trim($line)); $tag=$fields[0]??'';
        if($tag===$marker) { ++$begins; $inside=true; continue; }
        if($tag===$endMarker) { ++$ends; $inside=false; continue; }
        if($inside && $tag==='DIFF') $diffs[]=$fields;
    }
    stageAssert($begins===1 && $ends===1 && !$inside,'Read-only schema verifier markers are missing, duplicated, or out of order.');
    return $diffs;
}
function stageConfirm(string $migration): void {
    $tty=@fopen('/dev/tty','r+'); if(!$tty) throw new RuntimeException('Interactive migration confirmation requires a local terminal.');
    $phrase='APPLY '.$migration.' TO '.STAGE_DB; fwrite($tty,"Type exactly: {$phrase}\n> "); $answer=trim((string)fgets($tty)); fclose($tty);
    if(!hash_equals($phrase,$answer)) throw new RuntimeException('Migration confirmation did not match; no migration was executed.');
}
function stageApply(string $config,string $file,string $var): void {
    $path=realpath(__DIR__.'/../database/'.$file); if($path===false) throw new RuntimeException('Approved migration artifact is missing.');
    stageRunClient($config,"SET @{$var}='".STAGE_DB."';\nSOURCE {$path};\n");
}
function stageInsert(PDO $pdo,string $sql,array $values): void {
    $st=$pdo->prepare($sql); stageAssert($st instanceof PDOStatement,'Synthetic fixture statement preparation failed.');
    foreach($values as $k=>$v) { $type=match(true){$v===null=>PDO::PARAM_NULL,is_int($v)=>PDO::PARAM_INT,default=>PDO::PARAM_STR}; stageAssert($st->bindValue($k,$v,$type),'Synthetic fixture binding failed.'); }
    stageAssert($st->execute(),'Synthetic fixture insertion failed.');
}
function stageFixtureParents(PDO $pdo): void {
    $fakeHash=hash('sha256',random_bytes(32));
    stageInsert($pdo,"INSERT INTO roles(id,role_name) VALUES(91001,'Synthetic UCSC stage test')",[]);
    stageInsert($pdo,"INSERT INTO departments(id,name,code) VALUES(91001,'Synthetic department','STAGEA')",[]);
    stageInsert($pdo,"INSERT INTO academic_streams(id,name,code) VALUES(91001,'Synthetic stream','STAGEA')",[]);
    stageInsert($pdo,"INSERT INTO users(id,username,email,password,full_name,role_id) VALUES(91001,'stage_fixture_instructor',:email1,:pwd1,'Synthetic Instructor',91001),(91002,'stage_fixture_actor',:email2,:pwd2,'Synthetic Actor',91001)",[
        ':email1'=>'stage-instructor@example.invalid',':email2'=>'stage-actor@example.invalid',':pwd1'=>$fakeHash,':pwd2'=>$fakeHash]);
    stageInsert($pdo,"INSERT INTO instructors(id,user_id,employee_id,first_name,last_name,department_id,academic_stream_id) VALUES(91001,91001,'STAGEA-FIXTURE','Synthetic','Instructor',91001,91001)",[]);
    unset($fakeHash);
}
function stageTerm(PDO $pdo,string $year,int $semester,string $status='draft',?string $predecessor=null): string {
    $published=$status==='draft'?null:'2026-01-01 00:00:00.000000';
    stageInsert($pdo,'INSERT INTO ucsc_workload_terms(academic_year,semester,revision,status,formula_version,predecessor_id,source_policy,created_by,published_at,created_at) VALUES(:year,:semester,1,:status,\'ucsc-v1\',:pred,\'stage-a-synthetic\',91002,:published,UTC_TIMESTAMP(6))',[
        ':year'=>$year,':semester'=>$semester,':status'=>$status,':pred'=>$predecessor,':published'=>$published]); return (string)$pdo->lastInsertId();
}
function stageOffering(PDO $pdo,string $term,string $key): string {
    stageInsert($pdo,'INSERT INTO ucsc_course_offerings(term_id,offering_key,title) VALUES(:term,:key,\'Synthetic offering\')',[':term'=>$term,':key'=>$key]); return (string)$pdo->lastInsertId();
}
function stageRequirement(PDO $pdo,int $id,string $year,string $semester): void {
    stageInsert($pdo,"INSERT INTO timetable_requirements(id,day_of_week,start_time,end_time,subject,academic_stream_id,required_instructors,semester,academic_year,status,created_by) VALUES(:id,'Monday','09:00:00','10:00:00','Synthetic requirement',91001,1,:semester,:year,'Open',91002)",[':id'=>$id,':year'=>$year,':semester'=>$semester]);
}
function stageSlot(PDO $pdo,int $slot,int $requirement): void {
    stageInsert($pdo,"INSERT INTO timetable_slots(id,instructor_id,requirement_id,day_of_week,start_time,end_time,subject,semester,academic_year,assigned_by) VALUES(:id,91001,:req,'Monday','09:00:00','10:00:00','Synthetic requirement','Semester 1','2026/2027',91002)",[':id'=>$slot,':req'=>$requirement]);
}
function stageRuntimeTests(PDO $pdo): array {
    stageAssert(!$pdo->inTransaction(),'Unexpected transaction before fixture setup.');
    stageAssert($pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')!==false,'Unable to establish repeatable-read fixture isolation.');
    stageAssert($pdo->beginTransaction(),'Unable to begin rollback-only fixture transaction.');
    $results=[];
    try {
        stageFixtureParents($pdo); $year='2026/2027'; $term=stageTerm($pdo,$year,1); $offer=stageOffering($pdo,$term,'synthetic-stage-a');
        stageRequirement($pdo,91001,$year,'Semester 1'); stageRequirement($pdo,91002,$year,'Semester 1'); stageSlot($pdo,91001,91001); stageSlot($pdo,91002,91002);
        $repo=new UcscTimetableSyncRepository($pdo); $sync=new UcscTimetableSync($repo,static fn():int=>91002,static fn(string $p,int $a):bool=>$a===91002 && in_array($p,['ucsc.mapping.write','ucsc.sync.execute','ucsc.roster.confirm','ucsc.mapping.review'],true));
        $saved=$sync->saveDraftMapping($term,1,'91001',$offer,'practical','stage-a-occurrence');
        stageAssert($saved['status']==='saved' && (int)stageScalar($pdo,'SELECT COUNT(*) FROM ucsc_timetable_links')===1,'Draft mapping persistence failed.');
        stageAssert((int)stageScalar($pdo,'SELECT COUNT(*) FROM ucsc_activity_allocations')===0,'Saving a mapping created academic allocations before explicit synchronization.');
        stageAssert((int)stageScalar($pdo,"SELECT COUNT(*) FROM ucsc_timetable_mapping_history WHERE action='mapped'")===1,'Draft mapping audit history is missing.');
        stageAssert($sync->saveDraftMapping($term,1,'91001',$offer,'practical','stage-a-occurrence')['status']==='already_saved','Repeated mapping save was not idempotent.');
        try {$sync->saveDraftMapping($term,1,'91001',$offer,'practical','replacement-occurrence'); throw new RuntimeException('Conflicting mapping unexpectedly replaced existing mapping.');}
        catch(DomainException $expected) { if($expected->getMessage()==='Conflicting mapping unexpectedly replaced existing mapping.') throw $expected; }
        $results[]='draft_mapping_persistence_idempotency_and_audit';
        $a=$sync->synchronizeRequirement($term,1,'91001',$offer,'practical','stage-a-occurrence');
        stageAssert($a['status']==='synchronized' && count($a['created_allocation_ids'])===1 && $a['pending_instructor_ids']===[91001],'Initial synthetic synchronization failed.');
        $results[]='initial_synchronization';
        $b=$sync->synchronizeRequirement($term,1,'91001',$offer,'practical','stage-a-occurrence');
        stageAssert($b['idempotent']===true && (int)stageScalar($pdo,'SELECT COUNT(*) FROM ucsc_activity_allocations')===1,'Idempotency/duplicate prevention failed.');
        $results[]='idempotent_duplicate_prevention';
        $c=$sync->synchronizeRequirement($term,1,'91002',$offer,'practical','stage-a-occurrence');
        stageAssert((int)stageScalar($pdo,'SELECT COUNT(*) FROM ucsc_allocation_timetable_sources WHERE allocation_id=:id',[':id'=>$a['created_allocation_ids'][0]])===2,'Shared occurrence support failed.');
        $results[]='multiple_requirement_support';
        $sync->confirmRosterMember($term,1,91001); $pdo->exec('DELETE FROM timetable_slots WHERE id=91001');
        $d=$sync->synchronizeRequirement($term,1,'91001',$offer,'practical','stage-a-occurrence');
        stageAssert($d['released_support_count']===1 && (int)stageScalar($pdo,'SELECT COUNT(*) FROM ucsc_activity_allocations')===1,'Instructor removal did not preserve allocation/release support.');
        stageAssert((string)stageScalar($pdo,'SELECT coverage FROM ucsc_term_roster WHERE instructor_id=91001')==='confirmed','Coverage changed while another source still supported the allocation.');
        $results[]='removed_instructor_remaining_support';
        $pdo->exec('DELETE FROM timetable_slots WHERE id=91002');
        $e=$sync->synchronizeRequirement($term,1,'91002',$offer,'practical','stage-a-occurrence');
        stageAssert($e['released_support_count']===1 && $e['review_items']!==[] && (int)stageScalar($pdo,'SELECT COUNT(*) FROM ucsc_activity_allocations')===1,'Last source release did not preserve allocation for review.');
        stageAssert((string)stageScalar($pdo,'SELECT coverage FROM ucsc_term_roster WHERE instructor_id=91001')==='pending','Stale confirmed workload coverage was not reopened.');
        $results[]='last_source_release_reopens_coverage';
        stageAssert($pdo->inTransaction(),'Synchronization did not preserve the caller-owned transaction.');
        stageRequirement($pdo,91003,'2027/2028','Semester 1'); stageSlot($pdo,91003,91003);
        try {$sync->synchronizeRequirement($term,1,'91003',$offer,'practical','bad-period'); throw new RuntimeException('Cross-period requirement unexpectedly synchronized.');}
        catch(DomainException $expected) { if($expected->getMessage()==='Cross-period requirement unexpectedly synchronized.') throw $expected; }
        stageAssert((int)stageScalar($pdo,'SELECT COUNT(*) FROM ucsc_timetable_links WHERE requirement_id=91003')===0,'Period mismatch left a mapping behind.');
        $results[]='cross_period_rejection';
        $published=stageTerm($pdo,'2026/2027',2,'published'); $publishedOffer=stageOffering($pdo,$published,'synthetic-published');
        try {$sync->synchronizeRequirement($published,1,'91002',$publishedOffer,'practical','published-test'); throw new RuntimeException('Published term unexpectedly synchronized.');}
        catch(DomainException $expected) { if($expected->getMessage()==='Published term unexpectedly synchronized.') throw $expected; }
        try {$sync->saveDraftMapping($published,1,'91002',$publishedOffer,'practical','published-map'); throw new RuntimeException('Published term unexpectedly accepted mapping.');}
        catch(DomainException $expected) { if($expected->getMessage()==='Published term unexpectedly accepted mapping.') throw $expected; }
        $results[]='published_revision_rejection';
        $results[]='caller_owned_transaction_preserved';
    } finally {
        if($pdo->inTransaction()) $pdo->rollBack();
    }
    stageAssert(!$pdo->inTransaction(),'Synthetic fixture transaction remained open.');
    return $results;
}
function stagePromptPassword(): string {
    $tty=@fopen('/dev/tty','r+'); if(!$tty) throw new RuntimeException('An interactive local terminal is required for password entry.');
    fwrite($tty,'Restricted ucsc_test password: ');
    $state=trim((string)shell_exec('stty -g < /dev/tty 2>/dev/null')); if($state==='') { fclose($tty); throw new RuntimeException('Unable to securely control terminal echo.'); }
    $disabled=trim((string)shell_exec('stty -echo < /dev/tty 2>/dev/null; printf "%s" "$?"'));
    if($disabled!=='0') { fclose($tty); throw new RuntimeException('Unable to disable terminal echo for password entry.'); }
    try { $password=rtrim((string)fgets($tty),"\r\n"); }
    finally {
        $restored=trim((string)shell_exec('stty '.escapeshellarg($state).' < /dev/tty 2>/dev/null; printf "%s" "$?"'));
        if($restored!=='0') shell_exec('stty echo < /dev/tty 2>/dev/null');
        fwrite($tty,"\n"); fclose($tty);
        if($restored!=='0') throw new RuntimeException('Unable to restore terminal echo state.');
    }
    if($password==='') throw new RuntimeException('Empty password is not accepted.'); return $password;
}
function stageCleanupConfig(string $path): void { $dir=dirname($path); if(is_file($path)) @unlink($path); if(is_dir($dir)) @rmdir($dir); }
function main(array $argv): int {
    $allowed=['--preflight','--apply-sync-migration','--apply-finalized-remediation','--runtime-tests'];
    $opts=array_values(array_unique(array_slice($argv,1)));
    if(!$opts || array_diff($opts,$allowed) || !in_array('--preflight',$opts,true)) { fwrite(STDERR,"Usage: php scripts/ucsc_stage_a_mariadb_runner.php --preflight [--apply-sync-migration] [--apply-finalized-remediation] [--runtime-tests]\nMigrations require separate project-owner approval and exact interactive confirmation.\n"); return 2; }
    $sync=in_array('--apply-sync-migration',$opts,true); $finalized=in_array('--apply-finalized-remediation',$opts,true); $runtime=in_array('--runtime-tests',$opts,true);
    $password=null; $config=null; $phase='authentication'; $summary=['status'=>'failed','migrations'=>[],'tests'=>[]];
    try {
        $password=stagePromptPassword(); $dsn='mysql:host=localhost;dbname='.STAGE_DB.';port='.STAGE_PORT.';unix_socket='.STAGE_SOCKET.';charset=utf8mb4';
        $pdo=new PDO($dsn,'ucsc_test',$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
        $summary['environment']=stageEnvironment($pdo); $phase='baseline verification';
        $originPresent=(int)stageScalar($pdo,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=:db AND TABLE_NAME='ucsc_activity_allocations' AND COLUMN_NAME='origin'",[':db'=>STAGE_DB])===1;
        $syncTablesPresent=(int)stageScalar($pdo,"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=:db AND TABLE_NAME IN ('ucsc_allocation_timetable_sources','ucsc_timetable_mapping_history')",[':db'=>STAGE_DB])===2;
        $syncInstalled=$originPresent && $syncTablesPresent;
        if($originPresent!==$syncTablesPresent) throw new RuntimeException('Synchronization schema is partial; stop and inspect before any writes.');
        if($sync && $syncInstalled) throw new RuntimeException('Synchronization migration is already present; use verification/runtime-test mode without migration flags.');
        if($runtime && !$sync && !$syncInstalled) throw new RuntimeException('Runtime sync tests require the synchronization schema to be installed.');
        $base=stageSchema($pdo,$syncInstalled); $before=stageTableCounts($pdo);
        stageAssert(count($before)===($syncInstalled?35:33) && !array_filter($before,static fn($c)=>$c!==0),'Disposable schema baseline must be the verified empty base or synchronized schema.');
        if($runtime) stageAssertFixtureEngines($pdo);
        $summary['pre_migration_schema']=$base; $summary['baseline']='verified_empty_disposable_schema';
        $finalizedBefore=(int)stageScalar($pdo,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=:db AND TABLE_NAME='timetable_requirements' AND COLUMN_NAME='finalized'",[':db'=>STAGE_DB]);
        $summary['finalized_column_before']=$finalizedBefore===1?'present':'absent';
        if($finalizedBefore!==1) throw new RuntimeException('The separately approved finalized-column remediation is not present; stop before runtime writes.');
        $finalizedDefinition=(int)stageScalar($pdo,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=:db AND TABLE_NAME='timetable_requirements' AND COLUMN_NAME='finalized' AND COLUMN_TYPE='tinyint(1)' AND IS_NULLABLE='NO' AND COLUMN_DEFAULT='0'",[':db'=>STAGE_DB]);
        stageAssert($finalizedDefinition===1,'The finalized column does not match the verified disposable definition.');
        $config=stageClientConfig($password); unset($password); $password=null;
        $phase='read-only pre-migration verifier';
        if($syncInstalled) stageRunSqlVerifier($config,'ucsc_timetable_sync_verify.sql');
        else { $manifest=stageRunSqlVerifier($config,'ucsc_workload_verify.sql'); stageAssertNoManifestDiff($manifest); unset($manifest); }
        if($sync) stageConfirm('ucsc_timetable_sync_migration.sql');
        if($finalized && $finalizedBefore!==0) throw new RuntimeException('The separate finalized remediation is already present or unexpected; no migration was executed.');
        if($finalized) stageConfirm('timetable_requirements_finalized_disposable_migration.sql');
        if($sync) {
            $phase='UCSC synchronization migration'; stageApply($config,'ucsc_timetable_sync_migration.sql','ucsc_sync_expected_schema');
            $summary['migrations'][]='ucsc_timetable_sync_migration.sql';
        }
        if($finalized) {
            $phase='separate finalized remediation'; stageApply($config,'timetable_requirements_finalized_disposable_migration.sql','ucsc_finalized_expected_schema');
            $summary['migrations'][]='timetable_requirements_finalized_disposable_migration.sql';
        }
        $phase='post-migration schema verification';
        $syncAfter=$sync || $syncInstalled;
        if($syncAfter) stageRunSqlVerifier($config,'ucsc_timetable_sync_verify.sql');
        else { $manifest=stageRunSqlVerifier($config,'ucsc_workload_verify.sql'); stageAssertNoManifestDiff($manifest); unset($manifest); }
        if($syncAfter) $summary['post_migration_schema']=stageSchema($pdo,true); else $summary['post_migration_schema']=$base;
        if($finalized) {
            $finalizedAfter=(int)stageScalar($pdo,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=:db AND TABLE_NAME='timetable_requirements' AND COLUMN_NAME='finalized' AND COLUMN_TYPE='tinyint(1)' AND IS_NULLABLE='NO' AND COLUMN_DEFAULT='0'",[':db'=>STAGE_DB]);
            stageAssert($finalizedAfter===1,'Finalized remediation did not match the expected column definition.');
            $summary['finalized_column_after']='present_verified';
        }
        $afterMigration=stageTableCounts($pdo);
        foreach($before as $table=>$count) stageAssert(($afterMigration[$table]??null)===$count,'Operational row-count baseline changed.');
        $summary['operational_row_counts_preserved']=true;
        if($runtime) {
            $phase='synthetic runtime tests'; $summary['tests']=stageRuntimeTests($pdo);
            $afterTests=stageTableCounts($pdo); stageAssert($afterTests===$afterMigration,'Synthetic fixture cleanup did not restore exact table row counts.');
            $summary['fixture_cleanup']='exact_row_counts_restored';
        } else $summary['fixture_cleanup']='not_run';
        $summary['status']='passed'; $summary['phase']='completed';
        $summary['created_at_utc']=gmdate('Y-m-d H:i:s');
        $out=sys_get_temp_dir().'/ucsc-stage-a-results-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3)).'.json';
        file_put_contents($out,json_encode($summary,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),LOCK_EX); chmod($out,0600);
        fwrite(STDOUT,'PASS: Stage A checks completed. Sanitized results: '.$out.PHP_EOL); return 0;
    } catch(Throwable $e) {
        $summary['status']='stopped'; $summary['phase']=$phase; $summary['failure']='See local runner error; no credential, SQL parameters or business records were recorded.';
        $out=sys_get_temp_dir().'/ucsc-stage-a-results-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3)).'.json';
        @file_put_contents($out,json_encode($summary,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),LOCK_EX); @chmod($out,0600);
        fwrite(STDERR,'STOP during '. $phase .': '.preg_replace('/[\r\n]+/',' ',preg_replace('/(password|credential|instructor|student|email)\s*[:=]\s*[^ ]+/i','$1=[redacted]',$e->getMessage())).PHP_EOL);
        fwrite(STDERR,'Sanitized stop summary: '.$out.PHP_EOL);
        return 1;
    } finally {
        if($config!==null) stageCleanupConfig($config);
        if(is_string($password)) unset($password);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) exit(main($argv));
