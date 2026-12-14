<?php
declare(strict_types=1);
require_once __DIR__.'/../scripts/ucsc_stage_a_mariadb_runner.php';

$tests=[];
$tests['accept exact restricted escaped database grant with INDEX']=static function():void {
    stageValidateGrantLines([
        'GRANT USAGE ON *.* TO `ucsc_test`@`localhost`',
        'GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, REFERENCES, INDEX, CREATE VIEW, SHOW VIEW ON `ucsc\\_workload\\_disposable\\_42`.* TO `ucsc_test`@`localhost`',
    ]);
};
$tests['reject wildcard database grant']=static function():void {
    stageReject(['GRANT USAGE ON *.* TO `ucsc_test`@`localhost`','GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, REFERENCES, INDEX, CREATE VIEW, SHOW VIEW ON `ucsc\\_workload\\_%`.* TO `ucsc_test`@`localhost`']);
};
$tests['reject extra global privilege']=static function():void {
    stageReject(['GRANT SELECT ON *.* TO `ucsc_test`@`localhost`','GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, REFERENCES, INDEX, CREATE VIEW, SHOW VIEW ON `ucsc\\_workload\\_disposable\\_42`.* TO `ucsc_test`@`localhost`']);
};
$tests['reject missing required INDEX privilege']=static function():void {
    stageReject(['GRANT USAGE ON *.* TO `ucsc_test`@`localhost`','GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, REFERENCES, CREATE VIEW, SHOW VIEW ON `ucsc\\_workload\\_disposable\\_42`.* TO `ucsc_test`@`localhost`']);
};
$tests['temporary client credentials file is mode 0600 and removed']=static function():void {
    $synthetic='offline\\synthetic"placeholder'; $path=stageClientConfig($synthetic);
    try {
        if((fileperms($path)&0777)!==0600) throw new RuntimeException('Temporary configuration mode is not 0600.');
        $contents=file_get_contents($path); $passwordLine=trim(explode("\n",$contents)[1]??'');
        if(!str_starts_with($passwordLine,'password="') || !str_ends_with($passwordLine,'"') || !str_contains($passwordLine,'offline')) throw new RuntimeException('Temporary password option is not correctly quoted.');
        $command=stageMariaDbCommand($path);
        if(($command[1]??'')!=='--defaults-file='.$path || in_array('--defaults-extra-file='.$path,$command,true)
            || !in_array('--protocol=SOCKET',$command,true) || !in_array('--socket='.STAGE_SOCKET,$command,true)
            || !in_array('--port='.STAGE_PORT,$command,true) || !in_array('--user=ucsc_test',$command,true)
            || !in_array('--database='.STAGE_DB,$command,true) || in_array($synthetic,$command,true)) throw new RuntimeException('MariaDB invocation differs from the verified isolated socket target.');
    } finally { stageCleanupConfig($path); }
    if(file_exists($path)) throw new RuntimeException('Temporary client configuration was not removed.');
};
$tests['migration files are disposable-target guarded and finalized remediation remains separate']=static function():void {
    $base=file_get_contents(__DIR__.'/../database/ucsc_workload_migration.sql');
    $sync=file_get_contents(__DIR__.'/../database/ucsc_timetable_sync_migration.sql');
    $legacy=file_get_contents(__DIR__.'/../database/timetable_requirements_finalized_disposable_migration.sql');
    if(!str_contains($base,"BINARY DATABASE() <> BINARY 'ucsc_workload_disposable_42'") || str_contains($base,"DATABASE() NOT IN ('smart_instructor_system', 'ucsc_workload_disposable_42')")) throw new RuntimeException('Base migration is not restricted to the disposable target.');
    if(!str_contains($sync,"BINARY DATABASE() <> 'ucsc_workload_disposable_42'") || str_contains($sync,"'smart_instructor_system', 'ucsc_workload_disposable_42'")) throw new RuntimeException('Sync migration target guard is not exact.');
    if(!str_contains($legacy,"BINARY DATABASE() <> 'ucsc_workload_disposable_42'") || !str_contains($legacy,'ADD COLUMN finalized')) throw new RuntimeException('Separate finalized migration guard/DDL is missing.');
};
$tests['local database bootstrap is excluded and template has no working-schema default']=static function():void {
    $ignore=file_get_contents(__DIR__.'/../.gitignore');
    $config=file_get_contents(__DIR__.'/../config/config.php');
    $template=file_get_contents(__DIR__.'/../config/db.example.php');
    if(!str_contains($ignore,'/config/db.php') || str_contains($config,"define('DB_NAME', 'smart_instructor_system')") || !str_contains($config,"getenv('DB_NAME')") || str_contains($template,'smart_instructor_system')) throw new RuntimeException('Local database configuration is tracked or defaults to the working schema.');
};
$tests['runner never addresses another schema and checks constraint enforcement']=static function():void {
    $runner=file_get_contents(__DIR__.'/../scripts/ucsc_stage_a_mariadb_runner.php');
    if(str_contains($runner,'smart_instructor_system') || !str_contains($runner,'check_constraint_checks') || !str_contains($runner,'check_constraint_checks') || !str_contains($runner,'ucsc_workload_disposable_42')) throw new RuntimeException('Runner target or enforcement safeguards are incomplete.');
};
$tests['manifest parser distinguishes missing different and unexpected rows']=static function():void {
    $text="preflight output\n__UCSC_MANIFEST_DIFF_BEGIN__\tNULL\tNULL\nDIFF\tcolumn\tt1\tc1\tint\tNULL\tmissing\nDIFF\tcolumn\tt1\tc2\tint\tbigint\tdifferent\nDIFF\tindex\tt1\ti1\tNULL\t1|id\tunexpected\n__UCSC_MANIFEST_DIFF_END__\tNULL\tNULL\n";
    $rows=stageManifestDiffRows($text);
    if(count($rows)!==3 || array_column($rows,6)!==['missing','different','unexpected']) throw new RuntimeException('Manifest difference classifications were not preserved.');
    stageRejectManifest("__UCSC_MANIFEST_DIFF_BEGIN__\nDIFF\tcolumn\tt1\tc1\tint\tNULL\tmissing\n__UCSC_MANIFEST_DIFF_END__\n");
};
$tests['SQL verifier emits each marker once and consumes expected CTE once']=static function():void {
    $sql=file_get_contents(__DIR__.'/../database/ucsc_workload_verify.sql');
    foreach(['__UCSC_MANIFEST_DIFF_BEGIN__','__UCSC_MANIFEST_DIFF_END__'] as $marker) if(substr_count($sql,$marker)!==1) throw new RuntimeException('Structural marker count is not exactly one.');
    if(substr_count($sql,'FROM expected')!==1 || !str_contains($sql,"'expected' AS manifest_side") || !str_contains($sql,"'actual' AS manifest_side")) throw new RuntimeException('Manifest is not combined and grouped through one expected CTE reference.');
};
$tests['MariaDB diagnostics retain only safe code state and line']=static function():void {
    $message=stageSafeMariaDbDiagnostic("ERROR 1146 (42S02) at line 226: Table 'private_db.expected' doesn't exist\nSQL: SELECT private_data\n");
    if($message!=='error 1146 SQLSTATE 42S02 at line 226.' || str_contains($message,'private_db') || str_contains($message,'private_data')) throw new RuntimeException('MariaDB diagnostic sanitizer retained sensitive SQL details.');
};
$passed=0;$failed=[];
foreach($tests as $name=>$test){try{$test();++$passed;}catch(Throwable $e){$failed[]=$name.': '.$e->getMessage();}}
echo 'Stage A runner tests: '.count($tests).'; Passed: '.$passed.'; Failed: '.count($failed).'; Skipped: 0'.PHP_EOL;
foreach($failed as $failure)fwrite(STDERR,'FAIL '.$failure.PHP_EOL);
exit($failed?1:0);
function stageReject(array $lines):void{try{stageValidateGrantLines($lines);}catch(RuntimeException){return;}throw new RuntimeException('Unexpected grants were accepted.');}
function stageRejectManifest(string $text):void{try{stageAssertNoManifestDiff($text);}catch(RuntimeException){return;}throw new RuntimeException('Manifest differences were incorrectly accepted.');}
