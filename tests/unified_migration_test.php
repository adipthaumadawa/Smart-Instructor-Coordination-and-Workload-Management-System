<?php
declare(strict_types=1);
require_once __DIR__.'/../scripts/unified_migration.php';

function rejectSchema(array $tables): void {
    try { schemaPlan($tables); }
    catch (RuntimeException $e) { return; }
    throw new RuntimeException('Unsafe schema accepted');
}

$current = contract();
ensure(count($current)===35 && !schemaPlan($current),'Repeat must be a no-op');
$base = array_filter($current,fn($t)=>!str_starts_with($t,'ucsc_'),ARRAY_FILTER_USE_KEY);
ensure(count(schemaPlan($base))===8,'Missing academic schema');
rejectSchema($base+['ucsc_workload_terms'=>$current['ucsc_workload_terms']]);
rejectSchema($base+['legacy_view'=>[]]);
foreach (['users'=>'PRIMARY KEY','ucsc_term_roster'=>'FOREIGN KEY',
          'ucsc_workload_terms'=>'UNIQUE KEY','ucsc_activity_allocations'=>'CHECK',
          'timetables'=>'CONSTRAINT'] as $table=>$token) {
    $bad=$current;
    $bad[$table]=array_filter($bad[$table],fn($line)=>!str_contains($line,$token));
    rejectSchema($bad);
}
$bad=$base;
$bad['timetable_requirements']=str_replace('tinyint(1)','int(11)',$bad['timetable_requirements']);
rejectSchema($bad);
foreach (['finalized','student_year'] as $field) {
    $legacy=$base;
    $legacy['timetable_requirements']=array_filter($legacy['timetable_requirements'],
        fn($line)=>!str_contains($line,"`$field`"));
    $changes=schemaPlan($legacy);
    ensure(count($changes)===9 && str_contains($changes['timetable_requirements'],"ADD COLUMN `$field`"),'Wrong timetable remediation');
}
$legacy=$base;
unset($legacy['password_resets'],$legacy['password_reset_requests'],$legacy['leave_task_reassignments'],$legacy['timetable_settings']);
foreach (['leave_records','replacement_requests'] as $t) {
    $legacy[$t]=str_replace(",'Cancelled'",'',$legacy[$t]);
}
ensure(count(schemaPlan($legacy))===14,'Legacy extensions missing');
echo "Unified schema planning checks passed\n";

function expectRefusal(callable $action): void {
    try { $action(); }
    catch (RuntimeException $e) { return; }
    throw new RuntimeException('Invalid input accepted');
}

foreach (['','mysql','sys','information_schema','performance_schema','phpmyadmin',
          'ucsc_workload_disposable_42','ucsc_other','team;dbname=mysql','team%','other.db',str_repeat('a',65)] as $name) {
    expectRefusal(fn()=>validateTarget($name));
}
validateTarget('my_team_2');
ensure(endpoint('4321','')===['4321',''],'Custom port rejected');
ensure(endpoint('4321','/tmp/example.sock')===['4321','/tmp/example.sock'],'Custom socket rejected');
foreach (['','0','65536','-2','3306;dbname=mysql','3306x'] as $port) {
    expectRefusal(fn()=>endpoint($port,''));
}
foreach (['mysql.sock','/tmp/x;host=other',"/tmp/test\n"] as $socket) {
    expectRefusal(fn()=>endpoint('4321',$socket));
}

$working=$base;
foreach (['timetable_requirements'=>['finalized'],'lecture_hall_bookings'=>['required_capacity','remarks']] as $table=>$columns) {
    $working[$table]=array_filter($working[$table],fn($line)=>!preg_match('/^  `('.implode('|',$columns).')` /',$line));
}
$changes=schemaPlan($working);
ensure(count($changes)===10,'Expected two changed operational tables and eight new tables');
ensure(!str_contains($changes['timetable_requirements'],'student_year'),'Existing student_year must be preserved');
foreach ($changes as $ddl) {
    ensure(preg_match('/^(?:ALTER|CREATE) TABLE /',$ddl)===1,'Only schema changes are permitted');
    ensure(!preg_match('/\b(?:DROP|TRUNCATE|REPLACE|INSERT INTO|DELETE FROM)\b/i',$ddl),'Destructive change or seed');
}
$installer=file_get_contents(__DIR__.'/../database/smart_instructor_system.sql');
ensure(!preg_match('/^\s*(?:DROP|USE |CREATE DATABASE|INSERT INTO `users`|SET FOREIGN_KEY_CHECKS)/im',$installer),
    'Installer must not replace a database, disable checks or share a login');
foreach (['coordinator','chief_coordinator'] as $role) {
    $source=file_get_contents(__DIR__."/../$role/lecture_hall_booking.php");
    ensure(!preg_match('/\b(?:lecture_halls|booked_by)\b/',$source),'Legacy booking identifiers remain');
    foreach (['lecture_rooms','booked_by_user_id','required_capacity','remarks',"IN ('Confirmed', 'Pending')"] as $fragment) {
        ensure(str_contains($source,$fragment),"Missing booking contract in $role");
    }
}
echo "Endpoint, target, booking and clean-install guards passed\n";
