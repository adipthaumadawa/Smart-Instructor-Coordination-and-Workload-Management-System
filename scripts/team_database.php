<?php
declare(strict_types=1);

require_once __DIR__.'/unified_migration.php';

// Local CLI only. The administrator provisions accounts and makes the backup.
// Each schema change uses an independently checked, single-schema account.
function restrictedSession(PDO $admin, string $db, bool $insert, callable $work): void {
    validateTarget($db);
    [, $socket]=localEndpoint();
    $host=$socket===''?'127.0.0.1':'localhost';
    $user='sic'.bin2hex(random_bytes(10));
    $account="'$user'@'$host'";
    $secret=bin2hex(random_bytes(32));
    $scope=str_replace('_','\\_',$db);
    $rights='SELECT, CREATE, ALTER, INDEX, TRIGGER'.($insert?', INSERT':'');
    $admin->exec("CREATE USER $account IDENTIFIED BY '$secret'");
    try {
        $admin->exec("GRANT $rights ON `$scope`.* TO $account");
        $p=connectLocal($db,$user,$secret);
        inspectAccount($p,$db);
        $work($p,$user,$secret);
    } finally {
        unset($p);
        // Only the random account successfully created by this invocation.
        $admin->exec("DROP USER $account");
    }
}

function freshDatabase(PDO $admin,string $prefix): string {
    ensure(in_array($prefix,['sicrestore','sicclean'],true),'Invalid new database type');
    $name=$prefix.bin2hex(random_bytes(6));
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    echo "New database $name\n";
    return $name;
}

// Pass a private, short-lived option file by descriptor. No passwords in argv,
// shell history, environment variables or the persistent backup directory.
function clientProcess(array $command,string $user,string $secret,array $streams): void {
    [$port,$socket]=localEndpoint();
    $args=$socket===''?['--protocol=TCP','--host=127.0.0.1',"--port=$port"]:['--protocol=SOCKET',"--socket=$socket"];
    $options=tmpfile();
    ensure($options!==false && is_dir('/dev/fd'),'Temporary descriptor unavailable');
    try {
        $quote=fn($value)=>strtr($value,["\\"=>"\\\\",'"'=>'\\"',"\n"=>'\\n',"\r"=>'\\r',"\t"=>'\\t']);
        $config="[client]\nuser=\"".$quote($user)."\"\npassword=\"".$quote($secret)."\"\n";
        ensure(fwrite($options,$config)===strlen($config) && rewind($options),'Cannot prepare client options');
        $program=array_shift($command);
        $process=proc_open([$program,'--defaults-file=/dev/fd/3',...$args,...$command],
            $streams+[2=>['file','/dev/null','w'],3=>$options],$pipes);
        ensure(is_resource($process) && proc_close($process)===0,"$program failed. Check client version, permissions and endpoint");
    } finally {
        fclose($options);
    }
}

function backupDatabase(string $db,string $user,string $secret): string {
    ensure((bool)getenv('HOME'),'Set HOME to a private directory');
    $home=realpath((string)getenv('HOME'));
    $root=realpath(__DIR__.'/..');
    ensure($home && $home!=='/' && !str_starts_with($home.'/',$root.'/'),'Use a private home outside the project');
    $dir=$home.'/sic-backup-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(5));
    ensure(mkdir($dir,0700),'Cannot create backup directory');
    echo "Private backup directory $dir\n";
    $file=$dir.'/full.sql';
    clientProcess(['mariadb-dump','--single-transaction','--quick','--hex-blob','--triggers','--routines',
        '--events','--skip-add-drop-table','--skip-add-locks',$db],$user,$secret,
        [0=>['file','/dev/null','r'],1=>['file',$file.'.partial','x']]);
    $stream=fopen($file.'.partial','rb');
    $last='';
    while (($line=fgets($stream))!==false) {
        ensure(!preg_match('/^(?:USE |DROP |CREATE DATABASE )/i',$line),'Unexpected database-level SQL');
        if (trim($line)!=='') $last=$line;
    }
    fclose($stream);
    ensure(str_starts_with($last,'-- Dump completed') && rename($file.'.partial',$file),'Incomplete backup');
    $digest=hash_file('sha256',$file);
    ensure($digest!==false && file_put_contents($dir.'/SHA256SUMS',"$digest  full.sql\n")!==false,'Checksum failed');
    ensure(hash_file('sha256',$file)===$digest,'Backup changed');
    return $file;
}

function baseline(PDO $p): array {
    $changes=plan($p);
    verifyLinks($p);
    [$columns,$records]=snapshot($p);
    $ddl=[];
    foreach ($columns as $table=>$_) {
        $ddl[$table]=$p->query("SHOW CREATE TABLE `$table`")->fetchColumn(1);
    }
    return [$changes,$ddl,$records];
}

function teamDatabase(array $argv): void {
    [,$mode,$db,$user,$confirm]=array_pad($argv,5,'');
    ensure(in_array($mode,['check','backup','upgrade','install','first-admin'],true) && $user!=='',
        'Usage: php scripts/team_database.php first-admin|check|backup|upgrade DB ADMIN [upgrade-DB] or install new ADMIN');
    validateTarget($db);
    localEndpoint();
    $install=$mode==='install';
    if ($install) ensure($db==='new','Install takes the literal name new and always creates a fresh database');
    if ($mode==='upgrade') {
        ensure(!preg_match('/^sicrestore[a-f0-9]{12}$/D',$db),'Restore target cannot be a working database');
        ensure($confirm==="upgrade-$db",'Type upgrade- followed by the exact database name');
    }
    $secret=secretPrompt('Local MariaDB administrator password');
    $admin=connectLocal($install?null:$db,$user,$secret);
    if ($install) {
        [$email,$password]=firstAdminInput();
        $fresh=freshDatabase($admin,'sicclean');
        restrictedSession($admin,$fresh,true,function($p) use ($fresh,$email,$password) {
            runMigration($p,$fresh,'install',"install-$fresh");
            createFirstAdmin($p,$email,$password);
            runMigration($p,$fresh,'check','');
        });
        return;
    }
    verifyWorkingInventory($admin,$db);
    ensure(!$admin->query('SHOW TRIGGERS')->fetch(),'Triggers require review');
    if ($mode==='first-admin') {
        ensure(!plan($admin),'Complete the schema before creating the first administrator');
        verifyLinks($admin);
        $seeds=['academic_streams'=>3,'departments'=>1,'lecture_rooms'=>6,'roles'=>7,
            'system_settings'=>15,'task_types'=>6,'timetable_settings'=>1];
        foreach (contract() as $table=>$expected) {
            $ddl=$admin->query("SHOW CREATE TABLE `$table`")->fetchColumn(1);
            ensure(definitions(explode("\n",$ddl))===definitions($expected),"Unexpected definition for $table");
            ensure((int)$admin->query("SELECT COUNT(*) FROM `$table`")->fetchColumn()===($seeds[$table]??0),
                "Expected a fresh installation. Check $table");
        }
        ensure($admin->query('SELECT role_name FROM roles WHERE id=1')->fetchColumn()==='System Administrator',
            'Unexpected administrator role');
        createFirstAdmin($admin,...firstAdminInput());
        echo "First administrator created in $db. Sign in with the supplied email.\n";
        return;
    }
    if ($mode==='backup') {
        backupDatabase($db,$user,$secret);
        return;
    }
    $before=baseline($admin);
    $pending=$before[0];
    echo "$db: ".count($before[1])." tables, ".count($pending)." pending.";
    echo ($pending?' '.implode(', ',array_keys($pending)):'').PHP_EOL;
    if (!$pending || $mode==='check') return;
    $file=backupDatabase($db,$user,$secret);
    $trial=freshDatabase($admin,'sicrestore');
    restrictedSession($admin,$trial,true,function($p,$trialUser,$trialSecret) use ($file,$trial,$before) {
        ensure(!$p->query('SHOW TABLES')->fetch(),'Restore target must be empty');
        clientProcess(['mariadb','--binary-mode','--batch',$trial],$trialUser,$trialSecret,
            [0=>['file',$file,'r'],1=>['file','/dev/null','w']]);
        ensure(baseline($p)===$before,'Restored schema, data or plan differs');
        runMigration($p,$trial,'trial',"trial-$trial");
        ensure(!plan($p),'Rehearsal incomplete');
    });
    echo "Restore and trial passed. Rechecking $db before applying changes.\n";
    restrictedSession($admin,$db,false,function($p) use ($admin,$db,$before) {
        ensure(baseline($p)===$before,'Source changed. Pause writers and start again');
        putenv("SIC_VERIFIED_RESTORE=backup-and-trial-verified-$db");
        try {
            runMigration($p,$db,'apply',"apply-$db",$admin);
        } finally {
            putenv('SIC_VERIFIED_RESTORE');
        }
        runMigration($p,$db,'check','');
    });
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    umask(0077);
    try {
        teamDatabase($argv);
    } catch (Throwable $e) {
        $reason=$e instanceof PDOException ? 'SQL error '.($e->errorInfo[1]??$e->getCode())
            : ($e instanceof RuntimeException?$e->getMessage():'Unexpected client error');
        fwrite(STDERR,"Stopped. $reason\n");
        exit(1);
    }
}
