<?php
declare(strict_types=1);

/** Parameterized, read-only access to one explicitly selected UCSC term revision. */
final class UcscWorkloadRepository
{
    private PDO $pdo;
    private bool $callerTransactionEstablished = false;
    private const CATEGORIES = ['lecture','practical','tutorial','assignment_marking','lecture_coordination','project_coordination'];

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Run a read set from one InnoDB REPEATABLE READ snapshot. A caller-owned
     * MariaDB transaction is accepted only if this repository instance started it
     * through beginConsistentReadTransaction(); unknown active transactions are
     * rejected and left untouched. PDO error mode is never changed.
     */
    public function withConsistentReadSnapshot(callable $read): mixed
    {
        $ownsTransaction=!$this->safePdoCall('inspect transaction state',fn()=>$this->pdo->inTransaction());
        $driver=(string)$this->safePdoCall('inspect PDO driver',fn()=>$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        if (!in_array($driver,['mysql','sqlite'],true)) throw new RuntimeException('Academic workload snapshots require PDO MySQL or SQLite.');

        if ($ownsTransaction) {
            $this->callerTransactionEstablished=false;
            $this->startConsistentReadTransaction($driver);
            $ownsTransaction=true;
        } else {
            if ($driver==='mysql' && !$this->callerTransactionEstablished) {
                throw new RuntimeException('Caller-owned MariaDB transactions must be started through beginConsistentReadTransaction().');
            }
            if ($driver==='sqlite') $this->assertCallerIsolation($driver);
        }

        try {
            $result=$read();
            if ($ownsTransaction) {
                $committed=$this->safePdoCall('commit read transaction',fn()=>$this->pdo->commit());
                if ($committed!==true) throw new RuntimeException('Academic workload database commit failed.');
            }
            return $result;
        } catch (Throwable $error) {
            if ($ownsTransaction && $this->safePdoCall('inspect transaction state',fn()=>$this->pdo->inTransaction())) {
                try { $this->safePdoCall('rollback read transaction',fn()=>$this->pdo->rollBack()); } catch (Throwable $ignored) { /* preserve the original sanitized failure */ }
            }
            if ($error instanceof PDOException || $error instanceof ErrorException) throw new RuntimeException('Academic workload snapshot failed.');
            throw $error;
        }
    }

    /**
     * Start a caller-owned snapshot before any caller writes or reads. A transaction-
     * specific isolation override applied outside this API cannot be reliably
     * inspected after BEGIN and is therefore unsupported.
     */
    public function beginConsistentReadTransaction(): void
    {
        if ($this->safePdoCall('inspect transaction state',fn()=>$this->pdo->inTransaction())) {
            throw new RuntimeException('A caller transaction is already active.');
        }
        $driver=(string)$this->safePdoCall('inspect PDO driver',fn()=>$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        if (!in_array($driver,['mysql','sqlite'],true)) throw new RuntimeException('Academic workload snapshots require PDO MySQL or SQLite.');
        $this->startConsistentReadTransaction($driver);
        $this->callerTransactionEstablished=true;
    }

    private function startConsistentReadTransaction(string $driver): void
    {
        if ($driver==='mysql') {
            $result=$this->safePdoCall('set transaction isolation',fn()=>$this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'));
            if ($result===false) throw new RuntimeException('Academic workload database isolation setup failed.');
        }
        $started=$this->safePdoCall('begin read transaction',fn()=>$this->pdo->beginTransaction());
        if ($started!==true) throw new RuntimeException('Academic workload database begin transaction failed.');
    }

    public function findTermRevision(string $termId, int $revision): ?array
    {
        $termId = self::id($termId, 'term ID'); self::revision($revision);
        $sql = 'SELECT id, academic_year, semester, revision, status, formula_version, predecessor_id, source_policy, created_at, published_at
                FROM ucsc_workload_terms WHERE id = :term_id AND revision = :revision LIMIT 1';
        $row = $this->one($sql, [':term_id'=>[$termId,PDO::PARAM_STR], ':revision'=>[$revision,PDO::PARAM_INT]]);
        return $row === null ? null : self::normalizeTerm($row);
    }

    /** Published terms in which this instructor has an explicit roster entry. */
    public function listPublishedTermsForInstructor(string $instructorId): array
    {
        $instructorId = self::id($instructorId, 'instructor ID');
        $sql = "SELECT DISTINCT t.id, t.academic_year, t.semester, t.revision, t.formula_version
                FROM ucsc_workload_terms t
                INNER JOIN ucsc_term_roster r ON r.term_id = t.id
                WHERE t.status = 'published' AND r.instructor_id = :instructor_id
                ORDER BY t.academic_year DESC, t.semester DESC, t.revision DESC";
        $rows = $this->many($sql, [':instructor_id'=>[$instructorId,PDO::PARAM_STR]]);
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'=>self::id((string)$row['id'],'term ID'),
                'academic_year'=>(string)$row['academic_year'],
                'semester'=>self::smallInt($row['semester'],'semester'),
                'revision'=>self::revision(self::smallInt($row['revision'],'revision')),
                'formula_version'=>(string)$row['formula_version'],
            ];
        }
        return $out;
    }

    /** Exact published revisions available to approved aggregate viewers. */
    public function listPublishedTerms(): array
    {
        $rows=$this->many("SELECT id,academic_year,semester,revision,formula_version
            FROM ucsc_workload_terms WHERE status='published'
            ORDER BY academic_year DESC,semester DESC,revision DESC,id DESC",[]);
        $out=[];
        foreach ($rows as $row) $out[]=[
            'id'=>self::id((string)$row['id'],'term ID'),
            'academic_year'=>(string)$row['academic_year'],
            'semester'=>self::smallInt($row['semester'],'semester'),
            'revision'=>self::revision(self::smallInt($row['revision'],'revision')),
            'formula_version'=>(string)$row['formula_version'],
        ];
        return $out;
    }

    /** Exact lookup: never selects the latest or an approximate semester revision. */
    public function findPublishedTerm(string $academicYear, int $semester, int $revision): ?array
    {
        if ($academicYear === '' || strlen($academicYear) > 9) throw new InvalidArgumentException('Academic year must be a non-empty value of at most nine characters.');
        if ($semester < 0 || $semester > 65535) throw new InvalidArgumentException('Semester is outside the supported unsigned SMALLINT range.');
        self::revision($revision);
        $sql = "SELECT id, academic_year, semester, revision, status, formula_version, predecessor_id, source_policy, created_at, published_at
                FROM ucsc_workload_terms
                WHERE academic_year = :academic_year AND semester = :semester AND revision = :revision AND status = 'published'
                LIMIT 1";
        $row = $this->one($sql, [':academic_year'=>[$academicYear,PDO::PARAM_STR], ':semester'=>[$semester,PDO::PARAM_INT], ':revision'=>[$revision,PDO::PARAM_INT]]);
        return $row === null ? null : self::normalizeTerm($row);
    }

    /** @return array<string,array> keyed by exact string offering ID */
    public function listCourseOfferings(string $termId, int $revision): array
    {
        [$termId,$revision] = self::termArgs($termId,$revision);
        $sql = 'SELECT o.id, o.term_id, o.offering_key, o.course_code, o.title, o.weekly_lecture_hours,
                       o.weekly_coursework_hours, o.student_count, o.lecture_semester_override,
                       o.coursework_semester_override, o.marking_semester_override, o.source_row
                FROM ucsc_course_offerings o
                INNER JOIN ucsc_workload_terms t ON t.id = o.term_id
                WHERE t.id = :term_id AND t.revision = :revision ORDER BY o.id';
        $rows = $this->many($sql, [':term_id'=>[$termId,PDO::PARAM_STR], ':revision'=>[$revision,PDO::PARAM_INT]]);
        $out=[];
        foreach ($rows as $row) {
            $id=self::id((string)$row['id'],'offering ID');
            $out[$id]=[
                'id'=>$id, 'term_id'=>self::id((string)$row['term_id'],'term ID'),
                'offering_key'=>(string)$row['offering_key'], 'course_code'=>$row['course_code']===null?null:(string)$row['course_code'],
                'title'=>(string)$row['title'],
                'weekly_lecture_hours'=>self::nullableDecimal($row['weekly_lecture_hours'],'weekly_lecture_hours'),
                'weekly_coursework_hours'=>self::nullableDecimal($row['weekly_coursework_hours'],'weekly_coursework_hours'),
                'student_count'=>self::nullableUnsignedInt($row['student_count'],'student_count'),
                'lecture_semester_override'=>self::nullableDecimal($row['lecture_semester_override'],'lecture_semester_override'),
                'coursework_semester_override'=>self::nullableDecimal($row['coursework_semester_override'],'coursework_semester_override'),
                'marking_semester_override'=>self::nullableDecimal($row['marking_semester_override'],'marking_semester_override'),
                'source_row'=>$row['source_row']===null?null:self::smallInt($row['source_row'],'source_row'),
            ];
        }
        return $out;
    }

    /** @return array<int,array> Results are always restricted to the explicit term ID and revision. */
    public function listInstructorAllocations(string $termId, int $revision, ?int $instructorId = null): array
    {
        [$termId,$revision] = self::termArgs($termId,$revision);
        if ($instructorId !== null && $instructorId < 1) throw new InvalidArgumentException('Instructor ID must be positive.');
        $filter = $instructorId === null ? '' : ' AND a.instructor_id = :instructor_id';
        $sql = 'SELECT a.id, a.term_id, a.offering_id, a.instructor_id, a.category, a.occurrence_key,
                       a.lecture_mode, a.lecture_fraction, a.lecture_literal_hours, a.manual_retained, a.source_ref
                FROM ucsc_activity_allocations a
                INNER JOIN ucsc_workload_terms t ON t.id = a.term_id
                WHERE t.id = :term_id AND t.revision = :revision'.$filter.' ORDER BY a.id';
        $params=[':term_id'=>[$termId,PDO::PARAM_STR], ':revision'=>[$revision,PDO::PARAM_INT]];
        if ($instructorId !== null) $params[':instructor_id']=[$instructorId,PDO::PARAM_INT];
        $rows=$this->many($sql,$params); $out=[];
        foreach ($rows as $row) {
            $category=(string)$row['category'];
            if (!in_array($category,self::CATEGORIES,true)) throw new UnexpectedValueException('Database contains an unsupported activity category.');
            $mode=$row['lecture_mode']===null?null:(string)$row['lecture_mode'];
            if ($mode!==null && !in_array($mode,['full','fraction','literal'],true)) throw new UnexpectedValueException('Database contains an invalid lecture mode.');
            $out[]=[
                'id'=>self::id((string)$row['id'],'allocation ID'), 'term_id'=>self::id((string)$row['term_id'],'term ID'),
                'offering_id'=>self::id((string)$row['offering_id'],'offering ID'),
                'instructor_id'=>self::id((string)$row['instructor_id'],'instructor ID'), 'category'=>$category,
                'occurrence_key'=>(string)$row['occurrence_key'], 'lecture_mode'=>$mode,
                'lecture_fraction'=>self::nullableDecimal($row['lecture_fraction'],'lecture_fraction'),
                'lecture_literal_hours'=>self::nullableDecimal($row['lecture_literal_hours'],'lecture_literal_hours'),
                'manual_retained'=>self::bit($row['manual_retained'],'manual_retained'), 'source_ref'=>$row['source_ref']===null?null:(string)$row['source_ref'],
            ];
        }
        return $out;
    }

    /** @return array<string,string> instructor ID => confirmed|pending; empty means coverage unavailable. */
    public function listTermRoster(string $termId, int $revision): array
    {
        [$termId,$revision] = self::termArgs($termId,$revision);
        $sql='SELECT r.instructor_id, r.coverage FROM ucsc_term_roster r
              INNER JOIN ucsc_workload_terms t ON t.id = r.term_id
              WHERE t.id = :term_id AND t.revision = :revision ORDER BY r.instructor_id';
        $rows=$this->many($sql,[':term_id'=>[$termId,PDO::PARAM_STR], ':revision'=>[$revision,PDO::PARAM_INT]]); $out=[];
        foreach ($rows as $row) {
            $id=self::id((string)$row['instructor_id'],'instructor ID'); $coverage=(string)$row['coverage'];
            if (!in_array($coverage,['confirmed','pending'],true)) throw new UnexpectedValueException('Database contains invalid roster coverage.');
            $out[$id]=$coverage;
        }
        return $out;
    }

    /** @return array<int,array> */
    public function listTimetableActivityLinks(string $termId, int $revision): array
    {
        [$termId,$revision] = self::termArgs($termId,$revision);
        $sql='SELECT l.requirement_id, l.offering_id, l.category, l.occurrence_key, l.linked_by, l.linked_at
              FROM ucsc_timetable_links l
              INNER JOIN ucsc_course_offerings o ON o.id = l.offering_id
              INNER JOIN ucsc_workload_terms t ON t.id = o.term_id
              WHERE t.id = :term_id AND t.revision = :revision ORDER BY l.requirement_id';
        $rows=$this->many($sql,[':term_id'=>[$termId,PDO::PARAM_STR], ':revision'=>[$revision,PDO::PARAM_INT]]); $out=[];
        foreach ($rows as $row) {
            $category=(string)$row['category'];
            if (!in_array($category,self::CATEGORIES,true)) throw new UnexpectedValueException('Database contains an unsupported timetable link category.');
            $out[]=['requirement_id'=>self::id((string)$row['requirement_id'],'requirement ID'),
                'offering_id'=>self::id((string)$row['offering_id'],'offering ID'), 'category'=>$category,
                'occurrence_key'=>(string)$row['occurrence_key'], 'linked_by'=>$row['linked_by']===null?null:self::id((string)$row['linked_by'],'linked_by'),
                'linked_at'=>(string)$row['linked_at']];
        }
        return $out;
    }

    private function one(string $sql, array $params): ?array
    {
        $stmt=$this->execute($sql,$params); $row=$this->safeStatementCall('fetch row',fn()=>$stmt->fetch(PDO::FETCH_ASSOC));
        if ($row===false) {
            $code=$this->safeStatementCall('inspect query result',fn()=>$stmt->errorCode());
            if ($code!==null && $code!=='00000') throw new RuntimeException('Academic workload database query failed while reading a row.');
            return null;
        }
        return $row;
    }
    private function many(string $sql, array $params): array
    {
        $stmt=$this->execute($sql,$params); $rows=$this->safeStatementCall('fetch rows',fn()=>$stmt->fetchAll(PDO::FETCH_ASSOC));
        if ($rows===false) throw new RuntimeException('Academic workload database query failed while reading rows.');
        $code=$this->safeStatementCall('inspect query result',fn()=>$stmt->errorCode());
        if ($code!==null && $code!=='00000') throw new RuntimeException('Academic workload database query failed while reading rows.');
        return $rows;
    }
    private function execute(string $sql, array $params): PDOStatement
    {
        $stmt=$this->safePdoCall('prepare query',fn()=>$this->pdo->prepare($sql));
        if ($stmt===false) throw new RuntimeException('Unable to prepare academic workload query.');
        foreach ($params as $name=>[$value,$type]) {
            $bound=$this->safeStatementCall('bind query parameter',fn()=>$stmt->bindValue($name,$value,$type));
            if ($bound!==true) throw new RuntimeException('Academic workload database parameter binding failed.');
        }
        $executed=$this->safeStatementCall('execute query',fn()=>$stmt->execute());
        if ($executed!==true) throw new RuntimeException('Academic workload database query execution failed.');
        return $stmt;
    }
    private function assertCallerIsolation(string $driver): void
    {
        if ($driver!=='sqlite') throw new RuntimeException('Caller isolation cannot be verified for this PDO driver.');
        $stmt=$this->safePdoCall('check caller transaction isolation',fn()=>$this->pdo->query('PRAGMA read_uncommitted'));
        if ($stmt===false) throw new RuntimeException('Unable to verify caller transaction isolation.');
        $value=$this->safeStatementCall('read caller transaction isolation',fn()=>$stmt->fetchColumn());
        if (!in_array($value,[0,'0'],true)) throw new RuntimeException('Caller transaction must use a consistent SQLite read snapshot.');
    }
    private function safePdoCall(string $phase,callable $call): mixed
    {
        return $this->safeCall('Academic workload database '.$phase.' failed.',$call);
    }
    private function safeStatementCall(string $phase,callable $call): mixed
    {
        return $this->safeCall('Academic workload statement '.$phase.' failed.',$call);
    }
    private function safeCall(string $message,callable $call): mixed
    {
        set_error_handler(static function (): never { throw new ErrorException('Suppressed database warning.'); });
        try {
            return $call();
        } catch (PDOException|ErrorException $ignored) {
            throw new RuntimeException($message);
        } finally {
            restore_error_handler();
        }
    }
    private static function termArgs(string $termId,int $revision): array
    {
        return [self::id($termId,'term ID'),self::revision($revision)];
    }
    private static function revision(int $revision): int
    {
        if ($revision<1 || $revision>65535) throw new InvalidArgumentException('Revision must be a positive SMALLINT.');
        return $revision;
    }
    private static function id(string $value,string $label): string
    {
        if (!preg_match('/^[1-9][0-9]*$/D',$value)) throw new InvalidArgumentException($label.' must be a positive decimal identifier.');
        return $value;
    }
    private static function normalizeTerm(array $row): array
    {
        $status=(string)$row['status'];
        if (!in_array($status,['draft','published','superseded'],true)) throw new UnexpectedValueException('Database contains an unsupported term status.');
        return ['id'=>self::id((string)$row['id'],'term ID'),'academic_year'=>(string)$row['academic_year'],
            'semester'=>self::smallInt($row['semester'],'semester'),'revision'=>self::smallInt($row['revision'],'revision'),
            'status'=>$status,'formula_version'=>(string)$row['formula_version'],
            'predecessor_id'=>$row['predecessor_id']===null?null:self::id((string)$row['predecessor_id'],'predecessor ID'),
            'source_policy'=>(string)$row['source_policy'],'created_at'=>(string)$row['created_at'],
            'published_at'=>$row['published_at']===null?null:(string)$row['published_at']];
    }
    private static function nullableDecimal($value,string $label): ?string
    {
        if ($value===null) return null;
        if (!is_string($value) && !is_int($value)) throw new UnexpectedValueException($label.' is not an exact database decimal.');
        $value=(string)$value;
        if (!preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]+))?$/D',$value)) throw new UnexpectedValueException($label.' is not a nonnegative decimal value.');
        return $value; // Preserve exact scale, NULL and explicit zero.
    }
    private static function nullableUnsignedInt($value,string $label): ?int
    {
        if ($value===null) return null;
        if (is_int($value)) $digits=(string)$value;
        elseif (is_string($value)) $digits=$value;
        else throw new UnexpectedValueException($label.' must be an integer or numeric database string.');
        if (!preg_match('/^(0|[1-9][0-9]*)$/D',$digits) || strlen($digits)>10 || (strlen($digits)===10 && strcmp($digits,'4294967295')>0)) {
            throw new UnexpectedValueException($label.' is outside the database unsigned INT range.');
        }
        return (int)$digits;
    }
    private static function smallInt($value,string $label): int
    {
        if (is_int($value)) $n=$value;
        elseif (is_string($value) && preg_match('/^(0|[1-9][0-9]*)$/D',$value)) $n=(int)$value;
        else throw new UnexpectedValueException($label.' is not an integer.');
        if ($n<0 || $n>65535) throw new UnexpectedValueException($label.' is outside the unsigned SMALLINT range.');
        return $n;
    }
    private static function bit($value,string $label): int
    {
        if ($value===0 || $value==='0') return 0;
        if ($value===1 || $value==='1') return 1;
        throw new UnexpectedValueException($label.' must be zero or one.');
    }
}
