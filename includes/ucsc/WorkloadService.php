<?php
declare(strict_types=1);

require_once __DIR__ . '/WorkloadCalculator.php';
require_once __DIR__ . '/WorkloadRepository.php';

/** Read-only orchestration for one explicitly chosen academic term revision. */
final class UcscWorkloadService
{
    private UcscWorkloadRepository $repository;

    public function __construct(UcscWorkloadRepository $repository)
    {
        $this->repository=$repository;
    }

    public function getInstructorSemesterSummary(string $termId,int $revision,string $instructorId): array
    {
        $instructorId=self::id($instructorId,'instructor ID');
        $data=$this->calculate($termId,$revision);
        if (!array_key_exists($instructorId,$data['distribution']['instructors'])) return ['term'=>$data['term']]+self::unavailableInstructor($instructorId);
        return ['term'=>$data['term'],'instructor_id'=>$instructorId,'workload'=>$data['distribution']['instructors'][$instructorId]];
    }

    /** List only published term revisions with roster membership for this instructor. */
    public function listPublishedTermsForInstructor(string $instructorId): array
    {
        $instructorId=self::id($instructorId,'instructor ID');
        return $this->repository->withConsistentReadSnapshot(
            fn(): array=>$this->repository->listPublishedTermsForInstructor($instructorId)
        );
    }

    /** Published term choices for roles already authorized to view distribution. */
    public function listPublishedTerms(): array
    {
        return $this->repository->withConsistentReadSnapshot(
            fn(): array=>$this->repository->listPublishedTerms()
        );
    }

    /** Exact published revision summary; draft and superseded revisions are rejected. */
    public function getPublishedInstructorSemesterSummary(string $termId,int $revision,string $instructorId): array
    {
        $instructorId=self::id($instructorId,'instructor ID');
        return $this->repository->withConsistentReadSnapshot(function () use ($termId,$revision,$instructorId): array {
            $term=$this->repository->findTermRevision($termId,$revision);
            if ($term===null || $term['status']!=='published') {
                throw new OutOfBoundsException('The selected published term revision is unavailable.');
            }
            $data=$this->calculateWithinSnapshot($term['id'],$term['revision']);
            $workload=$data['distribution']['instructors'][$instructorId]??self::unavailableInstructor($instructorId)['workload'];
            return ['term'=>$data['term'],'instructor_id'=>$instructorId,'workload'=>$workload];
        });
    }

    /** Exact published-period selection; there is deliberately no "latest" lookup. */
    public function getPublishedSemesterDistribution(string $academicYear,int $semester,int $revision): ?array
    {
        return $this->repository->withConsistentReadSnapshot(function () use ($academicYear,$semester,$revision): ?array {
            $term=$this->repository->findPublishedTerm($academicYear,$semester,$revision);
            if ($term===null) return null;
            $data=$this->calculateWithinSnapshot($term['id'],$term['revision']);
            return ['term'=>$data['term'],'distribution'=>$data['distribution']];
        });
    }

    public function getSemesterDistribution(string $termId,int $revision): array
    {
        $data=$this->calculate($termId,$revision);
        return ['term'=>$data['term'],'distribution'=>$data['distribution']];
    }

    public function getCourseWorkloadSummary(string $termId,int $revision,string $offeringId): array
    {
        $offeringId=self::id($offeringId,'offering ID');
        $data=$this->calculate($termId,$revision);
        if (!array_key_exists($offeringId,$data['offerings'])) throw new OutOfBoundsException('Offering does not belong to the selected term revision.');
        return ['term'=>$data['term'],'offering'=>$data['offerings'][$offeringId],'workload'=>$data['distribution']['courses'][$offeringId]];
    }

    private function calculate(string $termId,int $revision): array
    {
        return $this->repository->withConsistentReadSnapshot(fn(): array=>$this->calculateWithinSnapshot($termId,$revision));
    }

    private function calculateWithinSnapshot(string $termId,int $revision): array
    {
        $term=$this->repository->findTermRevision($termId,$revision);
        if ($term===null) throw new OutOfBoundsException('The explicitly selected term revision does not exist.');
        $offerings=$this->repository->listCourseOfferings($termId,$revision);
        $allocations=$this->repository->listInstructorAllocations($termId,$revision);
        $roster=$this->repository->listTermRoster($termId,$revision);
        // Unsupported stored versions fail in the pure calculator; no fallback is used.
        $distribution=UcscWorkloadCalculator::summarize($offerings,$allocations,$roster,$term['formula_version']);
        $distribution['courses']=self::normalizeCourseCoverage($distribution['courses'],$offerings);
        return ['term'=>$term,'offerings'=>$offerings,'distribution'=>$distribution];
    }

    /** Apply the same conservative completeness contract to every course-returning API. */
    private static function normalizeCourseCoverage(array $calculatedCourses,array $offerings): array
    {
        $normalized=[];
        foreach ($offerings as $offeringId=>$offering) {
            $course=$calculatedCourses[$offeringId]??self::emptyCourse();
            $hasAllocations=$course['activity_count']>0;
            $course['coverage_status']=$hasAllocations?'unverified':'unavailable';
            $course['coverage_complete']=false;
            $course['workload_state']=!$hasAllocations?'coverage_unavailable':(!$course['calculation_complete']?'incomplete':'partial');
            $course['total_hours']=null;
            foreach ($course['hours'] as $category=>$hours) $course['hours'][$category]=null;
            $normalized[(string)$offeringId]=$course;
        }
        return $normalized;
    }

    private static function unavailableInstructor(string $instructorId): array
    {
        $cats=['lecture','practical','tutorial','assignment_marking','lecture_coordination','project_coordination'];
        $hours=$known=$counts=$complete=[];
        foreach ($cats as $category) { $hours[$category]=null;$known[$category]='0';$counts[$category]=0;$complete[$category]=null; }
        return ['instructor_id'=>$instructorId,'workload'=>[
            'hours'=>$hours,'known_hours_by_category'=>$known,'counts'=>$counts,'category_calculation_complete'=>$complete,
            'known_hours'=>'0','total_hours'=>null,'activity_count'=>0,'calculation_complete'=>null,
            'coverage_complete'=>false,'coverage_status'=>'unavailable','workload_state'=>'coverage_unavailable',
        ]];
    }
    private static function emptyCourse(): array
    {
        $cats=['lecture','practical','tutorial','assignment_marking','lecture_coordination','project_coordination'];
        $hours=$counts=$known=$complete=[];
        foreach ($cats as $category) { $hours[$category]='0';$counts[$category]=0;$known[$category]='0';$complete[$category]=true; }
        return ['hours'=>$hours,'known_hours_by_category'=>$known,'counts'=>$counts,'complete'=>$complete,
            'known_hours'=>'0','total_hours'=>null,'activity_count'=>0,'calculation_complete'=>true,
            'coverage_complete'=>false,'coverage_status'=>'unavailable','workload_state'=>'coverage_unavailable'];
    }
    private static function id(string $value,string $label): string
    {
        if (!preg_match('/^[1-9][0-9]*$/D',$value)) throw new InvalidArgumentException($label.' must be a positive decimal identifier.');
        return $value;
    }
}
