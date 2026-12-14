<?php
declare(strict_types=1);

require_once __DIR__ . '/CoordinatorMappingDataSource.php';

/** Read-only PDO repository for coordinator mapping discovery and preview. */
final class UcscCoordinatorMappingRepository implements UcscCoordinatorMappingDataSource
{
    private PDO $pdo;
    private string $expectedSchema;

    private const TABLES = [
        'timetable_requirements'=>['id','subject','academic_year','semester','finalized','day_of_week','start_time','end_time','location'],
        'timetable_slots'=>['id','requirement_id','instructor_id','academic_year','semester'],
        'instructors'=>['id','user_id','employee_id'],
        'users'=>['id','full_name'],
        'ucsc_workload_terms'=>['id','academic_year','semester','revision','status','formula_version'],
        'ucsc_course_offerings'=>['id','term_id','offering_key','course_code','title'],
        'ucsc_activity_allocations'=>['id','term_id','offering_id','instructor_id','category','occurrence_key','origin','manual_retained'],
        'ucsc_term_roster'=>['term_id','instructor_id','coverage','confirmed_by','confirmed_at'],
        'ucsc_timetable_links'=>['requirement_id','offering_id','category','occurrence_key'],
        'ucsc_allocation_timetable_sources'=>['allocation_id','requirement_id'],
        'ucsc_timetable_mapping_history'=>['id','term_id','requirement_id','allocation_id','action','before_values','after_values','reason','actor_user_id','occurred_at'],
    ];

    public function __construct(PDO $pdo, string $expectedSchema)
    {
        if ($expectedSchema === '') throw new InvalidArgumentException('An expected application schema is required.');
        $this->pdo = $pdo;
        $this->expectedSchema = $expectedSchema;
    }

    public function schemaReadiness(): array
    {
        $selected = $this->scalar('SELECT DATABASE()');
        if (!is_string($selected) || !hash_equals($this->expectedSchema, $selected)) {
            return ['ready'=>false,'selected_schema'=>$selected,'missing'=>['The selected database does not match the configured application schema.']];
        }
        $placeholders = implode(',', array_fill(0, count(self::TABLES), '?'));
        $stmt = $this->prepare('SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_TYPE=\'BASE TABLE\' AND TABLE_NAME IN ('.$placeholders.')');
        $stmt->execute(array_merge([$selected], array_keys(self::TABLES)));
        $engines = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $engines[(string)$row['TABLE_NAME']] = strtoupper((string)$row['ENGINE']);

        $columnRows = $this->all(
            'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME IN ('.$placeholders.')',
            array_merge([$selected], array_keys(self::TABLES))
        );
        $columns = [];
        foreach ($columnRows as $row) $columns[(string)$row['TABLE_NAME']][(string)$row['COLUMN_NAME']] = $row;

        $missing = [];
        foreach (self::TABLES as $table=>$requiredColumns) {
            if (!isset($engines[$table])) { $missing[] = 'Required table '.$table.' is missing.'; continue; }
            if ($engines[$table] !== 'INNODB') $missing[] = 'Required table '.$table.' is not InnoDB.';
            foreach ($requiredColumns as $column) {
                if (!isset($columns[$table][$column])) $missing[] = 'Required column '.$table.'.'.$column.' is missing.';
            }
        }
        $finalized=$columns['timetable_requirements']['finalized']??null;
        if ($finalized!==null && (strtolower((string)$finalized['COLUMN_TYPE'])!=='tinyint(1)'
            || $finalized['IS_NULLABLE']!=='NO' || (string)$finalized['COLUMN_DEFAULT']!=='0')) {
            $missing[]='timetable_requirements.finalized does not match the expected TINYINT(1) NOT NULL DEFAULT 0 definition.';
        }
        return ['ready'=>$missing===[],'selected_schema'=>$selected,'missing'=>$missing];
    }

    public function listDraftTerms(): array
    {
        return $this->all("SELECT id,academic_year,semester,revision,formula_version FROM ucsc_workload_terms WHERE status='draft' ORDER BY academic_year DESC,semester DESC,revision DESC");
    }

    public function listCourseOfferings(string $termId, int $revision): array
    {
        return $this->all("SELECT o.id,o.term_id,o.offering_key,o.course_code,o.title
            FROM ucsc_course_offerings o JOIN ucsc_workload_terms t ON t.id=o.term_id
            WHERE t.id=? AND t.revision=? AND t.status='draft' ORDER BY o.course_code,o.offering_key,o.id",[$termId,$revision]);
    }

    public function listTermRoster(string $termId): array
    {
        return $this->all("SELECT r.instructor_id,r.coverage,r.confirmed_by,r.confirmed_at,i.employee_id,u.full_name
            FROM ucsc_term_roster r JOIN instructors i ON i.id=r.instructor_id JOIN users u ON u.id=i.user_id
            WHERE r.term_id=? ORDER BY u.full_name,i.id",[$termId]);
    }

    public function listRequirements(string $academicYear, int $semester): array
    {
        return $this->all("SELECT id,subject,academic_year,semester,finalized,day_of_week,start_time,end_time,location
            FROM timetable_requirements WHERE academic_year=? AND semester=? ORDER BY subject,id",[$academicYear,'Semester '.$semester]);
    }

    public function listRequirementInstructors(string $termId, string $requirementId, string $academicYear, int $semester): array
    {
        return $this->all("SELECT DISTINCT i.id AS instructor_id,i.employee_id,u.full_name,
                r.coverage AS roster_coverage,ts.academic_year AS slot_academic_year,ts.semester AS slot_semester
            FROM timetable_slots ts JOIN instructors i ON i.id=ts.instructor_id JOIN users u ON u.id=i.user_id
            LEFT JOIN ucsc_term_roster r ON r.instructor_id=i.id AND r.term_id=?
            WHERE ts.requirement_id=? ORDER BY i.id",[$termId,$requirementId]);
    }

    public function findRequirementMapping(string $requirementId): ?array
    {
        $rows = $this->all('SELECT requirement_id,offering_id,category,occurrence_key FROM ucsc_timetable_links WHERE requirement_id=?',[$requirementId]);
        return $rows[0] ?? null;
    }

    public function findAllocationIdentities(string $offeringId, string $category, string $occurrenceKey, array $instructorIds): array
    {
        if ($instructorIds === []) return [];
        $marks=implode(',',array_fill(0,count($instructorIds),'?'));
        return $this->all("SELECT id,instructor_id,origin,manual_retained FROM ucsc_activity_allocations
            WHERE offering_id=? AND category=? AND occurrence_key=? AND instructor_id IN ($marks)",
            array_merge([$offeringId,$category,$occurrenceKey],$instructorIds));
    }

    public function listDraftMappings(string $termId, int $revision): array
    {
        return $this->all("SELECT l.requirement_id,l.offering_id,o.course_code,o.title,l.category,l.occurrence_key
            FROM ucsc_timetable_links l JOIN ucsc_course_offerings o ON o.id=l.offering_id
            JOIN ucsc_workload_terms t ON t.id=o.term_id
            WHERE t.id=? AND t.revision=? AND t.status='draft' ORDER BY l.requirement_id",[$termId,$revision]);
    }

    public function listMappingHistory(string $termId, int $revision): array
    {
        return $this->all("SELECT history_rows.requirement_id,history_rows.action,history_rows.reason,history_rows.occurred_at,
                history_rows.actor_user_id,history_rows.before_values,history_rows.after_values
            FROM (
                SELECT h.requirement_id,h.action,h.reason,h.occurred_at,h.actor_user_id,h.before_values,h.after_values,h.id AS sort_id
                FROM ucsc_timetable_mapping_history h JOIN ucsc_workload_terms t ON t.id=h.term_id
                WHERE t.id=? AND t.revision=?
                UNION ALL
                SELECT CAST(e.entity_id AS SIGNED) AS requirement_id,e.action,e.reason,e.occurred_at,e.actor_user_id,
                    e.before_values,e.after_values,e.id AS sort_id
                FROM ucsc_workload_events e JOIN ucsc_workload_terms t ON t.id=e.term_id
                WHERE t.id=? AND t.revision=? AND e.entity_type='timetable_requirement' AND e.action='operational_divergence'
            ) history_rows ORDER BY history_rows.occurred_at DESC,history_rows.sort_id DESC LIMIT 100",[$termId,$revision,$termId,$revision]);
    }

    private function all(string $sql, array $params=[]): array
    {
        $stmt=$this->prepare($sql);
        if (!$stmt->execute($params)) throw new RuntimeException('Coordinator mapping read failed.');
        $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows===false) throw new RuntimeException('Coordinator mapping read failed.');
        return $rows;
    }

    private function scalar(string $sql): mixed
    {
        $stmt=$this->prepare($sql);
        if (!$stmt->execute()) throw new RuntimeException('Coordinator mapping schema check failed.');
        return $stmt->fetchColumn();
    }

    private function prepare(string $sql): PDOStatement
    {
        $stmt=$this->pdo->prepare($sql);
        if ($stmt===false) throw new RuntimeException('Coordinator mapping query preparation failed.');
        return $stmt;
    }
}
