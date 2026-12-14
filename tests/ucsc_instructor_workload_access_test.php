<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/ucsc/InstructorWorkloadAccess.php';
require_once __DIR__.'/../includes/ucsc/WorkloadRoleAuthorization.php';

$tests=[];
$tests['instructor resolves to authenticated profile identity'] = static function (): void {
    check(UcscInstructorWorkloadAccess::resolveInstructorId(2,501,2)===501,'authenticated instructor profile is used');
};
$tests['request instructor ID cannot replace session identity'] = static function (): void {
    $_GET['instructor_id']='999';
    check(UcscInstructorWorkloadAccess::resolveInstructorId(2,501,2)===501,'query instructor_id is not an input to identity resolution');
    unset($_GET['instructor_id']);
};
$tests['unauthenticated or wrong-role workload access is rejected'] = static function (): void {
    fails(static fn()=>UcscInstructorWorkloadAccess::resolveInstructorId(null,null,2),DomainException::class);
    fails(static fn()=>UcscInstructorWorkloadAccess::resolveInstructorId(3,501,2),DomainException::class);
};
$tests['invalid or missing instructor identifiers are rejected'] = static function (): void {
    foreach ([null,0,-1] as $id) fails(static fn()=>UcscInstructorWorkloadAccess::resolveInstructorId(2,$id,2),DomainException::class);
};
$tests['term selection accepts only an exact listed published revision'] = static function (): void {
    $terms=[['id'=>'101','revision'=>2,'status'=>'published']];
    check(UcscInstructorWorkloadAccess::selectPublishedTerm($terms,'101@2')===$terms[0],'exact published term selected');
    check(UcscInstructorWorkloadAccess::selectPublishedTerm($terms,null)===null,'no implicit latest term selection');
    fails(static fn()=>UcscInstructorWorkloadAccess::selectPublishedTerm($terms,'100@1'),OutOfBoundsException::class);
    fails(static fn()=>UcscInstructorWorkloadAccess::selectPublishedTerm($terms,'101@2&instructor_id=999'),InvalidArgumentException::class);
};
$tests['approved capability mapping uses existing role identifiers'] = static function (): void {
    $policy=new UcscWorkloadRoleAuthorization(['instructor'=>2,'coordinator'=>3,'chief_coordinator'=>4,'director'=>7]);
    check($policy->allows('ucsc_view_own_workload',2),'instructor own workload capability');
    check($policy->allows('ucsc_mapping_write',3) && $policy->allows('ucsc_sync_execute',3),'coordinator mapping/sync capabilities');
    check($policy->allows('ucsc_mapping_review',4) && $policy->allows('ucsc_roster_confirm',4),'chief review/roster capabilities');
    check($policy->allows('ucsc_view_workload_distribution',7) && $policy->allows('ucsc_view_workload_distribution',4),'read-only distribution roles');
    check(!$policy->allows('ucsc_mapping_write',5) && !$policy->allows('ucsc_roster_confirm',3),'other roles receive no academic write capability');
};

function check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
function fails(callable $fn,string $class): void { try {$fn();} catch(Throwable $e) { if ($e instanceof $class) return; throw $e; } throw new RuntimeException('Expected '.$class); }
$passed=0;$failed=[];
foreach ($tests as $name=>$test) { try {$test();$passed++;} catch(Throwable $e) { $failed[]=['test'=>$name,'error'=>$e->getMessage()]; } }
echo 'Instructor workload access tests: '.count($tests).'; Passed: '.$passed.'; Failed: '.count($failed).'; Skipped: 0'.PHP_EOL;
foreach ($failed as $failure) echo 'FAIL '.$failure['test'].': '.$failure['error'].PHP_EOL;
exit($failed?1:0);
