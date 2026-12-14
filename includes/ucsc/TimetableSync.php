<?php
declare(strict_types=1);

require_once __DIR__ . '/TimetableSyncRepository.php';
require_once __DIR__ . '/WorkloadCalculator.php';

/**
 * Explicit, draft-only synchronization orchestration. This class is deliberately
 * not wired into HTTP routes; callers must inject actor and permission resolvers.
 */
final class UcscTimetableSync
{
    private UcscTimetableSyncRepository $repository;
    private Closure $actorProvider;
    private Closure $authorizer;
    private const CATEGORIES=['lecture','practical','tutorial','assignment_marking','lecture_coordination','project_coordination'];
    private const ORIGINS=['manual','imported','timetable','legacy_unknown'];

    /**
     * @param callable():int $actorProvider Returns authenticated session actor; no actor ID is accepted per operation.
     * @param callable(string,int):bool $authorizer Checks a narrow capability and actor; no role grants are provided here.
     */
    public function __construct(UcscTimetableSyncRepository $repository,callable $actorProvider,callable $authorizer)
    {
        $this->repository=$repository;
        $this->actorProvider=Closure::fromCallable($actorProvider);
        $this->authorizer=Closure::fromCallable($authorizer);
    }

    /**
     * Map one timetable requirement to an explicit offering/category/occurrence
     * and idempotently synchronize its distinct assigned instructors.
     * Occurrence keys are supplied explicitly; this service never derives them.
     */
    public function synchronizeRequirement(string $termId,int $revision,string $requirementId,string $offeringId,string $category,string $occurrenceKey): array
    {
        $termId=self::id($termId,'term ID'); self::revision($revision);
        $requirementId=self::signedId($requirementId,'requirement ID'); $offeringId=self::id($offeringId,'offering ID');
        self::category($category); self::occurrence($occurrenceKey);
        $actor=$this->authorizedActor('ucsc.mapping.write','ucsc.sync.execute');

        return $this->repository->atomically(function () use ($termId,$revision,$requirementId,$offeringId,$category,$occurrenceKey,$actor): array {
            $term=$this->repository->lockDraftTerm($termId,$revision);
            if ($term['formula_version']!==UcscWorkloadCalculator::FORMULA_VERSION) {
                throw new DomainException('The selected term uses an unsupported workload formula version.');
            }
            $this->repository->lockOffering($termId,$offeringId);
            $requirement=$this->repository->lockRequirement($requirementId);
            self::assertRequirementPeriod($term,$requirement);
            $requested=['offering_id'=>$offeringId,'category'=>$category,'occurrence_key'=>$occurrenceKey];
            $link=$this->repository->findLinkForUpdate($requirementId);
            $createdLink=false;
            if ($link===null) {
                $this->repository->createLink($requirementId,$offeringId,$category,$occurrenceKey,$actor);
                $createdLink=true;
            } elseif ($link['offering_id']!==$offeringId || $link['category']!==$category || $link['occurrence_key']!==$occurrenceKey) {
                throw new DomainException('The requirement already has a different academic mapping; explicit review and unlinking are required before remapping.');
            }

            $pending=[]; $confirmed=[]; $created=[]; $supported=[]; $review=[]; $releasedSupports=0;
            $assigned=$this->repository->lockRequirementInstructorIds($requirementId,$term['academic_year'],$term['semester']);
            $assignedSet=array_fill_keys($assigned,true);
            foreach ($assigned as $instructorId) {
                $coverage=$this->repository->ensurePendingRosterMember($termId,$instructorId);
                if ($coverage==='pending') $pending[]=$instructorId; else $confirmed[]=$instructorId;
                $allocation=$this->repository->findAllocationForUpdate($offeringId,$category,$occurrenceKey,$instructorId);
                if ($allocation===null) {
                    $allocationId=$this->repository->createTimetableAllocation($termId,$offeringId,$instructorId,$category,$occurrenceKey);
                    $this->repository->attachSource($allocationId,$requirementId,$actor);
                    $created[]=$allocationId;
                    $this->repository->appendHistory($termId,$requirementId,$allocationId,'support_added',null,
                        ['allocation_id'=>$allocationId,'instructor_id'=>$instructorId,'origin'=>'timetable','coverage'=>$coverage],null,$actor);
                    $this->repository->appendWorkloadEvent($termId,'academic_allocation',$allocationId,'timetable_support_added',
                        ['requirement_id'=>$requirementId,'offering_id'=>$offeringId,'category'=>$category,'occurrence_key'=>$occurrenceKey,'coverage'=>$coverage],$actor);
                    continue;
                }
                if (!in_array($allocation['origin'],self::ORIGINS,true)) {
                    $review[]=['instructor_id'=>$instructorId,'allocation_id'=>$allocation['id'],'reason'=>'unsupported_allocation_origin'];
                    continue;
                }
                if ($allocation['origin']!=='timetable' || $allocation['manual_retained']===1) {
                    $review[]=['instructor_id'=>$instructorId,'allocation_id'=>$allocation['id'],'reason'=>$allocation['manual_retained']===1?'manual_retained':'existing_'.$allocation['origin']];
                    continue;
                }
                if (!$this->repository->hasSource($allocation['id'],$requirementId)) {
                    $this->repository->attachSource($allocation['id'],$requirementId,$actor);
                    $supported[]=$allocation['id'];
                    $this->repository->appendHistory($termId,$requirementId,$allocation['id'],'support_added',null,
                        ['allocation_id'=>$allocation['id'],'instructor_id'=>$instructorId,'origin'=>'timetable','coverage'=>$coverage],null,$actor);
                    $this->repository->appendWorkloadEvent($termId,'academic_allocation',$allocation['id'],'timetable_support_added',
                        ['requirement_id'=>$requirementId,'offering_id'=>$offeringId,'category'=>$category,'occurrence_key'=>$occurrenceKey,'coverage'=>$coverage],$actor);
                }
            }

            // Release stale timetable support after instructor removal. The
            // academic allocation remains intact and becomes reviewable.
            foreach ($this->repository->listSourceAllocationsForRequirement($requirementId) as $source) {
                $instructorId=$source['instructor_id'];
                if (isset($assignedSet[$instructorId])) continue;
                if ($source['origin']!=='timetable') {
                    $review[]=['instructor_id'=>$instructorId,'allocation_id'=>$source['allocation_id'],'reason'=>'removed_instructor_uncertain_origin'];
                    continue;
                }
                $before=['allocation_id'=>$source['allocation_id'],'instructor_id'=>$instructorId,'origin'=>$source['origin'],
                    'manual_retained'=>$source['manual_retained'],'requirement_id'=>$requirementId];
                $this->repository->appendHistory($termId,$requirementId,$source['allocation_id'],'support_released',$before,
                    ['allocation_id'=>$source['allocation_id'],'reason'=>'instructor_removed_from_requirement'],
                    'Instructor is no longer assigned to the linked requirement. Allocation retained for review.',$actor);
                $this->repository->releaseSource($source['allocation_id'],$requirementId);
                ++$releasedSupports;
                $remaining=$this->repository->listSourceRequirementIds($source['allocation_id']);
                $this->repository->appendWorkloadEvent($termId,'academic_allocation',$source['allocation_id'],'support_released',
                    ['requirement_id'=>$requirementId,'remaining_support_count'=>count($remaining),'allocation_preserved'=>true],$actor,
                    'Instructor removed from linked timetable requirement.');
                if ($remaining===[]) {
                    $review[]=['instructor_id'=>$instructorId,'allocation_id'=>$source['allocation_id'],'reason'=>'removed_instructor_no_remaining_support'];
                    if ($this->repository->reopenRosterCoverage($termId,$instructorId)) {
                        $pending[]=$instructorId;
                        $this->repository->appendWorkloadEvent($termId,'term_roster',(string)$instructorId,'roster_reopened',
                            ['instructor_id'=>$instructorId,'coverage'=>'pending','reason'=>'unsupported_timetable_allocation_requires_review'],$actor,
                            'Academic workload coverage reopened after timetable assignment removal.');
                    }
                }
            }
            $pending=array_values(array_unique($pending));

            if ($createdLink) {
                $this->repository->appendHistory($termId,$requirementId,null,'mapped',null,$requested,null,$actor);
            }
            $reviewRequired=(bool)$review;
            $this->repository->appendHistory($termId,$requirementId,null,'synchronized',null,
                ['assigned_instructors'=>count($assigned),'created_allocations'=>count($created),'new_supports'=>count($supported),'released_supports'=>$releasedSupports,'pending_instructors'=>$pending,'review_required'=>$reviewRequired],null,$actor);
            $this->repository->appendWorkloadEvent($termId,'timetable_requirement',$requirementId,'sync_completed',
                ['offering_id'=>$offeringId,'category'=>$category,'occurrence_key'=>$occurrenceKey,'new_allocations'=>count($created),'pending_instructors'=>$pending,'review_required'=>$reviewRequired],$actor);
            if ($reviewRequired) {
                $this->repository->appendHistory($termId,$requirementId,null,'review_required',null,
                    ['mapping'=>$requested,'items'=>$review],null,$actor);
                $this->repository->appendWorkloadEvent($termId,'timetable_requirement',$requirementId,'review_required',
                    ['mapping'=>$requested,'items'=>$review],$actor);
            }

            return ['status'=>$reviewRequired?'review_required':'synchronized','idempotent'=>!$createdLink && !$created && !$supported && $releasedSupports===0,
                'term_id'=>$termId,'revision'=>$revision,'requirement_id'=>$requirementId,'mapping'=>$requested,
                'created_allocation_ids'=>$created,'new_support_allocation_ids'=>$supported,'released_support_count'=>$releasedSupports,'pending_instructor_ids'=>$pending,
                'confirmed_instructor_ids'=>$confirmed,'review_items'=>$review,'allocations_deleted'=>0,
                'academic_coverage_status'=>$pending?'pending':(($confirmed||$created||$supported)?'unverified':'unavailable'),
                'academic_coverage_complete'=>false];
        });
    }

    /** Persist an explicit mapping for a draft term without synchronizing allocations. */
    public function saveDraftMapping(string $termId,int $revision,string $requirementId,string $offeringId,string $category,string $occurrenceKey): array
    {
        $termId=self::id($termId,'term ID'); self::revision($revision);
        $requirementId=self::signedId($requirementId,'requirement ID'); $offeringId=self::id($offeringId,'offering ID');
        self::category($category); self::occurrence($occurrenceKey);
        $actor=$this->authorizedActor('ucsc.mapping.write');
        return $this->repository->atomically(function () use ($termId,$revision,$requirementId,$offeringId,$category,$occurrenceKey,$actor): array {
            $term=$this->repository->lockDraftTerm($termId,$revision);
            if ($term['formula_version']!==UcscWorkloadCalculator::FORMULA_VERSION) throw new DomainException('The selected term uses an unsupported workload formula version.');
            $this->repository->lockOffering($termId,$offeringId);
            $requirement=$this->repository->lockRequirement($requirementId);
            self::assertRequirementPeriod($term,$requirement);
            $mapping=['offering_id'=>$offeringId,'category'=>$category,'occurrence_key'=>$occurrenceKey];
            $created=$this->repository->saveDraftLink($requirementId,$offeringId,$category,$occurrenceKey,$actor);
            if ($created) {
                $this->repository->appendHistory($termId,$requirementId,null,'mapped',null,$mapping,null,$actor);
                $this->repository->appendWorkloadEvent($termId,'timetable_requirement',$requirementId,'mapping_saved',$mapping,$actor);
            }
            return ['status'=>$created?'saved':'already_saved','term_id'=>$termId,'revision'=>$revision,
                'requirement_id'=>$requirementId,'mapping'=>$mapping,'synchronized'=>false,'published'=>false];
        });
    }

    /** Edit a draft mapping only before any timetable source has supported allocations. */
    public function updateDraftMapping(string $termId,int $revision,string $requirementId,string $offeringId,string $category,string $occurrenceKey): array
    {
        $termId=self::id($termId,'term ID'); self::revision($revision);
        $requirementId=self::signedId($requirementId,'requirement ID'); $offeringId=self::id($offeringId,'offering ID');
        self::category($category); self::occurrence($occurrenceKey);
        $actor=$this->authorizedActor('ucsc.mapping.write');
        return $this->repository->atomically(function () use ($termId,$revision,$requirementId,$offeringId,$category,$occurrenceKey,$actor): array {
            $term=$this->repository->lockDraftTerm($termId,$revision);
            if ($term['formula_version']!==UcscWorkloadCalculator::FORMULA_VERSION) throw new DomainException('The selected term uses an unsupported workload formula version.');
            $this->repository->lockOffering($termId,$offeringId);
            $requirement=$this->repository->lockRequirement($requirementId);
            self::assertRequirementPeriod($term,$requirement);
            $after=['offering_id'=>$offeringId,'category'=>$category,'occurrence_key'=>$occurrenceKey];
            $before=$this->repository->updateDraftLink($requirementId,$offeringId,$category,$occurrenceKey,$actor);
            if ($before!==null) {
                $this->repository->appendHistory($termId,$requirementId,null,'unmapped',$before,null,'Draft mapping edited before synchronization.',$actor);
                $this->repository->appendHistory($termId,$requirementId,null,'mapped',null,$after,null,$actor);
                $this->repository->appendWorkloadEvent($termId,'timetable_requirement',$requirementId,'mapping_updated',
                    ['before'=>$before,'after'=>$after],$actor,'Draft mapping edited before synchronization.');
            }
            return ['status'=>$before===null?'unchanged':'updated','term_id'=>$termId,'revision'=>$revision,
                'requirement_id'=>$requirementId,'mapping'=>$after,'allocations_deleted'=>0,'published'=>false];
        });
    }

    /** Read-only reconciliation preview for a persisted draft mapping. */
    public function previewRequirementSynchronization(string $termId,int $revision,string $requirementId,string $offeringId,string $category,string $occurrenceKey): array
    {
        $termId=self::id($termId,'term ID'); self::revision($revision);
        $requirementId=self::signedId($requirementId,'requirement ID'); $offeringId=self::id($offeringId,'offering ID');
        self::category($category); self::occurrence($occurrenceKey);
        $actor=$this->authorizedActor('ucsc.mapping.write');
        return $this->repository->atomically(function () use ($termId,$revision,$requirementId,$offeringId,$category,$occurrenceKey,$actor): array {
            $term=$this->repository->lockDraftTerm($termId,$revision);
            if ($term['formula_version']!==UcscWorkloadCalculator::FORMULA_VERSION) throw new DomainException('The selected term uses an unsupported workload formula version.');
            $this->repository->lockOffering($termId,$offeringId);
            $requirement=$this->repository->lockRequirement($requirementId);
            self::assertRequirementPeriod($term,$requirement);
            $mapping=$this->repository->findLinkForUpdate($requirementId);
            $requested=['offering_id'=>$offeringId,'category'=>$category,'occurrence_key'=>$occurrenceKey];
            if ($mapping===null || $mapping!==['requirement_id'=>$requirementId]+$requested) {
                throw new DomainException('The persisted mapping differs from the selected mapping; review it before synchronization.');
            }
            $assigned=$this->repository->lockRequirementInstructorIds($requirementId,$term['academic_year'],$term['semester']);
            $creates=[]; $supports=[]; $preserved=[]; $pending=[];
            foreach ($assigned as $instructorId) {
                $coverage=$this->repository->lockRosterMember($termId,$instructorId)??'pending';
                if ($coverage==='pending') $pending[]=$instructorId;
                $allocation=$this->repository->findAllocationForUpdate($offeringId,$category,$occurrenceKey,$instructorId);
                if ($allocation===null) { $creates[]=['instructor_id'=>$instructorId,'coverage'=>$coverage]; continue; }
                if ($allocation['origin']!=='timetable' || $allocation['manual_retained']===1) {
                    $preserved[]=['allocation_id'=>$allocation['id'],'instructor_id'=>$instructorId,'origin'=>$allocation['origin'],
                        'manual_retained'=>$allocation['manual_retained'],'reason'=>$allocation['manual_retained']===1?'manual_retained':'existing_'.$allocation['origin']];
                } elseif (!$this->repository->hasSource($allocation['id'],$requirementId)) {
                    $supports[]=['allocation_id'=>$allocation['id'],'instructor_id'=>$instructorId];
                }
            }
            $assignedSet=array_fill_keys($assigned,true); $releases=[];
            foreach ($this->repository->listSourceAllocationsForRequirement($requirementId) as $source) {
                if (isset($assignedSet[$source['instructor_id']])) continue;
                if ($source['origin']!=='timetable' || $source['manual_retained']===1) {
                    $preserved[]=['allocation_id'=>$source['allocation_id'],'instructor_id'=>$source['instructor_id'],
                        'origin'=>$source['origin'],'manual_retained'=>$source['manual_retained'],'reason'=>'uncertain_or_protected_source'];
                    continue;
                }
                $releases[]=['allocation_id'=>$source['allocation_id'],'instructor_id'=>$source['instructor_id'],
                    'origin'=>$source['origin'],'remaining_support_count'=>max(0,count($this->repository->listSourceRequirementIds($source['allocation_id']))-1),
                    'allocation_will_be_preserved'=>true,'review_if_no_support_remains'=>true];
            }
            return ['status'=>'preview','requested_by'=>$actor,'term_id'=>$termId,'revision'=>$revision,'requirement_id'=>$requirementId,
                'mapping'=>$requested,'assigned_instructor_ids'=>$assigned,'would_create_allocations'=>$creates,
                'would_add_support'=>$supports,'would_release_support'=>$releases,'protected_allocations'=>$preserved,
                'pending_instructor_ids'=>$pending,'publication'=>'not_performed','allocation_deletion_count'=>0];
        });
    }

    /**
     * Explicitly unlink a draft mapping. Support edges are released and archived;
     * the allocation itself is never deleted. Unsupported timetable allocations
     * are returned for review.
     */
    public function unlinkRequirement(string $termId,int $revision,string $requirementId,string $reason): array
    {
        $termId=self::id($termId,'term ID'); self::revision($revision); $requirementId=self::signedId($requirementId,'requirement ID');
        $reason=trim($reason);
        if ($reason==='' || strlen($reason)>500) throw new InvalidArgumentException('A review reason of 1 to 500 bytes is required.');
        $actor=$this->authorizedActor('ucsc.mapping.write','ucsc.sync.execute');
        return $this->repository->atomically(function () use ($termId,$revision,$requirementId,$reason,$actor): array {
            $term=$this->repository->lockDraftTerm($termId,$revision);
            $requirement=$this->repository->lockRequirement($requirementId);
            self::assertRequirementPeriod($term,$requirement);
            $link=$this->repository->findLinkForUpdate($requirementId);
            if ($link===null) return ['status'=>'already_unlinked','requirement_id'=>$requirementId,'allocations_deleted'=>0,'review_allocation_ids'=>[]];
            $this->repository->lockOffering($termId,$link['offering_id']);
            $released=[]; $review=[]; $pending=[];
            foreach ($this->repository->listSourceAllocationsForRequirement($requirementId) as $source) {
                $id=$source['allocation_id'];
                if ($source['origin']!=='timetable') {
                    $review[]=$id;
                    continue;
                }
                $this->repository->appendHistory($termId,$requirementId,$id,'support_released',$link,
                    ['allocation_id'=>$id,'instructor_id'=>$source['instructor_id'],'requirement_id'=>$requirementId,
                        'reason'=>$reason,'manual_retained'=>$source['manual_retained']],$reason,$actor);
                $this->repository->appendWorkloadEvent($termId,'academic_allocation',$id,'support_released',
                    ['requirement_id'=>$requirementId,'reason'=>$reason],$actor,$reason);
                $this->repository->releaseSource($id,$requirementId);
                $released[]=$id;
                if ($this->repository->listSourceRequirementIds($id)===[]) {
                    $review[]=$id;
                    if ($this->repository->reopenRosterCoverage($termId,$source['instructor_id'])) {
                        $pending[]=$source['instructor_id'];
                        $this->repository->appendWorkloadEvent($termId,'term_roster',(string)$source['instructor_id'],'roster_reopened',
                            ['instructor_id'=>$source['instructor_id'],'coverage'=>'pending','reason'=>'unsupported_timetable_allocation_requires_review'],$actor,$reason);
                    }
                }
            }
            $this->repository->appendHistory($termId,$requirementId,null,'unmapped',$link,null,$reason,$actor);
            $this->repository->deleteLink($requirementId);
            $this->repository->appendWorkloadEvent($termId,'timetable_requirement',$requirementId,'mapping_removed',
                ['released_allocation_ids'=>$released,'review_allocation_ids'=>$review],$actor,$reason);
            return ['status'=>'unlinked','requirement_id'=>$requirementId,'released_supports'=>count($released),
                'review_allocation_ids'=>array_values(array_unique($review)),'pending_instructor_ids'=>array_values(array_unique($pending)),'allocations_deleted'=>0];
        });
    }

    /** Explicit actor action; timetable staffing never invokes this automatically. */
    public function confirmRosterMember(string $termId,int $revision,int $instructorId): array
    {
        $termId=self::id($termId,'term ID'); self::revision($revision); self::positiveInt($instructorId,'instructor ID');
        $actor=$this->authorizedActor('ucsc.roster.confirm');
        return $this->repository->atomically(function () use ($termId,$revision,$instructorId,$actor): array {
            $this->repository->lockDraftTerm($termId,$revision);
            $coverage=$this->repository->lockRosterMember($termId,$instructorId);
            if ($coverage===null) throw new OutOfBoundsException('Instructor is not on the selected term roster.');
            if ($coverage==='confirmed') return ['status'=>'already_confirmed','term_id'=>$termId,'instructor_id'=>$instructorId];
            $this->repository->confirmRosterMember($termId,$instructorId,$actor);
            $this->repository->appendWorkloadEvent($termId,'term_roster',(string)$instructorId,'roster_confirmed',
                ['instructor_id'=>$instructorId,'coverage'=>'confirmed'],$actor);
            return ['status'=>'confirmed','term_id'=>$termId,'revision'=>$revision,'instructor_id'=>$instructorId,'actor_id'=>$actor,
                'academic_coverage_status'=>'unverified','academic_coverage_complete'=>false];
        });
    }

    /** Read-only exact-revision queue; no allocation is changed by review listing. */
    public function getAllocationReviewItems(string $termId,int $revision): array
    {
        $termId=self::id($termId,'term ID'); self::revision($revision);
        $actor=$this->authorizedActor('ucsc.mapping.review');
        $this->repository->assertTermRevisionExists($termId,$revision);
        return ['term_id'=>$termId,'revision'=>$revision,'requested_by'=>$actor,
            'items'=>$this->repository->listTimetableAllocationsNeedingReview($termId,$revision)];
    }

    private function authorizedActor(string ...$permissions): int
    {
        $actor=($this->actorProvider)();
        if (!is_int($actor) || $actor<1 || $actor>2147483647) throw new RuntimeException('Authenticated actor is unavailable.');
        foreach ($permissions as $permission) {
            if (($this->authorizer)($permission,$actor)!==true) throw new DomainException('Not authorized for this academic workload action.');
        }
        return $actor;
    }
    private static function category(string $category): void
    { if (!in_array($category,self::CATEGORIES,true)) throw new InvalidArgumentException('An explicit supported academic category is required.'); }
    private static function occurrence(string $key): void
    { if ($key==='' || strlen($key)>64 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*$/D',$key)) throw new InvalidArgumentException('Occurrence key must be an explicit stable ASCII identifier of at most 64 bytes.'); }
    private static function revision(int $revision): void
    { if ($revision<1 || $revision>65535) throw new InvalidArgumentException('Revision must be a positive SMALLINT.'); }
    private static function id(string $id,string $label): string
    { if (!preg_match('/^[1-9][0-9]*$/D',$id)) throw new InvalidArgumentException($label.' must be a positive decimal identifier.'); return $id; }
    private static function signedId(string $id,string $label): string
    { if (!preg_match('/^[1-9][0-9]*$/D',$id) || (float)$id>2147483647) throw new InvalidArgumentException($label.' is outside the signed INT range.'); return $id; }
    private static function positiveInt(int $id,string $label): void
    { if ($id<1 || $id>2147483647) throw new InvalidArgumentException($label.' is outside the signed INT range.'); }

    /** Reject ambiguous legacy labels instead of guessing their academic period. */
    private static function assertRequirementPeriod(array $term,array $requirement): void
    {
        $year=$requirement['academic_year']??null;
        $semester=$requirement['semester']??null;
        if (!is_string($year) || !preg_match('/^(\d{4})\/(\d{4})$/D',$year,$m)
            || sprintf('%04d/%04d',(int)$m[1],(int)$m[2])!==$term['academic_year']) {
            throw new DomainException('The timetable requirement academic year is missing, ambiguous, or does not match the selected term.');
        }
        if (!is_string($semester) || !preg_match('/^Semester ([12])$/D',$semester,$s)
            || (int)$s[1]!==$term['semester']) {
            throw new DomainException('The timetable requirement semester is missing, ambiguous, or does not match the selected term.');
        }
    }
}
