<?php
declare(strict_types=1);

/**
 * Narrow PDO write repository for explicit timetable-to-academic synchronization.
 * WorkloadRepository remains read-only. Every method uses fixed parameterized SQL.
 */
final class UcscTimetableSyncRepository
{
    private PDO $pdo;
    private static int $savepointSequence = 0;

    public function __construct(PDO $pdo) { $this->pdo = $pdo; }

    /**
     * Owns and commits a transaction when called outside one. Within a caller
     * transaction, isolates this operation with a savepoint and never commits or
     * rolls back the caller's outer transaction.
     */
    public function atomically(callable $operation): mixed
    {
        $callerOwned = $this->call('inspect transaction', fn() => $this->pdo->inTransaction());
        $driver = (string)$this->call('inspect PDO driver', fn() => $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        if (!in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Timetable synchronization requires PDO MySQL or SQLite.');
        }

        $savepoint = 'ucsc_timetable_sync_' . (++self::$savepointSequence);
        if ($callerOwned) {
            $this->exec('SAVEPOINT ' . $savepoint);
        } else {
            if ($driver === 'mysql') {
                $result = $this->call('set write isolation', fn() => $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'));
                if ($result === false) throw new RuntimeException('Unable to establish synchronization transaction isolation.');
            }
            if ($this->call('begin transaction', fn() => $this->pdo->beginTransaction()) !== true) {
                throw new RuntimeException('Unable to begin timetable synchronization transaction.');
            }
        }

        $commitAttempted=false;
        try {
            $result = $operation();
            if ($callerOwned) {
                $this->exec('RELEASE SAVEPOINT ' . $savepoint);
            } else {
                $commitAttempted=true;
                if ($this->call('commit transaction', fn() => $this->pdo->commit()) !== true) {
                    throw new RuntimeException('Unable to commit timetable synchronization transaction.');
                }
            }
            return $result;
        } catch (Throwable $error) {
            if ($callerOwned) {
                try {
                    $this->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $this->exec('RELEASE SAVEPOINT ' . $savepoint);
                } catch (Throwable $recoveryError) {
                    // A caller must never be able to commit possibly partial sync writes.
                    // Sacrifice the outer transaction if savepoint recovery is unreliable.
                    try {
                        if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                    } catch (Throwable $rollbackError) {
                        throw new RuntimeException('Synchronization recovery failed; discard the database connection and resolve the outer transaction.', 0, $error);
                    }
                    throw new RuntimeException('Synchronization savepoint recovery failed; the caller-owned transaction was rolled back.', 0, $error);
                }
            } else {
                try {
                    $active=$this->call('inspect transaction after failure', fn() => $this->pdo->inTransaction());
                } catch (Throwable $inspectionError) {
                    try { $this->pdo->rollBack(); } catch (Throwable $rollbackError) {}
                    throw new RuntimeException('Synchronization transaction state is unknown; discard the database connection.', 0, $error);
                }
                if ($active) {
                    try {
                        if ($this->call('rollback transaction', fn() => $this->pdo->rollBack()) !== true) {
                            throw new RuntimeException('Database rollback returned false.');
                        }
                    } catch (Throwable $rollbackError) {
                        throw new RuntimeException('Synchronization rollback failed; discard the database connection.', 0, $error);
                    }
                } elseif ($commitAttempted) {
                    throw new RuntimeException('Synchronization commit outcome is uncertain; discard the connection and reconcile the operation.', 0, $error);
                }
            }
            if ($error instanceof PDOException || $error instanceof ErrorException) {
                throw new RuntimeException('Timetable synchronization database operation failed.');
            }
            throw $error;
        }
    }

    public function lockDraftTerm(string $termId, int $revision): array
    {
        $termId = self::id($termId, 'term ID'); self::revision($revision);
        $suffix = $this->driver() === 'mysql' ? ' FOR UPDATE' : '';
        $row = $this->one('SELECT id, revision, academic_year, semester, status, formula_version FROM ucsc_workload_terms WHERE id=:id AND revision=:revision'.$suffix,
            [':id'=>[$termId,PDO::PARAM_STR], ':revision'=>[$revision,PDO::PARAM_INT]]);
        if ($row === null) throw new OutOfBoundsException('The explicit academic term revision does not exist.');
        if ($row['status'] !== 'draft') throw new DomainException('Academic synchronization is allowed only for a draft term revision.');
        return ['id'=>self::id((string)$row['id'],'term ID'), 'revision'=>(int)$row['revision'], 'academic_year'=>(string)$row['academic_year'], 'semester'=>(int)$row['semester'], 'status'=>(string)$row['status'], 'formula_version'=>(string)$row['formula_version']];
    }

    public function assertTermRevisionExists(string $termId,int $revision): void
    {
        $row=$this->one('SELECT id FROM ucsc_workload_terms WHERE id=:id AND revision=:revision',[
            ':id'=>[self::id($termId,'term ID'),PDO::PARAM_STR], ':revision'=>[$revision,PDO::PARAM_INT],
        ]);
        if ($row===null) throw new OutOfBoundsException('The explicit academic term revision does not exist.');
    }

    /** Record an operational change against an existing academic mapping without syncing allocations.
     * The caller must own the surrounding operational transaction. Missing optional academic
     * integration tables are treated as not-enabled; a partially present set is also not written.
     */
    public function recordOperationalDivergence(string $requirementId,int $actorId,string $action,array $before,array $after): bool
    {
        if (!$this->pdo->inTransaction()) throw new RuntimeException('Operational divergence audit requires the caller transaction.');
        $requirementId=self::signedId($requirementId,'requirement ID');
        if ($actorId<1 || $actorId>2147483647) throw new InvalidArgumentException('Audit actor is invalid.');
        if (!in_array($action,['requirement_updated','requirement_deleted','instructor_assigned','instructor_removed','requirement_finalized','requirement_reopened','autofill'],true)) {
            throw new InvalidArgumentException('Unsupported operational divergence action.');
        }
        $tableSql=$this->driver()==='mysql'
            ? 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE=\'BASE TABLE\' AND TABLE_NAME IN (\'ucsc_timetable_links\',\'ucsc_course_offerings\',\'ucsc_workload_terms\',\'ucsc_timetable_mapping_history\',\'ucsc_workload_events\')'
            : 'SELECT COUNT(*) FROM sqlite_master WHERE type=\'table\' AND name IN (\'ucsc_timetable_links\',\'ucsc_course_offerings\',\'ucsc_workload_terms\',\'ucsc_timetable_mapping_history\',\'ucsc_workload_events\')';
        $tables=(int)$this->scalar($tableSql,[]);
        if ($tables!==5) return false;
        $mapping=$this->one('SELECT o.term_id FROM ucsc_timetable_links l JOIN ucsc_course_offerings o ON o.id=l.offering_id WHERE l.requirement_id=:id',[
            ':id'=>[$requirementId,PDO::PARAM_INT],
        ]);
        if ($mapping===null) return false;
        $termId=(string)$mapping['term_id'];
        $beforeJson=json_encode($before,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $afterJson=json_encode($after,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $this->execute('INSERT INTO ucsc_workload_events (term_id,actor_user_id,entity_type,entity_id,action,reason,before_values,after_values,occurred_at) VALUES (:term,:actor,\'timetable_requirement\',:entity,\'operational_divergence\',:reason,:before,:after,'.$this->nowExpression().')',[
            ':term'=>[$termId,PDO::PARAM_STR],':actor'=>[$actorId,PDO::PARAM_INT],':entity'=>[$requirementId,PDO::PARAM_STR],':reason'=>[$action,PDO::PARAM_STR],
            ':before'=>[$beforeJson,PDO::PARAM_STR],':after'=>[$afterJson,PDO::PARAM_STR],
        ]);
        return true;
    }

    public function lockOffering(string $termId, string $offeringId): array
    {
        $termId=self::id($termId,'term ID'); $offeringId=self::id($offeringId,'offering ID');
        $suffix=$this->driver()==='mysql'?' FOR UPDATE':'';
        $row=$this->one('SELECT id,term_id FROM ucsc_course_offerings WHERE id=:offering AND term_id=:term'.$suffix,
            [':offering'=>[$offeringId,PDO::PARAM_STR], ':term'=>[$termId,PDO::PARAM_STR]]);
        if ($row===null) throw new DomainException('The selected offering does not belong to the explicit term.');
        return ['id'=>(string)$row['id'],'term_id'=>(string)$row['term_id']];
    }

    public function lockRequirement(string $requirementId): array
    {
        $requirementId=self::signedId($requirementId,'requirement ID');
        $suffix=$this->driver()==='mysql'?' FOR UPDATE':'';
        $row=$this->one('SELECT id,academic_year,semester FROM timetable_requirements WHERE id=:id'.$suffix, [':id'=>[$requirementId,PDO::PARAM_INT]]);
        if ($row===null) throw new OutOfBoundsException('The timetable requirement does not exist.');
        return ['id'=>(string)$row['id'],'academic_year'=>$row['academic_year']===null?null:(string)$row['academic_year'],'semester'=>$row['semester']===null?null:(string)$row['semester']];
    }

    public function findLinkForUpdate(string $requirementId): ?array
    {
        $suffix=$this->driver()==='mysql'?' FOR UPDATE':'';
        $row=$this->one('SELECT requirement_id,offering_id,category,occurrence_key FROM ucsc_timetable_links WHERE requirement_id=:id'.$suffix,
            [':id'=>[self::signedId($requirementId,'requirement ID'),PDO::PARAM_INT]]);
        return $row===null?null:[
            'requirement_id'=>(string)$row['requirement_id'],'offering_id'=>(string)$row['offering_id'],
            'category'=>(string)$row['category'],'occurrence_key'=>(string)$row['occurrence_key'],
        ];
    }

    public function createLink(string $requirementId,string $offeringId,string $category,string $occurrenceKey,int $actorId): void
    {
        $this->execute('INSERT INTO ucsc_timetable_links (requirement_id,offering_id,category,occurrence_key,linked_by,linked_at) VALUES (:req,:offering,:category,:occurrence,:actor,'.$this->nowExpression().')',[
            ':req'=>[self::signedId($requirementId,'requirement ID'),PDO::PARAM_INT], ':offering'=>[self::id($offeringId,'offering ID'),PDO::PARAM_STR],
            ':category'=>[$category,PDO::PARAM_STR], ':occurrence'=>[$occurrenceKey,PDO::PARAM_STR], ':actor'=>[$actorId,PDO::PARAM_INT],
        ]);
    }

    /** Draft mapping persistence only; does not create roster or allocation rows. */
    public function saveDraftLink(string $requirementId,string $offeringId,string $category,string $occurrenceKey,int $actorId): bool
    {
        $existing=$this->findLinkForUpdate($requirementId);
        if ($existing!==null) {
            if ($existing['offering_id']===$offeringId && $existing['category']===$category && $existing['occurrence_key']===$occurrenceKey) return false;
            throw new DomainException('This requirement already has a different mapping. Review and reconcile it explicitly; no replacement was made.');
        }
        $this->createLink($requirementId,$offeringId,$category,$occurrenceKey,$actorId);
        return true;
    }

    /** Edit only an unsynchronized draft link; source history is never rewritten. */
    public function updateDraftLink(string $requirementId,string $offeringId,string $category,string $occurrenceKey,int $actorId): ?array
    {
        $existing=$this->findLinkForUpdate($requirementId);
        if ($existing===null) throw new OutOfBoundsException('The draft mapping no longer exists. Refresh and review the current state.');
        if ($existing['offering_id']===$offeringId && $existing['category']===$category && $existing['occurrence_key']===$occurrenceKey) return null;
        $supports=(int)$this->scalar('SELECT COUNT(*) FROM ucsc_allocation_timetable_sources WHERE requirement_id=:id',
            [':id'=>[self::signedId($requirementId,'requirement ID'),PDO::PARAM_INT]]);
        if ($supports>0) throw new DomainException('This mapping has synchronized allocation support. Unlink it explicitly and review preserved allocations before remapping.');
        $this->execute('UPDATE ucsc_timetable_links SET offering_id=:offering,category=:category,occurrence_key=:occurrence,linked_by=:actor,linked_at='.$this->nowExpression().' WHERE requirement_id=:id',[
            ':offering'=>[self::id($offeringId,'offering ID'),PDO::PARAM_STR], ':category'=>[$category,PDO::PARAM_STR],
            ':occurrence'=>[$occurrenceKey,PDO::PARAM_STR], ':actor'=>[$actorId,PDO::PARAM_INT],
            ':id'=>[self::signedId($requirementId,'requirement ID'),PDO::PARAM_INT],
        ]);
        return $existing;
    }

    /** @return list<int> Distinct instructor IDs from operational slots. */
    public function lockRequirementInstructorIds(string $requirementId,string $academicYear,int $semester): array
    {
        $sql='SELECT id,instructor_id,academic_year,semester FROM timetable_slots WHERE requirement_id=:id ORDER BY instructor_id,id';
        if ($this->driver()==='mysql') $sql.=' FOR UPDATE';
        $rows=$this->many($sql,[':id'=>[self::signedId($requirementId,'requirement ID'),PDO::PARAM_INT]]);
        $ids=[];
        foreach ($rows as $row) {
            if ($row['academic_year']===null || (string)$row['academic_year']!==$academicYear
                || !is_string($row['semester']) || !preg_match('/^Semester ([12])$/D',(string)$row['semester'], $m)
                || (int)$m[1]!==$semester) {
                throw new DomainException('An assigned timetable slot has missing or mismatched academic period data.');
            }
            $ids[(string)self::signedId((string)$row['instructor_id'],'instructor ID')]=(int)$row['instructor_id'];
        }
        ksort($ids,SORT_NUMERIC);
        return array_values($ids);
    }

    /** Returns existing confirmed/pending, or inserts pending; never confirms. */
    public function ensurePendingRosterMember(string $termId,int $instructorId): string
    {
        $termId=self::id($termId,'term ID'); $instructorId=self::positiveInt($instructorId,'instructor ID');
        $suffix=$this->driver()==='mysql'?' FOR UPDATE':'';
        $row=$this->one('SELECT coverage FROM ucsc_term_roster WHERE term_id=:term AND instructor_id=:instructor'.$suffix,
            [':term'=>[$termId,PDO::PARAM_STR], ':instructor'=>[$instructorId,PDO::PARAM_INT]]);
        if ($row!==null) return (string)$row['coverage'];
        $this->execute("INSERT INTO ucsc_term_roster (term_id,instructor_id,coverage,confirmed_by,confirmed_at) VALUES (:term,:instructor,'pending',NULL,NULL)",
            [':term'=>[$termId,PDO::PARAM_STR], ':instructor'=>[$instructorId,PDO::PARAM_INT]]);
        return 'pending';
    }

    public function lockRosterMember(string $termId,int $instructorId): ?string
    {
        $suffix=$this->driver()==='mysql'?' FOR UPDATE':'';
        $row=$this->one('SELECT coverage FROM ucsc_term_roster WHERE term_id=:term AND instructor_id=:instructor'.$suffix,[
            ':term'=>[self::id($termId,'term ID'),PDO::PARAM_STR], ':instructor'=>[self::positiveInt($instructorId,'instructor ID'),PDO::PARAM_INT],
        ]);
        return $row===null?null:(string)$row['coverage'];
    }

    public function confirmRosterMember(string $termId,int $instructorId,int $actorId): void
    {
        $this->execute("UPDATE ucsc_term_roster SET coverage='confirmed',confirmed_by=:actor,confirmed_at=".$this->nowExpression()." WHERE term_id=:term AND instructor_id=:instructor",[
            ':actor'=>[$actorId,PDO::PARAM_INT], ':term'=>[self::id($termId,'term ID'),PDO::PARAM_STR], ':instructor'=>[self::positiveInt($instructorId,'instructor ID'),PDO::PARAM_INT],
        ]);
    }

    public function findAllocationForUpdate(string $offeringId,string $category,string $occurrenceKey,int $instructorId): ?array
    {
        $sql='SELECT id,origin,manual_retained FROM ucsc_activity_allocations WHERE offering_id=:offering AND category=:category AND occurrence_key=:occurrence AND instructor_id=:instructor';
        if ($this->driver()==='mysql') $sql.=' FOR UPDATE';
        $row=$this->one($sql,[
            ':offering'=>[self::id($offeringId,'offering ID'),PDO::PARAM_STR], ':category'=>[$category,PDO::PARAM_STR],
            ':occurrence'=>[$occurrenceKey,PDO::PARAM_STR], ':instructor'=>[$instructorId,PDO::PARAM_INT],
        ]);
        return $row===null?null:['id'=>(string)$row['id'],'origin'=>(string)$row['origin'],'manual_retained'=>(int)$row['manual_retained']];
    }

    public function createTimetableAllocation(string $termId,string $offeringId,int $instructorId,string $category,string $occurrenceKey): string
    {
        $this->execute('INSERT INTO ucsc_activity_allocations (term_id,offering_id,instructor_id,category,occurrence_key,lecture_mode,lecture_fraction,lecture_literal_hours,manual_retained,origin,source_ref) VALUES (:term,:offering,:instructor,:category,:occurrence,NULL,NULL,NULL,0,\'timetable\',NULL)',[
            ':term'=>[self::id($termId,'term ID'),PDO::PARAM_STR], ':offering'=>[self::id($offeringId,'offering ID'),PDO::PARAM_STR],
            ':instructor'=>[$instructorId,PDO::PARAM_INT], ':category'=>[$category,PDO::PARAM_STR], ':occurrence'=>[$occurrenceKey,PDO::PARAM_STR],
        ]);
        return (string)$this->call('read inserted allocation ID',fn()=>$this->pdo->lastInsertId());
    }

    public function hasSource(string $allocationId,string $requirementId): bool
    {
        return $this->one('SELECT allocation_id FROM ucsc_allocation_timetable_sources WHERE allocation_id=:allocation AND requirement_id=:requirement',[
            ':allocation'=>[self::id($allocationId,'allocation ID'),PDO::PARAM_STR], ':requirement'=>[self::signedId($requirementId,'requirement ID'),PDO::PARAM_INT],
        ])!==null;
    }

    public function attachSource(string $allocationId,string $requirementId,int $actorId): void
    {
        $this->execute('INSERT INTO ucsc_allocation_timetable_sources (allocation_id,requirement_id,linked_by,linked_at) VALUES (:allocation,:requirement,:actor,'.$this->nowExpression().')',[
            ':allocation'=>[self::id($allocationId,'allocation ID'),PDO::PARAM_STR], ':requirement'=>[self::signedId($requirementId,'requirement ID'),PDO::PARAM_INT], ':actor'=>[$actorId,PDO::PARAM_INT],
        ]);
    }

    /** @return list<array{allocation_id:string,requirement_id:string}> */
    public function listSourcesForRequirement(string $requirementId): array
    {
        $rows=$this->many('SELECT allocation_id,requirement_id FROM ucsc_allocation_timetable_sources WHERE requirement_id=:id ORDER BY allocation_id',[
            ':id'=>[self::signedId($requirementId,'requirement ID'),PDO::PARAM_INT],
        ]);
        return array_map(static fn(array $r):array=>['allocation_id'=>(string)$r['allocation_id'],'requirement_id'=>(string)$r['requirement_id']],$rows);
    }

    /** Current source edges with allocation ownership facts, locked for reconciliation. */
    public function listSourceAllocationsForRequirement(string $requirementId): array
    {
        $sql='SELECT a.id,a.instructor_id,a.origin,a.manual_retained FROM ucsc_allocation_timetable_sources s JOIN ucsc_activity_allocations a ON a.id=s.allocation_id WHERE s.requirement_id=:id ORDER BY a.id';
        if ($this->driver()==='mysql') $sql.=' FOR UPDATE';
        return array_map(static fn(array $r):array=>[
            'allocation_id'=>(string)$r['id'],'instructor_id'=>(int)$r['instructor_id'],
            'origin'=>(string)$r['origin'],'manual_retained'=>(int)$r['manual_retained'],
        ],$this->many($sql,[':id'=>[self::signedId($requirementId,'requirement ID'),PDO::PARAM_INT]]));
    }

    public function releaseSource(string $allocationId,string $requirementId): void
    {
        $this->execute('DELETE FROM ucsc_allocation_timetable_sources WHERE allocation_id=:allocation AND requirement_id=:requirement',[
            ':allocation'=>[self::id($allocationId,'allocation ID'),PDO::PARAM_STR], ':requirement'=>[self::signedId($requirementId,'requirement ID'),PDO::PARAM_INT],
        ]);
    }

    /** Reopens roster coverage after an unsupported workload allocation needs review. */
    public function reopenRosterCoverage(string $termId,int $instructorId): bool
    {
        return $this->execute("UPDATE ucsc_term_roster SET coverage='pending',confirmed_by=NULL,confirmed_at=NULL WHERE term_id=:term AND instructor_id=:instructor AND coverage='confirmed'",[
            ':term'=>[self::id($termId,'term ID'),PDO::PARAM_STR], ':instructor'=>[self::positiveInt($instructorId,'instructor ID'),PDO::PARAM_INT],
        ]) > 0;
    }

    /** @return list<string> */
    public function listSourceRequirementIds(string $allocationId): array
    {
        $rows=$this->many('SELECT requirement_id FROM ucsc_allocation_timetable_sources WHERE allocation_id=:id ORDER BY requirement_id',[
            ':id'=>[self::id($allocationId,'allocation ID'),PDO::PARAM_STR],
        ]);
        return array_map(static fn(array $r):string=>(string)$r['requirement_id'],$rows);
    }

    /** Allocations whose timetable ownership/support needs human review. */
    public function listTimetableAllocationsNeedingReview(string $termId,int $revision): array
    {
        $termId=self::id($termId,'term ID'); self::revision($revision);
        $rows=$this->many("SELECT a.id,a.offering_id,a.instructor_id,a.category,a.occurrence_key,a.manual_retained
            FROM ucsc_activity_allocations a
            INNER JOIN ucsc_workload_terms t ON t.id=a.term_id
            LEFT JOIN ucsc_allocation_timetable_sources s ON s.allocation_id=a.id
            WHERE t.id=:term AND t.revision=:revision AND a.origin='timetable' AND s.allocation_id IS NULL
            ORDER BY a.id", [':term'=>[$termId,PDO::PARAM_STR], ':revision'=>[$revision,PDO::PARAM_INT]]);
        return array_map(static fn(array $r):array=>[
            'allocation_id'=>(string)$r['id'],'offering_id'=>(string)$r['offering_id'],'instructor_id'=>(int)$r['instructor_id'],
            'category'=>(string)$r['category'],'occurrence_key'=>(string)$r['occurrence_key'],'manual_retained'=>(int)$r['manual_retained'],
        ],$rows);
    }

    public function deleteLink(string $requirementId): void
    {
        $this->execute('DELETE FROM ucsc_timetable_links WHERE requirement_id=:id', [':id'=>[self::signedId($requirementId,'requirement ID'),PDO::PARAM_INT]]);
    }

    public function appendHistory(string $termId,string $requirementId,?string $allocationId,string $action,?array $before,?array $after,?string $reason,int $actorId): void
    {
        $this->execute('INSERT INTO ucsc_timetable_mapping_history (term_id,requirement_id,allocation_id,action,before_values,after_values,reason,actor_user_id,occurred_at) VALUES (:term,:req,:allocation,:action,:before,:after,:reason,:actor,'.$this->nowExpression().')',[
            ':term'=>[self::id($termId,'term ID'),PDO::PARAM_STR], ':req'=>[self::signedId($requirementId,'requirement ID'),PDO::PARAM_INT],
            ':allocation'=>[$allocationId===null?null:self::id($allocationId,'allocation ID'),$allocationId===null?PDO::PARAM_NULL:PDO::PARAM_STR],
            ':action'=>[$action,PDO::PARAM_STR], ':before'=>[$before===null?null:self::json($before),$before===null?PDO::PARAM_NULL:PDO::PARAM_STR],
            ':after'=>[$after===null?null:self::json($after),$after===null?PDO::PARAM_NULL:PDO::PARAM_STR], ':reason'=>[$reason,$reason===null?PDO::PARAM_NULL:PDO::PARAM_STR], ':actor'=>[$actorId,PDO::PARAM_INT],
        ]);
    }

    public function appendWorkloadEvent(string $termId,string $entityType,string $entityId,string $action,array $after,int $actorId,?string $reason=null): void
    {
        $this->execute('INSERT INTO ucsc_workload_events (term_id,actor_user_id,entity_type,entity_id,action,reason,before_values,after_values,occurred_at) VALUES (:term,:actor,:type,:entity,:action,:reason,NULL,:after,'.$this->nowExpression().')',[
            ':term'=>[self::id($termId,'term ID'),PDO::PARAM_STR], ':actor'=>[$actorId,PDO::PARAM_INT], ':type'=>[$entityType,PDO::PARAM_STR],
            ':entity'=>[self::id($entityId,'entity ID'),PDO::PARAM_STR], ':action'=>[$action,PDO::PARAM_STR], ':reason'=>[$reason,$reason===null?PDO::PARAM_NULL:PDO::PARAM_STR],
            ':after'=>[self::json($after),PDO::PARAM_STR],
        ]);
    }

    private function driver(): string { return (string)$this->call('inspect PDO driver',fn()=>$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)); }
    private function nowExpression(): string { return $this->driver()==='mysql'?'UTC_TIMESTAMP(6)':'CURRENT_TIMESTAMP'; }
    private function one(string $sql,array $params): ?array { $rows=$this->query($sql,$params); return $rows[0]??null; }
    private function scalar(string $sql,array $params): mixed
    {
        $rows=$this->many($sql,$params);
        if ($rows===[]) throw new RuntimeException('Timetable synchronization count query returned no row.');
        return reset($rows[0]);
    }
    private function many(string $sql,array $params): array
    {
        $stmt=$this->prepareExecute($sql,$params);
        $rows=$this->call('fetch rows',fn()=>$stmt->fetchAll(PDO::FETCH_ASSOC));
        if (!is_array($rows)) throw new RuntimeException('Timetable synchronization query failed while reading rows.');
        return $rows;
    }
    private function query(string $sql,array $params): array { return $this->many($sql,$params); }
    private function execute(string $sql,array $params): int { return $this->prepareExecute($sql,$params)->rowCount(); }
    private function prepareExecute(string $sql,array $params): PDOStatement
    {
        $stmt=$this->call('prepare statement',fn()=>$this->pdo->prepare($sql));
        if (!$stmt instanceof PDOStatement) throw new RuntimeException('Unable to prepare timetable synchronization statement.');
        foreach ($params as $name=>[$value,$type]) {
            if ($this->call('bind parameter',fn()=>$stmt->bindValue($name,$value,$type))!==true) throw new RuntimeException('Unable to bind timetable synchronization parameter.');
        }
        if ($this->call('execute statement',fn()=>$stmt->execute())!==true) throw new RuntimeException('Timetable synchronization statement failed.');
        $code=$this->call('inspect statement status',fn()=>$stmt->errorCode());
        if ($code!==null && $code!=='00000') throw new RuntimeException('Timetable synchronization statement failed.');
        return $stmt;
    }
    private function exec(string $sql): void
    {
        if ($this->call('execute transaction control',fn()=>$this->pdo->exec($sql))===false) throw new RuntimeException('Timetable synchronization transaction control failed.');
    }
    private function call(string $message,callable $callback): mixed
    {
        set_error_handler(static function (): never { throw new ErrorException('Suppressed database warning.'); });
        try { return $callback(); }
        catch (PDOException|ErrorException $error) { throw new RuntimeException('Timetable synchronization '.$message.' failed.'); }
        finally { restore_error_handler(); }
    }
    private static function json(array $payload): string
    {
        try { return json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES); }
        catch (JsonException $error) { throw new InvalidArgumentException('Audit payload is not valid JSON.'); }
    }
    private static function id(string $id,string $label): string
    { if (!preg_match('/^[1-9][0-9]*$/D',$id)) throw new InvalidArgumentException($label.' must be a positive decimal identifier.'); return $id; }
    private static function signedId(string $id,string $label): string
    { if (!preg_match('/^[1-9][0-9]*$/D',$id) || (float)$id>2147483647) throw new InvalidArgumentException($label.' is outside the signed INT range.'); return $id; }
    private static function positiveInt(int $id,string $label): int
    { if ($id<1 || $id>2147483647) throw new InvalidArgumentException($label.' is outside the signed INT range.'); return $id; }
    private static function revision(int $revision): void
    { if ($revision<1 || $revision>65535) throw new InvalidArgumentException('Revision must be a positive SMALLINT.'); }
}
