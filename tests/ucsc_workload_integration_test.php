<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/ucsc/WorkloadCalculator.php';
require_once __DIR__.'/../includes/ucsc/WorkloadRepository.php';
require_once __DIR__.'/../includes/ucsc/WorkloadService.php';

if (!in_array('sqlite',PDO::getAvailableDrivers(),true)) { echo "Integration tests skipped: PDO SQLite unavailable.\n"; exit(77); }
$tests=[];
$tests['repository exact term and revision isolation'] = static function (): void {
    $repo=fixture(); $old=$repo->listCourseOfferings('100',1); $new=$repo->listCourseOfferings('101',2);
    check(array_map('strval',array_keys($old))===['1000'] && array_map('strval',array_keys($new))===['1001','1002'],'offering isolation');
    check(count($repo->listInstructorAllocations('100',1))===1 && count($repo->listInstructorAllocations('101',2))===1,'allocation isolation');
    check($repo->findTermRevision('100',2)===null,'mismatched explicit revision must not resolve');
};
$tests['published term exact revision only'] = static function (): void {
    $repo=fixture(); check($repo->findPublishedTerm('2025-2026',1,1)===null,'superseded revision is excluded');
    $term=$repo->findPublishedTerm('2025-2026',1,2); check($term!==null && $term['id']==='101','exact published revision selected');
    $svc=new UcscWorkloadService($repo);
    check($svc->getPublishedSemesterDistribution('2025-2026',1,1)===null,'service does not fall forward from a superseded revision');
    check($svc->getPublishedSemesterDistribution('2025-2026',1,2)['term']['id']==='101','service keeps explicit published revision');
};
$tests['aggregate published term choices retain exact revision identifiers'] = static function (): void {
    $terms=service()->listPublishedTerms();
    check(count($terms)===1 && $terms[0]['id']==='101' && $terms[0]['revision']===2 && $terms[0]['formula_version']==='ucsc-v1','aggregate view lists only published exact revisions');
};
$tests['instructor published term list is roster-scoped and excludes draft history'] = static function (): void {
    $pdo=makeFixture();
    $pdo->exec("INSERT INTO ucsc_workload_terms VALUES (200,'2026-2027',1,1,'draft','ucsc-v1',NULL,'manual',NULL,NULL)");
    $pdo->exec("INSERT INTO ucsc_term_roster VALUES (200,8,'pending')");
    $svc=new UcscWorkloadService(new UcscWorkloadRepository($pdo)); $terms=$svc->listPublishedTermsForInstructor('8');
    check(count($terms)===1 && $terms[0]['id']==='101' && $terms[0]['revision']===2,'only the exact published revision with this instructor roster membership is listed');
    check($svc->listPublishedTermsForInstructor('88')===[],'instructor with no roster membership gets no term options');
    expectFailure(static fn()=>$svc->getPublishedInstructorSemesterSummary('200',1,'8'),OutOfBoundsException::class);
};
$tests['published instructor summary preserves own partial and confirmed states'] = static function (): void {
    $svc=service(); $partial=$svc->getPublishedInstructorSemesterSummary('101',2,'8');
    check($partial['term']['status']==='published' && $partial['instructor_id']==='8' && $partial['workload']['known_hours']==='30' && $partial['workload']['total_hours']===null,'own published partial amount remains explicitly unconfirmed');
    $zero=$svc->getPublishedInstructorSemesterSummary('101',2,'7');
    check($zero['workload']['workload_state']==='confirmed_zero' && $zero['workload']['total_hours']==='0','confirmed published zero remains explicit');
    expectFailure(static fn()=>$svc->getPublishedInstructorSemesterSummary('100',1,'8'),OutOfBoundsException::class);
};
$tests['course coverage consistent in all public service methods'] = static function (): void {
    $svc=service(); $direct=$svc->getCourseWorkloadSummary('101',2,'1001')['workload'];
    $distribution=$svc->getSemesterDistribution('101',2)['distribution'];
    $published=$svc->getPublishedSemesterDistribution('2025-2026',1,2);
    $fromDistribution=$distribution['courses']['1001']; $fromPublished=$published['distribution']['courses']['1001'];
    check($direct['coverage_status']==='unverified' && $direct['total_hours']===null && $direct['hours']['practical']===null && $direct['known_hours_by_category']['practical']==='30','single course contract');
    check($direct===$fromDistribution && $direct===$fromPublished,'all service routes normalize course coverage identically');
    $without=$distribution['courses']['1002'];
    check($without['coverage_status']==='unavailable' && $without['workload_state']==='coverage_unavailable' && $without['total_hours']===null && $without['hours']['practical']===null,'offering without allocation is explicitly unavailable');
};
$tests['numeric string student count normalized'] = static function (): void {
    $off=fixture()->listCourseOfferings('100',1); check($off['1000']['student_count']===230,'numeric string normalized to int');
};
$tests['database decimal strings zero and null preserved'] = static function (): void {
    $off=fixture()->listCourseOfferings('100',1); check($off['1000']['weekly_coursework_hours']==='1.000000' && $off['1000']['coursework_semester_override']==='0.000000' && $off['1000']['marking_semester_override']===null,'decimal scale and zero/null preserved');
};
$tests['invalid database student count rejected'] = static function (): void {
    $pdo=makeFixture(); $pdo->exec("UPDATE ucsc_course_offerings SET student_count='bad' WHERE id=1000");
    expectFailure(static fn()=>(new UcscWorkloadRepository($pdo))->listCourseOfferings('100',1),UnexpectedValueException::class);
};
$tests['confirmed instructor with no allocations is confirmed zero'] = static function (): void {
    $s=service()->getInstructorSemesterSummary('101',2,'7')['workload'];
    check($s['workload_state']==='confirmed_zero' && $s['total_hours']==='0' && $s['coverage_complete'],'confirmed zero');
};
$tests['pending instructor with no allocations is not zero'] = static function (): void {
    $s=service()->getInstructorSemesterSummary('101',2,'9')['workload'];
    check($s['workload_state']==='coverage_pending' && $s['total_hours']===null && $s['hours']['lecture']===null && $s['known_hours']==='0','pending coverage remains unknown');
};
$tests['pending instructor with allocation has known partial hours'] = static function (): void {
    $s=service()->getInstructorSemesterSummary('101',2,'8')['workload'];
    check($s['workload_state']==='partial' && $s['known_hours_by_category']['practical']==='30' && $s['hours']['practical']===null && $s['total_hours']===null,'known partial not promoted to confirmed');
};
$tests['instructor absent from roster is unavailable'] = static function (): void {
    $s=service()->getInstructorSemesterSummary('101',2,'88')['workload'];
    check($s['workload_state']==='coverage_unavailable' && $s['total_hours']===null && $s['calculation_complete']===null,'off-roster not zero');
};
$tests['empty roster makes semester coverage unavailable'] = static function (): void {
    $pdo=makeFixture(); $pdo->exec("INSERT INTO ucsc_workload_terms VALUES (200,'2025-2026',2,1,'draft','ucsc-v1',NULL,'manual',NULL,NULL)");
    $d=(new UcscWorkloadService(new UcscWorkloadRepository($pdo)))->getSemesterDistribution('200',1)['distribution']['semester_total'];
    check($d['workload_state']==='coverage_unavailable' && $d['total_hours']===null && !$d['coverage_complete'],'empty roster is unavailable');
};
$tests['course summary marks allocation coverage unverified'] = static function (): void {
    $s=service()->getCourseWorkloadSummary('101',2,'1001')['workload'];
    check($s['coverage_status']==='unverified' && $s['total_hours']===null && $s['known_hours']==='30','course allocation total is only known partial');
};
$tests['unresolved lecture with fraction is contradictory'] = static function (): void {
    expectFailure(static fn()=>UcscWorkloadCalculator::calculateAllocation([],['category'=>'lecture','lecture_mode'=>'unresolved','lecture_fraction'=>'0.5']),InvalidArgumentException::class);
};
$tests['unresolved lecture with literal is contradictory'] = static function (): void {
    expectFailure(static fn()=>UcscWorkloadCalculator::calculateAllocation([],['category'=>'lecture','lecture_mode'=>null,'lecture_literal_hours'=>'0']),InvalidArgumentException::class);
};
$tests['formula selected from stored term and invalid version rejected'] = static function (): void {
    $pdo=makeFixture(); $pdo->exec("INSERT INTO ucsc_workload_terms VALUES (300,'2026-2027',1,1,'draft','ucsc-v999',NULL,'manual',NULL,NULL)");
    expectFailure(static fn()=>(new UcscWorkloadService(new UcscWorkloadRepository($pdo)))->getSemesterDistribution('300',1),InvalidArgumentException::class);
};
$tests['repository roster and timetable link contracts'] = static function (): void {
    $repo=fixture(); check($repo->listTermRoster('101',2)===['7'=>'confirmed','8'=>'pending','9'=>'pending'],'roster mapping');
    $links=$repo->listTimetableActivityLinks('101',2); check(count($links)===1 && $links[0]['offering_id']==='1001' && $links[0]['requirement_id']==='500','term-scoped link mapping');
    check($repo->listTimetableActivityLinks('100',1)===[],'link does not leak to other revision');
    check(count($repo->listInstructorAllocations('101',2,8))===1,'optional instructor filter');
};
$tests['failed prepare under silent PDO is an exception'] = static function (): void {
    expectFailure(static fn()=>(new UcscWorkloadRepository(new FailingPdo('prepare')))->findTermRevision('100',1),RuntimeException::class);
};
$tests['failed parameter binding under silent PDO is an exception'] = static function (): void {
    expectFailure(static fn()=>(new UcscWorkloadRepository(new FailingPdo('bind')))->findTermRevision('100',1),RuntimeException::class);
};
$tests['failed execution under silent PDO is an exception'] = static function (): void {
    expectFailure(static fn()=>(new UcscWorkloadRepository(new FailingPdo('execute')))->findTermRevision('100',1),RuntimeException::class);
};
$tests['genuine empty result differs from query failure'] = static function (): void {
    check(fixture()->findTermRevision('999',1)===null,'genuine no-row result is null');
    expectFailure(static fn()=>(new UcscWorkloadRepository(new FailingPdo('prepare')))->findTermRevision('999',1),RuntimeException::class);
};
$tests['service owns and closes a consistent read transaction'] = static function (): void {
    $pdo=makeFixture(); $repo=new UcscWorkloadRepository($pdo);
    check(!$pdo->inTransaction(),'initially no transaction');
    $repo->withConsistentReadSnapshot(static function () use ($pdo): void { check($pdo->inTransaction(),'service snapshot transaction active'); });
    check(!$pdo->inTransaction(),'owned transaction committed');
};
$tests['caller-owned transaction is respected'] = static function (): void {
    $pdo=makeFixture(); $repo=new UcscWorkloadRepository($pdo); $repo->beginConsistentReadTransaction();
    $repo->withConsistentReadSnapshot(static function () use ($pdo): void { check($pdo->inTransaction(),'caller transaction remains active'); });
    check($pdo->inTransaction(),'repository did not commit caller transaction'); $pdo->rollBack();
};
$tests['owned transaction isolation failure stops before begin'] = static function (): void {
    $pdo=new FailingPdo('isolation','mysql'); $repo=new UcscWorkloadRepository($pdo); $called=false;
    expectFailure(static fn()=>$repo->withConsistentReadSnapshot(static function () use (&$called): void {$called=true;}),RuntimeException::class);
    check(!$pdo->began && !$called,'failed SET TRANSACTION must stop before BEGIN and calculation');
};
$tests['unknown caller MariaDB transaction is rejected without taking ownership'] = static function (): void {
    $pdo=new FailingPdo('none','mysql'); $repo=new UcscWorkloadRepository($pdo); $pdo->beginTransaction();
    expectFailure(static fn()=>$repo->withConsistentReadSnapshot(static fn()=>null),RuntimeException::class);
    check($pdo->inTransaction(),'unknown caller MariaDB transaction was altered'); $pdo->rollBack();
};
$tests['owned transaction cleans up after calculation failure'] = static function (): void {
    $pdo=makeFixture(); $repo=new UcscWorkloadRepository($pdo);
    expectFailure(static fn()=>$repo->withConsistentReadSnapshot(static function (): void { throw new InvalidArgumentException('synthetic failure'); }),InvalidArgumentException::class);
    check(!$pdo->inTransaction(),'service-owned transaction was not rolled back after failure');
};
$tests['caller transaction survives calculation failure'] = static function (): void {
    $pdo=makeFixture(); $repo=new UcscWorkloadRepository($pdo); $repo->beginConsistentReadTransaction();
    expectFailure(static fn()=>$repo->withConsistentReadSnapshot(static function (): void { throw new InvalidArgumentException('synthetic failure'); }),InvalidArgumentException::class);
    check($pdo->inTransaction(),'caller transaction ownership was not preserved after failure'); $pdo->rollBack();
};
$tests['caller transaction with weak isolation is rejected without taking ownership'] = static function (): void {
    $pdo=makeFixture(); $pdo->exec('PRAGMA read_uncommitted=1'); $repo=new UcscWorkloadRepository($pdo); $pdo->beginTransaction();
    expectFailure(static fn()=>$repo->withConsistentReadSnapshot(static fn()=>null),RuntimeException::class);
    check($pdo->inTransaction(),'weak-isolation caller transaction was left open'); $pdo->rollBack();
};
$tests['consistent snapshot survives concurrent published-state change'] = static function (): void {
    $path=tempnam(sys_get_temp_dir(),'ucsc-snapshot-');
    try {
        $a=new PDO('sqlite:'.$path); $a->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION); $a->exec('PRAGMA journal_mode=WAL');
        $a->exec('CREATE TABLE ucsc_workload_terms(id INTEGER,academic_year TEXT,semester INTEGER,revision INTEGER,status TEXT,formula_version TEXT,predecessor_id INTEGER,source_policy TEXT,created_at TEXT,published_at TEXT)');
        $a->exec("INSERT INTO ucsc_workload_terms VALUES (1,'2025-2026',1,1,'published','ucsc-v1',NULL,'manual',NULL,'2025-01-01')");
        $b=new PDO('sqlite:'.$path); $b->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION); $repo=new UcscWorkloadRepository($a);
        $repo->withConsistentReadSnapshot(static function () use ($repo,$b): void {
            $first=$repo->findPublishedTerm('2025-2026',1,1);
            $b->exec("UPDATE ucsc_workload_terms SET status='superseded' WHERE id=1");
            $second=$repo->findPublishedTerm('2025-2026',1,1);
            check($first!==null && $second!==null,'read snapshot retained selected publication');
        });
        check($repo->findPublishedTerm('2025-2026',1,1)===null,'new snapshot sees committed supersession');
    } finally { foreach ([$path,$path.'-wal',$path.'-shm'] as $file) if (is_file($file)) unlink($file); }
};
$tests['unknown term and course outside selected revision rejected'] = static function (): void {
    expectFailure(static fn()=>service()->getSemesterDistribution('100',2),OutOfBoundsException::class);
    expectFailure(static fn()=>service()->getCourseWorkloadSummary('101',2,'1000'),OutOfBoundsException::class);
};

function fixture(): UcscWorkloadRepository { return new UcscWorkloadRepository(makeFixture()); }
function service(): UcscWorkloadService { return new UcscWorkloadService(fixture()); }
function makeFixture(): PDO {
    $p=new PDO('sqlite::memory:'); $p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $p->exec('CREATE TABLE ucsc_workload_terms(id INTEGER,academic_year TEXT,semester INTEGER,revision INTEGER,status TEXT,formula_version TEXT,predecessor_id INTEGER,source_policy TEXT,created_at TEXT,published_at TEXT)');
    $p->exec('CREATE TABLE ucsc_course_offerings(id INTEGER,term_id INTEGER,offering_key TEXT,course_code TEXT,title TEXT,weekly_lecture_hours TEXT,weekly_coursework_hours TEXT,student_count TEXT,lecture_semester_override TEXT,coursework_semester_override TEXT,marking_semester_override TEXT,source_row INTEGER)');
    $p->exec('CREATE TABLE ucsc_activity_allocations(id INTEGER,term_id INTEGER,offering_id INTEGER,instructor_id INTEGER,category TEXT,occurrence_key TEXT,lecture_mode TEXT,lecture_fraction TEXT,lecture_literal_hours TEXT,manual_retained INTEGER,source_ref TEXT)');
    $p->exec('CREATE TABLE ucsc_term_roster(term_id INTEGER,instructor_id INTEGER,coverage TEXT)');
    $p->exec('CREATE TABLE ucsc_timetable_links(requirement_id INTEGER,offering_id INTEGER,category TEXT,occurrence_key TEXT,linked_by INTEGER,linked_at TEXT)');
    $p->exec("INSERT INTO ucsc_workload_terms VALUES (100,'2025-2026',1,1,'superseded','ucsc-v1',NULL,'manual',NULL,'2025-01-01'),(101,'2025-2026',1,2,'published','ucsc-v1',100,'manual',NULL,'2025-06-01')");
    $p->exec("INSERT INTO ucsc_course_offerings VALUES (1000,100,'A','C-A','Synthetic A','2.000000','1.000000','230',NULL,'0.000000',NULL,1),(1001,101,'B','C-B','Synthetic B','1.000000','2.000000',NULL,NULL,NULL,NULL,2),(1002,101,'C','C-C','Synthetic C',NULL,NULL,NULL,NULL,NULL,NULL,3)");
    $p->exec("INSERT INTO ucsc_activity_allocations VALUES (1,100,1000,8,'practical','lab-1',NULL,NULL,NULL,0,NULL),(2,101,1001,8,'practical','lab-2',NULL,NULL,NULL,0,NULL)");
    $p->exec("INSERT INTO ucsc_term_roster VALUES (100,8,'confirmed'),(101,7,'confirmed'),(101,8,'pending'),(101,9,'pending')");
    $p->exec("INSERT INTO ucsc_timetable_links VALUES (500,1001,'practical','lab-2',NULL,'2025-06-02')");
    return $p;
}
function check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
function expectFailure(callable $fn,string $class): void { try {$fn();} catch(Throwable $e) {if ($e instanceof $class) return; throw $e;} throw new RuntimeException('Expected '.$class); }
final class FailingPdo extends PDO {
    public bool $began=false;
    public function __construct(private string $phase,private string $driver='sqlite') {}
    public function getAttribute(int $attribute): mixed { return $attribute===PDO::ATTR_DRIVER_NAME?$this->driver:PDO::ERRMODE_SILENT; }
    public function inTransaction(): bool { return $this->began; }
    public function exec(string $statement): int|false { return $this->phase==='isolation'?false:0; }
    public function beginTransaction(): bool { $this->began=true; return true; }
    public function commit(): bool { $this->began=false; return true; }
    public function rollBack(): bool { $this->began=false; return true; }
    public function prepare(string $query,array $options=[]): PDOStatement|false { return $this->phase==='prepare'?false:new FailingStatement($this->phase); }
}
final class FailingStatement extends PDOStatement {
    public function __construct(private string $phase) {}
    public function bindValue(string|int $param,mixed $value,int $type=PDO::PARAM_STR): bool { return $this->phase!=='bind'; }
    public function execute(?array $params=null): bool { return $this->phase!=='execute'; }
}
$passed=0;$failed=[]; foreach($tests as $name=>$test){try{$test();$passed++;}catch(Throwable $e){$failed[]=['test'=>$name,'error'=>$e->getMessage()];}}
echo 'Integration tests: '.count($tests).'; Passed: '.$passed.'; Failed: '.count($failed).'; Skipped: 0'.PHP_EOL;
foreach($failed as $f) echo 'FAIL '.$f['test'].': '.$f['error'].PHP_EOL;
exit($failed?1:0);
