<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/ucsc/CoordinatorMappingDataSource.php';
require_once __DIR__.'/../includes/ucsc/CoordinatorMappingPreview.php';

$tests=[];
$tests['authorized coordinator can view a read-only mapping preview'] = static function (): void {
    $source=new FakeMappingSource(); $service=makeMappingService($source,true);
    $data=$service->load(3,mappingSelection());
    check($data['schema_readiness']['ready'] && $data['preview']['status']==='valid_read_only_preview','valid coordinator preview');
    check($data['persistence_enabled']===false && $data['synchronization_enabled']===false && $data['publication_enabled']===false,'all writes remain disabled');
};
$tests['unauthorized access and instructor role are rejected'] = static function (): void {
    fails(static fn()=>makeMappingService(new FakeMappingSource(),false)->load(3),DomainException::class);
    fails(static fn()=>makeMappingService(new FakeMappingSource(),true)->load(2),DomainException::class);
    fails(static fn()=>makeMappingService(new FakeMappingSource(),true)->load(null),DomainException::class);
};
$tests['invalid academic term is rejected'] = static function (): void {
    $selection=mappingSelection(); $selection['term_id']='999';
    fails(static fn()=>makeMappingService(new FakeMappingSource(),true)->load(3,$selection),DomainException::class);
};
$tests['invalid course offering is rejected'] = static function (): void {
    $selection=mappingSelection(); $selection['offering_id']='999';
    fails(static fn()=>makeMappingService(new FakeMappingSource(),true)->load(3,$selection),DomainException::class);
};
$tests['invalid occurrence key is rejected'] = static function (): void {
    $selection=mappingSelection(); $selection['occurrence_key']='Monday 09:00';
    fails(static fn()=>makeMappingService(new FakeMappingSource(),true)->load(3,$selection),DomainException::class);
};
$tests['duplicate requirement mapping is rejected without replacement'] = static function (): void {
    $source=new FakeMappingSource(); $source->mapping=['requirement_id'=>'71','offering_id'=>'41','category'=>'lecture','occurrence_key'=>'occ-01'];
    fails(static fn()=>makeMappingService($source,true)->load(3,mappingSelection()),DomainException::class);
    check($source->writeCalls===0,'no writes on duplicate mapping');
};
$tests['duplicate allocation identity is rejected'] = static function (): void {
    $source=new FakeMappingSource(); $source->allocationRows=[['id'=>'801','instructor_id'=>'51','origin'=>'manual','manual_retained'=>0]];
    fails(static fn()=>makeMappingService($source,true)->load(3,mappingSelection()),DomainException::class);
    check($source->writeCalls===0,'existing allocation is preserved');
};
$tests['unconfirmed roster member blocks preview'] = static function (): void {
    $source=new FakeMappingSource(); $source->instructors[0]['roster_coverage']='pending';
    fails(static fn()=>makeMappingService($source,true)->load(3,mappingSelection()),DomainException::class);
    check($source->writeCalls===0,'pending roster member is not confirmed or synchronized');
};
$tests['missing finalized or academic schema disables workspace'] = static function (): void {
    $source=new FakeMappingSource(); $source->ready=false; $source->readiness=['ready'=>false,'missing'=>['timetable_requirements.finalized is missing.']];
    $data=makeMappingService($source,true)->load(3,mappingSelection());
    check(!$data['schema_readiness']['ready'] && $data['persistence_enabled']===false && $data['synchronization_enabled']===false,'unready schema disables functionality');
    check($source->termReads===0 && $data['preview']===null,'schema gate stops before data preview');
};
$tests['page model has no synchronization or publication operation'] = static function (): void {
    $source=new FakeMappingSource(); $data=makeMappingService($source,true)->load(3,mappingSelection());
    check($data['preview']['message']==='Mapping inputs are consistent for review. Nothing was saved, synchronized, or published.','preview-only result');
    check($source->writeCalls===0 && $data['publication_enabled']===false,'no accidental write or publication');
};
$tests['mismatched requirement period is rejected'] = static function (): void {
    $source=new FakeMappingSource(); $source->requirements[0]['academic_year']='2024/2025';
    fails(static fn()=>makeMappingService($source,true)->load(3,mappingSelection()),DomainException::class);
};

function makeMappingService(FakeMappingSource $source,bool $authorized): UcscCoordinatorMappingPreview
{
    return new UcscCoordinatorMappingPreview($source,static fn(string $capability): bool=>$authorized && $capability==='ucsc_mapping_write',3);
}
function mappingSelection(): array
{
    return ['term_id'=>'31','revision'=>'2','offering_id'=>'41','requirement_id'=>'71','category'=>'lecture','occurrence_key'=>'occ-01'];
}
function check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
function fails(callable $fn,string $class): void { try {$fn();} catch(Throwable $e) { if ($e instanceof $class) return; throw $e; } throw new RuntimeException('Expected '.$class); }
final class FakeMappingSource implements UcscCoordinatorMappingDataSource
{
    public bool $ready=true;
    public array $readiness=['ready'=>true,'missing'=>[]];
    public int $termReads=0;
    public int $writeCalls=0;
    public ?array $mapping=null;
    public array $allocationRows=[];
    public array $instructors=[['instructor_id'=>'51','employee_id'=>'SYN-51','full_name'=>'Synthetic Instructor','roster_coverage'=>'confirmed','slot_academic_year'=>'2025/2026','slot_semester'=>'Semester 1']];
    public array $requirements=[['id'=>'71','subject'=>'Synthetic subject','academic_year'=>'2025/2026','semester'=>'Semester 1','finalized'=>1,'day_of_week'=>'Monday','start_time'=>'09:00','end_time'=>'10:00','location'=>'Synthetic room']];
    public function schemaReadiness(): array { return $this->readiness; }
    public function listDraftTerms(): array { $this->termReads++; return $this->ready?[['id'=>'31','academic_year'=>'2025/2026','semester'=>1,'revision'=>2,'formula_version'=>'ucsc-v1']]:[]; }
    public function listCourseOfferings(string $termId,int $revision): array { return [['id'=>'41','term_id'=>'31','offering_key'=>'OFFER-41','course_code'=>'TEST101','title'=>'Synthetic Course']]; }
    public function listTermRoster(string $termId): array { return [['instructor_id'=>'51','coverage'=>'confirmed','employee_id'=>'SYN-51','full_name'=>'Synthetic Instructor']]; }
    public function listRequirements(string $academicYear,int $semester): array { return $this->requirements; }
    public function listRequirementInstructors(string $termId,string $requirementId,string $academicYear,int $semester): array { return $this->instructors; }
    public function findRequirementMapping(string $requirementId): ?array { return $this->mapping; }
    public function findAllocationIdentities(string $offeringId,string $category,string $occurrenceKey,array $instructorIds): array { return $this->allocationRows; }
    public function listDraftMappings(string $termId,int $revision): array { return []; }
    public function listMappingHistory(string $termId,int $revision): array { return []; }
}

$passed=0;$failed=[];
foreach ($tests as $name=>$test) { try {$test();$passed++;} catch(Throwable $e) { $failed[]=['test'=>$name,'error'=>$e->getMessage()]; } }
echo 'Coordinator mapping tests: '.count($tests).'; Passed: '.$passed.'; Failed: '.count($failed).'; Skipped: 0'.PHP_EOL;
foreach ($failed as $failure) echo 'FAIL '.$failure['test'].': '.$failure['error'].PHP_EOL;
exit($failed?1:0);
