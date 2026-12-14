<?php
declare(strict_types=1);

/** Pure, database-independent UCSC academic workload calculator. */
final class UcscWorkloadCalculator
{
    public const FORMULA_VERSION = 'ucsc-v1';
    public const TEACHING_WEEKS = 15;

    private const CATEGORIES = [
        'lecture', 'practical', 'tutorial', 'assignment_marking',
        'lecture_coordination', 'project_coordination',
    ];

    /**
     * Calculate one allocation. Decimal inputs must be decimal strings or integers;
     * float inputs are rejected to avoid binary rounding surprises.
     * Offering keys: weekly_lecture_hours, weekly_coursework_hours, student_count,
     * lecture_semester_override, coursework_semester_override, marking_semester_override.
     * Allocation keys: category, lecture_mode, lecture_fraction, lecture_literal_hours.
     */
    public static function calculateAllocation(array $offering, array $allocation, string $formulaVersion = self::FORMULA_VERSION): array
    {
        self::checkVersion($formulaVersion);
        $category = $allocation['category'] ?? null;
        if (!is_string($category) || !in_array($category, self::CATEGORIES, true)) {
            throw new InvalidArgumentException('Unsupported academic activity category.');
        }
        $lectureKeys = ['lecture_mode', 'lecture_fraction', 'lecture_literal_hours'];
        if ($category !== 'lecture') {
            foreach ($lectureKeys as $key) {
                if (($allocation[$key] ?? null) !== null) {
                    throw new InvalidArgumentException('Lecture calculation fields are valid only for lecture allocations.');
                }
            }
        }

        $missing = [];
        if ($category === 'lecture') {
            $mode = $allocation['lecture_mode'] ?? null;
            if ($mode === null || $mode === 'unresolved') {
                if (($allocation['lecture_fraction'] ?? null) !== null || ($allocation['lecture_literal_hours'] ?? null) !== null) {
                    throw new InvalidArgumentException('Unresolved lecture mode cannot contain calculated lecture values.');
                }
                return self::result($category, null, ['lecture_mode'], $formulaVersion);
            }
            if (!in_array($mode, ['full', 'fraction', 'literal'], true)) {
                throw new InvalidArgumentException('Invalid lecture calculation mode.');
            }
            if ($mode === 'literal') {
                self::validateRecordedFraction($allocation);
                if (($allocation['lecture_literal_hours'] ?? null) === null) return self::result($category, null, ['lecture_literal_hours'], $formulaVersion);
                return self::result($category, self::decimal($allocation['lecture_literal_hours'] ?? null, 18, 6, 'lecture_literal_hours'), [], $formulaVersion);
            }
            self::requireNull($allocation, 'lecture_literal_hours');
            $weekly = self::optionalDecimal($offering, 'weekly_lecture_hours', 12, 6);
            if ($weekly === null) $missing[] = 'weekly_lecture_hours';
            $fraction = null;
            if ($mode === 'fraction') {
                if (($allocation['lecture_fraction'] ?? null) === null) $missing[] = 'lecture_fraction';
                else {
                    $fraction = self::decimal($allocation['lecture_fraction'], 9, 8, 'lecture_fraction');
                    if (self::compare($fraction, '0') < 0 || self::compare($fraction, '1') > 0) throw new InvalidArgumentException('lecture_fraction must be between 0 and 1.');
                }
            } else self::validateRecordedFraction($allocation); // A recorded fraction is intentionally ignored in full mode.
            if ($missing) return self::result($category, null, $missing, $formulaVersion);
            $hours = self::multiplyInteger($weekly, 45);
            if ($mode === 'fraction') $hours = self::multiply($hours, $fraction);
            return self::result($category, $hours, [], $formulaVersion);
        }

        if ($category === 'practical' || $category === 'tutorial') {
            $override = self::optionalDecimal($offering, 'coursework_semester_override', 18, 6);
            if ($override !== null) $coursework = $override;
            else {
                $weekly = self::optionalDecimal($offering, 'weekly_coursework_hours', 12, 6);
                if ($weekly === null) return self::result($category, null, ['weekly_coursework_hours'], $formulaVersion);
                $coursework = self::multiplyInteger($weekly, 15);
            }
            return self::result($category, $category === 'tutorial' ? self::multiplyInteger($coursework, 2) : $coursework, [], $formulaVersion);
        }

        if ($category === 'assignment_marking') {
            $override = self::optionalDecimal($offering, 'marking_semester_override', 18, 6);
            if ($override !== null) return self::result($category, $override, [], $formulaVersion);
            $students = $offering['student_count'] ?? null;
            if ($students === null) return self::result($category, null, ['student_count'], $formulaVersion);
            if (!is_int($students) || $students < 0 || $students > 4294967295) throw new InvalidArgumentException('student_count must fit the database unsigned INT.');
            // Excel ROUND((students / 30) * 2, 0), half away from zero.
            return self::result($category, (string) intdiv(2 * $students + 15, 30), [], $formulaVersion);
        }

        $override = self::optionalDecimal($offering, 'lecture_semester_override', 18, 6);
        if ($override !== null) return self::result($category, $override, [], $formulaVersion);
        $weekly = self::optionalDecimal($offering, 'weekly_lecture_hours', 12, 6);
        if ($weekly === null) return self::result($category, null, ['weekly_lecture_hours'], $formulaVersion);
        return self::result($category, self::multiplyInteger($weekly, 15), [], $formulaVersion);
    }

    /**
     * Aggregate unique allocation identities. Offerings are keyed by offering ID;
     * allocations include id, offering_id, instructor_id, category, occurrence_key
     * and the calculation fields. Roster is [instructor_id => 'confirmed'|'pending'].
     */
    public static function summarize(array $offerings, array $allocations, array $roster, string $formulaVersion = self::FORMULA_VERSION): array
    {
        self::checkVersion($formulaVersion);
        $seenIds = $seenIdentity = [];
        $instructors = $courses = [];
        foreach ($roster as $instructorId => $coverage) {
            if (!in_array($coverage, ['confirmed', 'pending'], true)) throw new InvalidArgumentException('Roster coverage must be confirmed or pending.');
            $instructors[(string)$instructorId] = self::emptyAggregate($coverage);
        }
        foreach ($allocations as $allocation) {
            foreach (['id','offering_id','instructor_id','category','occurrence_key'] as $required) {
                if (!array_key_exists($required, $allocation)) throw new InvalidArgumentException('Allocation is missing identity field: '.$required);
            }
            $id = (string)$allocation['id'];
            if (isset($seenIds[$id])) throw new InvalidArgumentException('Duplicate allocation ID.');
            $seenIds[$id] = true;
            $identity = implode("\0", [(string)$allocation['offering_id'], (string)$allocation['category'], (string)$allocation['occurrence_key'], (string)$allocation['instructor_id']]);
            if (isset($seenIdentity[$identity])) throw new InvalidArgumentException('Duplicate academic allocation identity.');
            $seenIdentity[$identity] = true;
            $offeringId = (string)$allocation['offering_id'];
            if (!array_key_exists($offeringId, $offerings)) throw new InvalidArgumentException('Allocation references an unknown offering.');
            $instructorId = (string)$allocation['instructor_id'];
            if (!array_key_exists($instructorId, $instructors)) throw new InvalidArgumentException('Allocation instructor is absent from the term roster.');
            $calc = self::calculateAllocation($offerings[$offeringId], $allocation, $formulaVersion);
            if (!isset($courses[$offeringId])) $courses[$offeringId] = self::emptyAggregate('not_applicable');
            self::add($instructors[$instructorId], $calc);
            self::add($courses[$offeringId], $calc);
        }
        $total = self::emptyAggregate($instructors ? 'confirmed' : 'unavailable');
        foreach ($instructors as $record) self::combine($total, $record);
        foreach ($instructors as &$record) $record = self::finish($record);
        unset($record);
        foreach ($courses as &$record) $record = self::finish($record);
        unset($record);
        return [
            'formula_version' => $formulaVersion,
            'instructors' => $instructors,
            'courses' => $courses,
            'semester_total' => self::finish($total),
        ];
    }

    private static function emptyAggregate(string $coverageStatus): array
    {
        $hours = array_fill_keys(self::CATEGORIES, '0');
        $counts = array_fill_keys(self::CATEGORIES, 0);
        $complete = array_fill_keys(self::CATEGORIES, true);
        return ['hours'=>$hours,'counts'=>$counts,'complete'=>$complete,'coverage_status'=>$coverageStatus];
    }
    private static function add(array &$aggregate, array $calc): void
    {
        $cat = $calc['category'];
        $aggregate['counts'][$cat]++;
        if ($calc['hours'] === null) $aggregate['complete'][$cat] = false;
        else $aggregate['hours'][$cat] = self::sum($aggregate['hours'][$cat], $calc['hours']);
    }
    private static function combine(array &$total, array $part): void
    {
        foreach (self::CATEGORIES as $cat) {
            $total['hours'][$cat] = self::sum($total['hours'][$cat], $part['hours'][$cat]);
            $total['counts'][$cat] += $part['counts'][$cat];
            $total['complete'][$cat] = $total['complete'][$cat] && $part['complete'][$cat];
        }
        if ($part['coverage_status'] !== 'confirmed') $total['coverage_status'] = 'pending';
    }
    private static function finish(array $aggregate): array
    {
        $known = '0'; $knownByCategory = []; $allComplete = true; $count = 0;
        $coverageComplete = in_array($aggregate['coverage_status'], ['confirmed','not_applicable'], true);
        foreach (self::CATEGORIES as $cat) {
            $knownByCategory[$cat] = self::clean($aggregate['hours'][$cat]);
            $known = self::sum($known, $knownByCategory[$cat]);
            $aggregate['hours'][$cat] = ($aggregate['complete'][$cat] && $coverageComplete) ? $knownByCategory[$cat] : null;
            $allComplete = $allComplete && $aggregate['complete'][$cat];
            $count += $aggregate['counts'][$cat];
        }
        $aggregate['known_hours'] = self::clean($known);
        $aggregate['known_hours_by_category'] = $knownByCategory;
        $aggregate['calculation_complete'] = $allComplete;
        $aggregate['coverage_complete'] = $coverageComplete;
        $aggregate['total_hours'] = ($allComplete && $coverageComplete) ? self::clean($known) : null;
        $aggregate['activity_count'] = $count;
        $aggregate['complete'] = $allComplete; // Backward-compatible alias for calculation completeness only.
        if ($aggregate['coverage_status'] === 'unavailable') $aggregate['workload_state'] = 'coverage_unavailable';
        elseif (!$allComplete) $aggregate['workload_state'] = 'incomplete';
        elseif (!$coverageComplete) $aggregate['workload_state'] = self::compare($known, '0') > 0 ? 'partial' : 'coverage_pending';
        elseif (self::compare($known, '0') === 0) $aggregate['workload_state'] = 'confirmed_zero';
        else $aggregate['workload_state'] = 'confirmed';
        return $aggregate;
    }
    private static function result(string $category, ?string $hours, array $missing, string $version): array
    {
        return ['formula_version'=>$version,'category'=>$category,'hours'=>$hours === null ? null : self::clean($hours),'activity_count'=>1,'complete'=>$hours !== null,'missing_inputs'=>$missing];
    }
    private static function checkVersion(string $version): void
    {
        if ($version !== self::FORMULA_VERSION) throw new InvalidArgumentException('Unsupported formula version: '.$version);
    }
    private static function requireNull(array $input, string $key): void
    {
        if (($input[$key] ?? null) !== null) throw new InvalidArgumentException($key.' conflicts with lecture calculation mode.');
    }
    private static function validateRecordedFraction(array $allocation): void
    {
        if (($allocation['lecture_fraction'] ?? null) === null) return;
        $fraction = self::decimal($allocation['lecture_fraction'], 9, 8, 'lecture_fraction');
        if (self::compare($fraction, '0') < 0 || self::compare($fraction, '1') > 0) throw new InvalidArgumentException('lecture_fraction must be between 0 and 1.');
    }
    private static function optionalDecimal(array $input, string $key, int $precision, int $scale): ?string
    {
        if (!array_key_exists($key, $input) || $input[$key] === null) return null;
        return self::decimal($input[$key], $precision, $scale, $key);
    }
    private static function decimal($value, int $precision, int $scale, string $name): string
    {
        if (!is_string($value) && !is_int($value)) throw new InvalidArgumentException($name.' must be an exact decimal string or integer.');
        $raw = (string)$value;
        if (!preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]+))?$/D', $raw, $m)) throw new InvalidArgumentException($name.' must be a nonnegative decimal.');
        $frac = $m[2] ?? '';
        $whole = $m[1];
        if (strlen($frac) > $scale || strlen($whole) > $precision - $scale) throw new InvalidArgumentException($name.' exceeds its database decimal precision.');
        return self::clean($raw);
    }
    private static function clean(string $n): string
    {
        if (strpos($n, '.') !== false) $n = rtrim(rtrim($n, '0'), '.');
        if ($n === '' || $n === '-0') return '0';
        return $n;
    }
    private static function parts(string $n): array
    {
        $p = explode('.', self::clean($n), 2);
        return [$p[0], $p[1] ?? ''];
    }
    private static function align(string $a, string $b): array
    {
        [$ai,$af] = self::parts($a); [$bi,$bf] = self::parts($b); $s=max(strlen($af),strlen($bf));
        $x=ltrim($ai.str_pad($af,$s,'0'),'0') ?: '0'; $y=ltrim($bi.str_pad($bf,$s,'0'),'0') ?: '0';
        return [$x,$y,$s];
    }
    private static function sum(string $a, string $b): string
    {
        [$x,$y,$s]=self::align($a,$b); $i=strlen($x)-1; $j=strlen($y)-1; $carry=0; $out='';
        while ($i>=0 || $j>=0 || $carry) { $v=($i>=0?(int)$x[$i--]:0)+($j>=0?(int)$y[$j--]:0)+$carry; $out=($v%10).$out; $carry=intdiv($v,10); }
        return self::fromScaled($out,$s);
    }
    private static function compare(string $a, string $b): int
    {
        [$x,$y]=self::align($a,$b); return strlen($x)<=>strlen($y) ?: strcmp($x,$y);
    }
    private static function multiplyInteger(string $a, int $factor): string
    {
        [$whole,$frac]=self::parts($a); $digits=ltrim($whole.$frac,'0') ?: '0'; $carry=0; $out='';
        for ($i=strlen($digits)-1;$i>=0;$i--) { $v=(int)$digits[$i]*$factor+$carry; $out=($v%10).$out; $carry=intdiv($v,10); }
        while ($carry) { $out=($carry%10).$out; $carry=intdiv($carry,10); }
        return self::fromScaled($out,strlen($frac));
    }
    private static function multiply(string $a, string $b): string
    {
        [$ai,$af]=self::parts($a); [$bi,$bf]=self::parts($b); $x=$ai.$af; $y=$bi.$bf;
        $digits=array_fill(0,strlen($x)+strlen($y),0);
        for ($i=strlen($x)-1;$i>=0;$i--) for ($j=strlen($y)-1;$j>=0;$j--) $digits[$i+$j+1]+=(int)$x[$i]*(int)$y[$j];
        for ($k=count($digits)-1;$k>0;$k--) { $digits[$k-1]+=intdiv($digits[$k],10); $digits[$k]%=10; }
        return self::fromScaled(implode('',array_map('strval',$digits)),strlen($af)+strlen($bf));
    }
    private static function fromScaled(string $digits, int $scale): string
    {
        $digits=ltrim($digits,'0') ?: '0';
        if ($scale>0) { $digits=str_pad($digits,$scale+1,'0',STR_PAD_LEFT); $digits=substr($digits,0,-$scale).'.'.substr($digits,-$scale); }
        return self::clean($digits);
    }
}
