<?php
declare(strict_types=1);

require_once __DIR__.'/../includes/ucsc/TimetableSyncRepository.php';
require_once __DIR__.'/../includes/ucsc/TimetableSync.php';

if (!in_array('sqlite',PDO::getAvailableDrivers(),true)) { fwrite(STDERR,"SKIP: PDO SQLite unavailable.\n"); exit(77); }

$passed=0; $failed=0; $tests=[];
$tests['new mapping creates timetable-origin allocation and pending roster'] = static function (): void {
    $pdo=fixture(); $result=service($pdo)->synchronizeRequirement('10',1,'501','100','practical','occ-lab-a');
    same('synchronized',$result['status']); same([101],$result['pending_instructor_ids']); same(1,count($result['created_allocation_ids']));
    same(0,$result['allocations_deleted']); same(0,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_term_roster WHERE coverage='confirmed'")->fetchColumn());
    same('pending',$result['academic_coverage_status']); same(false,$result['academic_coverage_complete']);
    same('timetable',$pdo->query('SELECT origin FROM ucsc_activity_allocations')->fetchColumn());
    same(1,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_allocation_timetable_sources')->fetchColumn());
};
$tests['repeated synchronization is idempotent'] = static function (): void {
    $pdo=fixture(); $sync=service($pdo); $a=$sync->synchronizeRequirement('10',1,'501','100','practical','occ-lab-a'); $b=$sync->synchronizeRequirement('10',1,'501','100','practical','occ-lab-a');
    same(false,$a['idempotent']); same(true,$b['idempotent']); same(1,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_activity_allocations')->fetchColumn());
    same(1,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_allocation_timetable_sources')->fetchColumn());
};
$tests['multiple requirements share one occurrence and support relation'] = static function (): void {
    $pdo=fixture(); $sync=service($pdo); $sync->synchronizeRequirement('10',1,'501','100','practical','occ-shared');
    $r=$sync->synchronizeRequirement('10',1,'502','100','practical','occ-shared'); same(1,count($r['new_support_allocation_ids']));
    same(2,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_activity_allocations')->fetchColumn());
    same(3,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_allocation_timetable_sources')->fetchColumn());
};
$tests['duplicate slot rows for one instructor produce one allocation'] = static function (): void {
    $pdo=fixture(); $pdo->exec("INSERT INTO timetable_slots(id,instructor_id,requirement_id,academic_year,semester) VALUES (3,101,501,'2025/2026','Semester 1')"); service($pdo)->synchronizeRequirement('10',1,'501','100','tutorial','occ-tut');
    same(1,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_activity_allocations')->fetchColumn());
};
$tests['multiple instructors each receive separate full allocation identity'] = static function (): void {
    $pdo=fixture(); $pdo->exec("INSERT INTO timetable_slots(id,instructor_id,requirement_id,academic_year,semester) VALUES (8,102,501,'2025/2026','Semester 1')"); service($pdo)->synchronizeRequirement('10',1,'501','100','lecture','occ-lecture');
    same(2,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_activity_allocations')->fetchColumn());
    same(2,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_allocation_timetable_sources')->fetchColumn());
};
$tests['cross-term offering rejected before writes'] = static function (): void {
    $pdo=fixture(); fails(static fn()=>service($pdo)->synchronizeRequirement('10',1,'501','200','practical','occ-x'),DomainException::class);
    same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_timetable_links')->fetchColumn());
};
$tests['published revision rejected'] = static function (): void {
    $pdo=fixture(); fails(static fn()=>service($pdo)->synchronizeRequirement('30',1,'503','300','practical','occ-x'),DomainException::class);
    same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_timetable_links')->fetchColumn());
};
$tests['term revision must match explicitly selected ID'] = static function (): void {
    $pdo=fixture(); fails(static fn()=>service($pdo)->synchronizeRequirement('10',2,'501','100','practical','occ-x'),OutOfBoundsException::class);
    same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_timetable_links')->fetchColumn());
};
$tests['unsupported category or implicit occurrence rejected'] = static function (): void {
    $pdo=fixture(); fails(static fn()=>service($pdo)->synchronizeRequirement('10',1,'501','100','seminar','occ-x'),InvalidArgumentException::class);
    fails(static fn()=>service($pdo)->synchronizeRequirement('10',1,'501','100','practical',''),InvalidArgumentException::class);
    same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_timetable_links')->fetchColumn());
};
$tests['conflicting remap is rejected without replacing old link'] = static function (): void {
    $pdo=fixture(); $sync=service($pdo); $sync->synchronizeRequirement('10',1,'501','100','practical','occ-a');
    fails(static fn()=>$sync->synchronizeRequirement('10',1,'501','100','practical','occ-b'),DomainException::class);
    same('occ-a',$pdo->query('SELECT occurrence_key FROM ucsc_timetable_links')->fetchColumn());
};
$tests['manual allocation is preserved and reported'] = static function (): void {
    $pdo=fixture(); seedAllocation($pdo,101,'manual','occ-manual',0); $pdo->exec("UPDATE timetable_slots SET requirement_id=504 WHERE id=1"); $pdo->exec('UPDATE timetable_slots SET requirement_id=503 WHERE id=5');
    $r=service($pdo)->synchronizeRequirement('10',1,'504','100','practical','occ-manual'); same('review_required',$r['status']);
    same('existing_manual',$r['review_items'][0]['reason']); same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_allocation_timetable_sources')->fetchColumn());
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_activity_allocations WHERE origin='manual'")->fetchColumn());
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_timetable_mapping_history WHERE action='review_required'")->fetchColumn());
};
$tests['imported allocation is preserved and reported'] = static function (): void {
    $pdo=fixture(); seedAllocation($pdo,101,'imported','occ-import',0); $pdo->exec('UPDATE timetable_slots SET requirement_id=504 WHERE id=1'); $pdo->exec('UPDATE timetable_slots SET requirement_id=503 WHERE id=5');
    $r=service($pdo)->synchronizeRequirement('10',1,'504','100','practical','occ-import'); same('existing_imported',$r['review_items'][0]['reason']);
    same('imported',$pdo->query('SELECT origin FROM ucsc_activity_allocations')->fetchColumn());
};
$tests['legacy unknown allocation is preserved and reported'] = static function (): void {
    $pdo=fixture(); seedAllocation($pdo,101,'legacy_unknown','occ-legacy',0); $pdo->exec('UPDATE timetable_slots SET requirement_id=504 WHERE id=1'); $pdo->exec('UPDATE timetable_slots SET requirement_id=503 WHERE id=5');
    $r=service($pdo)->synchronizeRequirement('10',1,'504','100','practical','occ-legacy'); same('existing_legacy_unknown',$r['review_items'][0]['reason']);
    same('legacy_unknown',$pdo->query('SELECT origin FROM ucsc_activity_allocations')->fetchColumn());
};
$tests['manual retained timetable allocation is preserved and reported'] = static function (): void {
    $pdo=fixture(); seedAllocation($pdo,101,'timetable','occ-retained',1); $pdo->exec('UPDATE timetable_slots SET requirement_id=504 WHERE id=1'); $pdo->exec('UPDATE timetable_slots SET requirement_id=503 WHERE id=5');
    $r=service($pdo)->synchronizeRequirement('10',1,'504','100','practical','occ-retained'); same('manual_retained',$r['review_items'][0]['reason']);
    same(1,(int)$pdo->query('SELECT manual_retained FROM ucsc_activity_allocations')->fetchColumn());
};
$tests['same-term allocation origin source and audit are recorded'] = static function (): void {
    $pdo=fixture(); service($pdo)->synchronizeRequirement('10',1,'501','100','lecture','occ-audit');
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_workload_events WHERE action='sync_completed'")->fetchColumn());
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_timetable_mapping_history WHERE action='mapped'")->fetchColumn());
    same('900',(string)$pdo->query('SELECT linked_by FROM ucsc_timetable_links')->fetchColumn());
};
$tests['pending instructor remains pending until explicit authorized confirmation'] = static function (): void {
    $pdo=fixture(); $sync=service($pdo); $sync->synchronizeRequirement('10',1,'501','100','lecture','occ-roster');
    same('pending',$pdo->query('SELECT coverage FROM ucsc_term_roster')->fetchColumn());
    same('confirmed',$sync->confirmRosterMember('10',1,101)['status']);
    same('confirmed',$pdo->query('SELECT coverage FROM ucsc_term_roster')->fetchColumn());
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_workload_events WHERE action='roster_confirmed'")->fetchColumn());
};
$tests['unauthorized mapping and roster confirmation fail before writes'] = static function (): void {
    $pdo=fixture(); $sync=service($pdo,false); fails(static fn()=>$sync->synchronizeRequirement('10',1,'501','100','practical','occ-auth'),DomainException::class);
    fails(static fn()=>$sync->confirmRosterMember('10',1,101),DomainException::class);
    same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_timetable_links')->fetchColumn()); same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_term_roster')->fetchColumn());
};
$tests['sync execution has a distinct permission check'] = static function (): void {
    $pdo=fixture(); $sync=new UcscTimetableSync(new UcscTimetableSyncRepository($pdo),static fn():int=>900,
        static fn(string $permission,int $actor):bool=>$permission!=='ucsc.sync.execute');
    fails(static fn()=>$sync->synchronizeRequirement('10',1,'501','100','practical','occ-sync-auth'),DomainException::class);
    same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_timetable_links')->fetchColumn());
};
$tests['draft mapping persistence is idempotent and does not allocate or publish'] = static function (): void {
    $pdo=fixture(); $sync=service($pdo);
    same('saved',$sync->saveDraftMapping('10',1,'501','100','lecture','occ-draft')['status']);
    same('already_saved',$sync->saveDraftMapping('10',1,'501','100','lecture','occ-draft')['status']);
    same(1,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_timetable_links')->fetchColumn());
    same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_activity_allocations')->fetchColumn());
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_timetable_mapping_history WHERE action='mapped'")->fetchColumn());
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_workload_events WHERE action='mapping_saved'")->fetchColumn());
    same('draft',$pdo->query("SELECT status FROM ucsc_workload_terms WHERE id='10'")->fetchColumn());
};
$tests['draft mapping rejects conflicting duplicate and published revision'] = static function (): void {
    $pdo=fixture(); $sync=service($pdo); $sync->saveDraftMapping('10',1,'501','100','lecture','occ-original');
    fails(static fn()=>$sync->saveDraftMapping('10',1,'501','100','lecture','occ-replacement'),DomainException::class);
    fails(static fn()=>$sync->saveDraftMapping('30',1,'503','300','lecture','occ-published'),DomainException::class);
    same('occ-original',$pdo->query("SELECT occurrence_key FROM ucsc_timetable_links WHERE requirement_id=501")->fetchColumn());
    same(1,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_timetable_links')->fetchColumn());
};
$tests['draft mapping enforces separate mapping authorization'] = static function (): void {
    $pdo=fixture();
    $sync=new UcscTimetableSync(new UcscTimetableSyncRepository($pdo),static fn():int=>900,
        static fn(string $permission,int $actor):bool=>$permission==='ucsc.mapping.write');
    same('saved',$sync->saveDraftMapping('10',1,'501','100','tutorial','occ-authorized')['status']);
    fails(static fn()=>$sync->synchronizeRequirement('10',1,'501','100','tutorial','occ-authorized'),DomainException::class);
    same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_activity_allocations')->fetchColumn());
};
$tests['reconciliation preview is read-only and reports pending coverage'] = static function (): void {
    $pdo=fixture(); $sync=service($pdo); $sync->saveDraftMapping('10',1,'501','100','lecture','occ-preview');
    $preview=$sync->previewRequirementSynchronization('10',1,'501','100','lecture','occ-preview');
    same([101],$preview['pending_instructor_ids']); same(1,count($preview['would_create_allocations']));
    same(0,$preview['allocation_deletion_count']); same('not_performed',$preview['publication']);
    same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_activity_allocations')->fetchColumn());
    same(1,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_timetable_links')->fetchColumn());
};
$tests['draft mapping can be edited before synchronization with history'] = static function (): void {
    $pdo=fixture(); $sync=service($pdo); $sync->saveDraftMapping('10',1,'501','100','lecture','occ-before');
    same('updated',$sync->updateDraftMapping('10',1,'501','100','tutorial','occ-after')['status']);
    same('occ-after',$pdo->query('SELECT occurrence_key FROM ucsc_timetable_links WHERE requirement_id=501')->fetchColumn());
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_timetable_mapping_history WHERE action='unmapped'")->fetchColumn());
    same(2,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_timetable_mapping_history WHERE action='mapped'")->fetchColumn());
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_workload_events WHERE action='mapping_updated'")->fetchColumn());
    same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_activity_allocations')->fetchColumn());
};
$tests['draft mapping edit is blocked after synchronization support exists'] = static function (): void {
    $pdo=fixture(); $sync=service($pdo); $sync->saveDraftMapping('10',1,'501','100','lecture','occ-kept');
    $sync->synchronizeRequirement('10',1,'501','100','lecture','occ-kept');
    fails(static fn()=>$sync->updateDraftMapping('10',1,'501','100','tutorial','occ-no-replace'),DomainException::class);
    same('occ-kept',$pdo->query('SELECT occurrence_key FROM ucsc_timetable_links WHERE requirement_id=501')->fetchColumn());
    same(1,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_activity_allocations')->fetchColumn());
};
$tests['late audit failure rolls back all earlier writes'] = static function (): void {
    $pdo=fixture(); $pdo->exec("CREATE TRIGGER fail_sync_audit BEFORE INSERT ON ucsc_workload_events WHEN NEW.action='sync_completed' BEGIN SELECT RAISE(ABORT,'synthetic failure'); END");
    fails(static fn()=>service($pdo)->synchronizeRequirement('10',1,'501','100','practical','occ-rollback'),RuntimeException::class);
    foreach (['ucsc_timetable_links','ucsc_term_roster','ucsc_activity_allocations','ucsc_allocation_timetable_sources','ucsc_timetable_mapping_history','ucsc_workload_events'] as $table) same(0,(int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn(),$table.' rollback');
};
$tests['caller-owned transaction remains caller-owned and rollbackable'] = static function (): void {
    $pdo=fixture(); $pdo->beginTransaction(); service($pdo)->synchronizeRequirement('10',1,'501','100','practical','occ-caller');
    same(true,$pdo->inTransaction()); $pdo->rollBack(); same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_timetable_links')->fetchColumn());
};
$tests['savepoint recovery failure rolls back the outer transaction'] = static function (): void {
    $pdo=new FailSavepointRecoveryPdo(); $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_SILENT); $pdo->exec('CREATE TABLE probe(value INTEGER)'); $pdo->beginTransaction();
    fails(static fn()=>(new UcscTimetableSyncRepository($pdo))->atomically(static function() use($pdo):void { $pdo->exec('INSERT INTO probe VALUES(1)'); throw new RuntimeException('synthetic callback failure'); }),RuntimeException::class);
    same(false,$pdo->inTransaction()); same(0,(int)$pdo->query('SELECT COUNT(*) FROM probe')->fetchColumn());
};
$tests['unlink preserves allocation while another source remains'] = static function (): void {
    $pdo=fixture(); $sync=service($pdo); $sync->synchronizeRequirement('10',1,'501','100','practical','occ-share'); $sync->synchronizeRequirement('10',1,'502','100','practical','occ-share');
    $first=$pdo->query("SELECT id FROM ucsc_activity_allocations WHERE instructor_id=101")->fetchColumn();
    $r=$sync->unlinkRequirement('10',1,'501','synthetic unlink'); same([],$r['review_allocation_ids']);
    same(1,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_allocation_timetable_sources WHERE allocation_id='.(int)$first)->fetchColumn());
    same(1,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_activity_allocations WHERE id='.(int)$first)->fetchColumn());
};
$tests['removed instructor support is released while allocation is preserved and coverage reopened'] = static function (): void {
    $pdo=fixture(); $sync=service($pdo); $sync->synchronizeRequirement('10',1,'501','100','practical','occ-remove');
    $sync->confirmRosterMember('10',1,101); $id=(string)$pdo->query('SELECT id FROM ucsc_activity_allocations')->fetchColumn();
    $pdo->exec('DELETE FROM timetable_slots WHERE requirement_id=501');
    $r=$sync->synchronizeRequirement('10',1,'501','100','practical','occ-remove');
    same(1,$r['released_support_count']); same('review_required',$r['status']);
    same(1,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_activity_allocations')->fetchColumn());
    same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_allocation_timetable_sources')->fetchColumn());
    same('pending',$pdo->query('SELECT coverage FROM ucsc_term_roster WHERE instructor_id=101')->fetchColumn());
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_workload_events WHERE action='roster_reopened'")->fetchColumn());
    same($id,$r['review_items'][0]['allocation_id']);
};
$tests['removed instructor support remains when another requirement still supports allocation'] = static function (): void {
    $pdo=fixture(); $sync=service($pdo); $sync->synchronizeRequirement('10',1,'501','100','practical','occ-shared');
    $sync->synchronizeRequirement('10',1,'502','100','practical','occ-shared');
    $pdo->exec('DELETE FROM timetable_slots WHERE requirement_id=501');
    $r=$sync->synchronizeRequirement('10',1,'501','100','practical','occ-shared');
    same(1,$r['released_support_count']);
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_allocation_timetable_sources s JOIN ucsc_activity_allocations a ON a.id=s.allocation_id WHERE a.instructor_id=101 AND s.requirement_id=502")->fetchColumn());
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_activity_allocations WHERE instructor_id=101")->fetchColumn());
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_term_roster WHERE instructor_id=101 AND coverage='pending'")->fetchColumn());
};
$tests['final unlink reopens stale confirmed workload coverage'] = static function (): void {
    $pdo=fixture(); $sync=service($pdo); $sync->synchronizeRequirement('10',1,'501','100','practical','occ-unlink-confirmed');
    $sync->confirmRosterMember('10',1,101);
    $result=$sync->unlinkRequirement('10',1,'501','synthetic unlink after confirmation');
    same([101],$result['pending_instructor_ids']);
    same('pending',$pdo->query('SELECT coverage FROM ucsc_term_roster WHERE instructor_id=101')->fetchColumn());
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_workload_events WHERE action='roster_reopened'")->fetchColumn());
};
$tests['period mismatch and ambiguous requirement labels reject synchronization and unlink'] = static function (): void {
    $pdo=fixture(); $pdo->exec("UPDATE timetable_requirements SET academic_year='2024/2025' WHERE id=501");
    $sync=service($pdo); fails(static fn()=>$sync->synchronizeRequirement('10',1,'501','100','practical','occ-period'),DomainException::class);
    same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_timetable_links')->fetchColumn());
    $pdo->exec("UPDATE timetable_requirements SET academic_year='2025/2026',semester='Other' WHERE id=501");
    fails(static fn()=>$sync->unlinkRequirement('10',1,'501','period review'),DomainException::class);
};
$tests['assigned slot period mismatch blocks synchronization before writes'] = static function (): void {
    $pdo=fixture(); $pdo->exec("UPDATE timetable_slots SET semester='Semester 2' WHERE id=1");
    fails(static fn()=>service($pdo)->synchronizeRequirement('10',1,'501','100','practical','occ-slot-period'),DomainException::class);
    same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_timetable_links')->fetchColumn());
    same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_term_roster')->fetchColumn());
};
$tests['last support release reports allocation but never deletes it'] = static function (): void {
    $pdo=fixture(); $sync=service($pdo); $sync->synchronizeRequirement('10',1,'501','100','practical','occ-last');
    $id=(string)$pdo->query('SELECT id FROM ucsc_activity_allocations')->fetchColumn(); $r=$sync->unlinkRequirement('10',1,'501','synthetic final unlink');
    same([$id],$r['review_allocation_ids']); same(0,$r['allocations_deleted']); same(1,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_activity_allocations')->fetchColumn());
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_timetable_mapping_history WHERE action='unmapped'")->fetchColumn());
    same($id,service($pdo)->getAllocationReviewItems('10',1)['items'][0]['allocation_id']);
};
$tests['duplicate source prevention is enforced by primary key'] = static function (): void {
    $pdo=fixture(); service($pdo)->synchronizeRequirement('10',1,'501','100','practical','occ-dup');
    same(false,$pdo->exec("INSERT INTO ucsc_allocation_timetable_sources SELECT allocation_id,requirement_id,linked_by,linked_at FROM ucsc_allocation_timetable_sources"),'duplicate support insert must fail under silent PDO');
    same(1,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_allocation_timetable_sources')->fetchColumn());
};
$tests['operational divergence audit is transactional and does not synchronize allocations'] = static function (): void {
    $pdo=fixture(); $repo=new UcscTimetableSyncRepository($pdo);
    $result=$repo->atomically(function () use ($pdo,$repo): bool {
        $pdo->exec("INSERT INTO ucsc_timetable_links(requirement_id,offering_id,category,occurrence_key,linked_by,linked_at) VALUES(501,'100','lecture','occ-a',900,CURRENT_TIMESTAMP)");
        return $repo->recordOperationalDivergence('501',900,'instructor_removed',['slot_id'=>8],['removed'=>true]);
    });
    same(true,$result,'linked requirement audit recorded');
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM ucsc_workload_events WHERE action='operational_divergence'")->fetchColumn(),'divergence event persisted');
    same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_activity_allocations')->fetchColumn(),'audit did not synchronize or alter allocations');
};
$tests['unmapped operational changes do not create academic events'] = static function (): void {
    $pdo=fixture(); $repo=new UcscTimetableSyncRepository($pdo);
    $result=$repo->atomically(fn()=>$repo->recordOperationalDivergence('501',900,'requirement_updated',[],['edited'=>true]));
    same(false,$result,'unmapped source is not logged into academic term');
    same(0,(int)$pdo->query('SELECT COUNT(*) FROM ucsc_workload_events')->fetchColumn(),'no event for unmapped source');
};

foreach ($tests as $name=>$test) {
    try { $test(); ++$passed; echo "PASS $name\n"; }
    catch (Throwable $error) { ++$failed; fwrite(STDERR,"FAIL $name: ".$error->getMessage()."\n"); }
}
echo "RESULT passed=$passed failed=$failed skipped=0\n";
exit($failed===0?0:1);

function service(PDO $pdo,bool $allow=true): UcscTimetableSync
{
    return new UcscTimetableSync(new UcscTimetableSyncRepository($pdo),static fn():int=>900,
        static fn(string $permission,int $actor):bool=>$allow && $actor===900 && in_array($permission,['ucsc.mapping.write','ucsc.sync.execute','ucsc.roster.confirm','ucsc.mapping.review'],true));
}
function fixture(): PDO
{
    $pdo=new PDO('sqlite::memory:'); $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_SILENT); $pdo->exec('PRAGMA foreign_keys=ON');
    $pdo->sqliteCreateFunction('JSON_VALID',static function (?string $json): int { if ($json===null) return 0; json_decode($json); return json_last_error()===JSON_ERROR_NONE?1:0; },1);
    $ddl=[
        'CREATE TABLE users(id INTEGER PRIMARY KEY)',
        'CREATE TABLE instructors(id INTEGER PRIMARY KEY)',
        'CREATE TABLE ucsc_workload_terms(id TEXT PRIMARY KEY,revision INTEGER,academic_year TEXT,semester INTEGER,status TEXT,formula_version TEXT)',
        'CREATE TABLE ucsc_course_offerings(id TEXT PRIMARY KEY,term_id TEXT NOT NULL,UNIQUE(term_id,id),FOREIGN KEY(term_id) REFERENCES ucsc_workload_terms(id))',
        'CREATE TABLE timetable_requirements(id INTEGER PRIMARY KEY,academic_year TEXT,semester TEXT)',
        'CREATE TABLE timetable_slots(id INTEGER PRIMARY KEY,instructor_id INTEGER NOT NULL,requirement_id INTEGER,academic_year TEXT,semester TEXT,FOREIGN KEY(instructor_id) REFERENCES instructors(id),FOREIGN KEY(requirement_id) REFERENCES timetable_requirements(id) ON DELETE CASCADE)',
        'CREATE TABLE ucsc_term_roster(term_id TEXT NOT NULL,instructor_id INTEGER NOT NULL,coverage TEXT NOT NULL,confirmed_by INTEGER,confirmed_at TEXT,PRIMARY KEY(term_id,instructor_id),FOREIGN KEY(term_id) REFERENCES ucsc_workload_terms(id),FOREIGN KEY(instructor_id) REFERENCES instructors(id),FOREIGN KEY(confirmed_by) REFERENCES users(id))',
        "CREATE TABLE ucsc_activity_allocations(id INTEGER PRIMARY KEY AUTOINCREMENT,term_id TEXT NOT NULL,offering_id TEXT NOT NULL,instructor_id INTEGER NOT NULL,category TEXT NOT NULL,occurrence_key TEXT NOT NULL,lecture_mode TEXT,lecture_fraction TEXT,lecture_literal_hours TEXT,manual_retained INTEGER NOT NULL DEFAULT 0,origin TEXT NOT NULL DEFAULT 'legacy_unknown',source_ref TEXT,UNIQUE(offering_id,category,occurrence_key,instructor_id),FOREIGN KEY(term_id) REFERENCES ucsc_workload_terms(id),FOREIGN KEY(offering_id) REFERENCES ucsc_course_offerings(id),FOREIGN KEY(term_id,instructor_id) REFERENCES ucsc_term_roster(term_id,instructor_id))",
        'CREATE TABLE ucsc_timetable_links(requirement_id INTEGER PRIMARY KEY,offering_id TEXT NOT NULL,category TEXT NOT NULL,occurrence_key TEXT NOT NULL,linked_by INTEGER,linked_at TEXT NOT NULL,FOREIGN KEY(requirement_id) REFERENCES timetable_requirements(id) ON DELETE CASCADE,FOREIGN KEY(offering_id) REFERENCES ucsc_course_offerings(id),FOREIGN KEY(linked_by) REFERENCES users(id))',
        'CREATE TABLE ucsc_allocation_timetable_sources(allocation_id INTEGER NOT NULL,requirement_id INTEGER NOT NULL,linked_by INTEGER,linked_at TEXT NOT NULL,PRIMARY KEY(allocation_id,requirement_id),FOREIGN KEY(allocation_id) REFERENCES ucsc_activity_allocations(id) ON DELETE RESTRICT,FOREIGN KEY(requirement_id) REFERENCES timetable_requirements(id) ON DELETE RESTRICT,FOREIGN KEY(linked_by) REFERENCES users(id))',
        'CREATE TABLE ucsc_timetable_mapping_history(id INTEGER PRIMARY KEY AUTOINCREMENT,term_id TEXT NOT NULL,requirement_id INTEGER NOT NULL,allocation_id INTEGER,action TEXT NOT NULL,before_values TEXT,after_values TEXT,reason TEXT,actor_user_id INTEGER,occurred_at TEXT NOT NULL,FOREIGN KEY(term_id) REFERENCES ucsc_workload_terms(id),FOREIGN KEY(actor_user_id) REFERENCES users(id))',
        'CREATE TABLE ucsc_workload_events(id INTEGER PRIMARY KEY AUTOINCREMENT,term_id TEXT NOT NULL,actor_user_id INTEGER,entity_type TEXT NOT NULL,entity_id INTEGER,action TEXT NOT NULL,reason TEXT,before_values TEXT,after_values TEXT NOT NULL,occurred_at TEXT NOT NULL,FOREIGN KEY(term_id) REFERENCES ucsc_workload_terms(id),FOREIGN KEY(actor_user_id) REFERENCES users(id))',
    ];
    foreach($ddl as $sql)$pdo->exec($sql);
    $pdo->exec("INSERT INTO users VALUES(900); INSERT INTO instructors VALUES(101),(102),(103),(104); INSERT INTO ucsc_workload_terms VALUES('10',1,'2025/2026',1,'draft','ucsc-v1'),('20',1,'2025/2026',2,'draft','ucsc-v1'),('30',1,'2025/2026',1,'published','ucsc-v1'); INSERT INTO ucsc_course_offerings VALUES('100','10'),('200','20'),('300','30'); INSERT INTO timetable_requirements VALUES(501,'2025/2026','Semester 1'),(502,'2025/2026','Semester 1'),(503,'2025/2026','Semester 1'),(504,'2025/2026','Semester 1'),(505,'2025/2026','Semester 1'),(506,'2025/2026','Semester 1')");
    $pdo->exec("INSERT INTO timetable_slots(id,instructor_id,requirement_id,academic_year,semester) VALUES(1,101,501,'2025/2026','Semester 1'),(2,101,502,'2025/2026','Semester 1'),(3,102,502,'2025/2026','Semester 1'),(4,103,503,'2025/2026','Semester 1'),(5,104,504,'2025/2026','Semester 1'),(6,104,505,'2025/2026','Semester 1'),(7,104,506,'2025/2026','Semester 1')");
    return $pdo;
}
function seedAllocation(PDO $pdo,int $instructor,string $origin,string $occurrence,int $retained): void
{
    $st=$pdo->prepare('INSERT INTO ucsc_term_roster(term_id,instructor_id,coverage) VALUES(\'10\',:instructor,\'pending\')'); $st->execute([':instructor'=>$instructor]);
    $st=$pdo->prepare('INSERT INTO ucsc_activity_allocations(term_id,offering_id,instructor_id,category,occurrence_key,manual_retained,origin) VALUES(\'10\',\'100\',:instructor,\'practical\',:occurrence,:retained,:origin)');
    $st->execute([':instructor'=>$instructor,':occurrence'=>$occurrence,':retained'=>$retained,':origin'=>$origin]);
}
function same(mixed $expected,mixed $actual,string $label='values'): void
{ if($expected!==$actual) throw new RuntimeException($label.' mismatch: '.var_export($expected,true).' !== '.var_export($actual,true)); }
function fails(callable $operation,string $class): void
{ try{$operation();}catch(Throwable $e){if($e instanceof $class)return;throw new RuntimeException('Expected '.$class.', got '.get_class($e));} throw new RuntimeException('Expected '.$class.'; no exception thrown.'); }

final class FailSavepointRecoveryPdo extends PDO
{
    public function __construct() { parent::__construct('sqlite::memory:'); }
    public function exec(string $statement): int|false
    {
        if (str_starts_with(strtoupper(ltrim($statement)),'ROLLBACK TO SAVEPOINT')) return false;
        return parent::exec($statement);
    }
}
