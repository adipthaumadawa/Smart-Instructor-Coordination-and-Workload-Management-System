<?php
declare(strict_types=1);

require_once __DIR__ . '/CoordinatorMappingDataSource.php';

/** Read-only coordinator workflow model. It has no persistence, sync or publish operation. */
final class UcscCoordinatorMappingPreview
{
    private const CATEGORIES=['lecture','practical','tutorial','assignment_marking','lecture_coordination','project_coordination'];
    private UcscCoordinatorMappingDataSource $source;
    private Closure $authorizer;
    private int $coordinatorRoleId;

    public function __construct(UcscCoordinatorMappingDataSource $source, callable $authorizer, int $coordinatorRoleId)
    {
        $this->source=$source;
        $this->authorizer=Closure::fromCallable($authorizer);
        $this->coordinatorRoleId=$coordinatorRoleId;
    }

    public function load(?int $roleId, array $selection=[]): array
    {
        $this->authorize($roleId);
        $readiness=$this->source->schemaReadiness();
        $result=['schema_readiness'=>$readiness,'persistence_enabled'=>false,'synchronization_enabled'=>false,
            'publication_enabled'=>false,'terms'=>[],'offerings'=>[],'roster'=>[],'requirements'=>[],'draft_mappings'=>[],
            'selected_term'=>null,'selected_offering'=>null,'selected_requirement'=>null,'preview'=>null,'validation_error'=>null,'mapping_history'=>[]];
        if (($readiness['ready']??false)!==true) return $result;

        $terms=$this->source->listDraftTerms();
        $result['terms']=$terms;
        if (!isset($selection['term_id']) || $selection['term_id']==='') return $result;
        $termId=self::id((string)$selection['term_id'],'term ID');
        $revision=self::revision($selection['revision']??null);
        $term=null;
        foreach ($terms as $candidate) {
            if ((string)($candidate['id']??'')===$termId && (int)($candidate['revision']??0)===$revision) { $term=$candidate; break; }
        }
        if ($term===null) throw new DomainException('Select an available draft academic term revision.');
        $result['selected_term']=$term;
        $result['offerings']=$this->source->listCourseOfferings($termId,$revision);
        $result['roster']=$this->source->listTermRoster($termId);
        $result['requirements']=$this->source->listRequirements((string)$term['academic_year'],(int)$term['semester']);
        $result['draft_mappings']=$this->source->listDraftMappings($termId,$revision);
        $result['mapping_history']=$this->source->listMappingHistory($termId,$revision);

        if (!isset($selection['offering_id'],$selection['requirement_id'],$selection['category'],$selection['occurrence_key'])) return $result;
        $result['preview']=$this->previewSelected($term,$result['offerings'],$result['requirements'],$selection);
        $result['selected_offering']=$result['preview']['offering'];
        $result['selected_requirement']=$result['preview']['requirement'];
        return $result;
    }

    private function previewSelected(array $term,array $offerings,array $requirements,array $selection): array
    {
        $offeringId=self::id((string)$selection['offering_id'],'course offering ID');
        $requirementId=self::id((string)$selection['requirement_id'],'timetable requirement ID');
        $category=(string)$selection['category'];
        if (!in_array($category,self::CATEGORIES,true)) throw new DomainException('Select one of the supported UCSC academic activity categories.');
        $occurrence=(string)$selection['occurrence_key'];
        if (strlen($occurrence)>64 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*$/D',$occurrence)) {
            throw new DomainException('Enter an explicit stable occurrence key using 1–64 ASCII letters, digits, dot, underscore, colon or hyphen.');
        }
        $offering=null;
        foreach ($offerings as $candidate) if ((string)($candidate['id']??'')===$offeringId) { $offering=$candidate; break; }
        if ($offering===null || (string)($offering['term_id']??'')!==(string)$term['id']) throw new DomainException('The selected offering does not belong to the selected draft term.');
        $requirement=null;
        foreach ($requirements as $candidate) if ((string)($candidate['id']??'')===$requirementId) { $requirement=$candidate; break; }
        if ($requirement===null) throw new DomainException('The timetable requirement does not match the selected academic year and semester.');
        if ((string)($requirement['academic_year']??'')!==(string)$term['academic_year']
            || !preg_match('/^Semester ([12])$/D',(string)($requirement['semester']??''),$semesterMatch)
            || (int)$semesterMatch[1] !== (int)$term['semester']) {
            throw new DomainException('The timetable requirement period does not exactly match the selected academic term.');
        }

        $mapping=$this->source->findRequirementMapping($requirementId);
        if ($mapping!==null) throw new DomainException('This requirement already has an academic mapping. Review the existing draft mapping; no replacement was attempted.');

        $instructors=$this->source->listRequirementInstructors((string)$term['id'],$requirementId,(string)$term['academic_year'],(int)$term['semester']);
        if ($instructors===[]) throw new DomainException('Assign at least one instructor to the timetable requirement before reviewing its academic mapping.');
        $instructorIds=[];
        foreach ($instructors as $instructor) {
            if ((string)($instructor['slot_academic_year']??'')!==(string)$term['academic_year']
                || (string)($instructor['slot_semester']??'')!=='Semester '.(int)$term['semester']) {
                throw new DomainException('An assigned timetable slot has a different academic period; review it before mapping.');
            }
            if (($instructor['roster_coverage']??null)!=='confirmed') {
                throw new DomainException('Every assigned instructor must have confirmed roster membership before this mapping preview can pass.');
            }
            $instructorIds[]=self::id((string)$instructor['instructor_id'],'instructor ID');
        }
        $allocations=$this->source->findAllocationIdentities($offeringId,$category,$occurrence,$instructorIds);
        if ($allocations!==[]) throw new DomainException('An academic allocation already exists for this occurrence and instructor. Review it; no duplicate or replacement was created.');

        return ['status'=>'valid_read_only_preview','term'=>$term,'offering'=>$offering,'requirement'=>$requirement,
            'category'=>$category,'occurrence_key'=>$occurrence,'instructors'=>$instructors,
            'message'=>'Mapping inputs are consistent for review. Nothing was saved, synchronized, or published.'];
    }

    private function authorize(?int $roleId): void
    {
        if ($roleId===null || $roleId!==$this->coordinatorRoleId || ($this->authorizer)('ucsc_mapping_write')!==true) {
            throw new DomainException('You are not authorized to access academic mapping.');
        }
    }

    private static function id(string $value,string $label): string
    {
        if (!preg_match('/^[1-9][0-9]*$/D',$value)) throw new DomainException('Invalid '.$label.'.');
        return $value;
    }
    private static function revision($value): int
    {
        if (!(is_int($value) || (is_string($value)&&preg_match('/^[1-9][0-9]*$/D',$value))) || (int)$value>65535) {
            throw new DomainException('Select a valid draft term revision.');
        }
        return (int)$value;
    }
}
