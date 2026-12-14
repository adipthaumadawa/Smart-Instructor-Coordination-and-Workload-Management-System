<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/ucsc/WorkloadCalculator.php';

$tests = [];
$tests['full lecture formula ignores fraction'] = static function (): void {
    $r=UcscWorkloadCalculator::calculateAllocation(['weekly_lecture_hours'=>'2','weekly_coursework_hours'=>'4','student_count'=>230],['category'=>'lecture','lecture_mode'=>'full','lecture_fraction'=>'0.3','lecture_literal_hours'=>null]);
    check($r['hours']==='90' && $r['complete'], 'expected full 90');
};
$tests['fraction lecture formula'] = static function (): void {
    $r=UcscWorkloadCalculator::calculateAllocation(['weekly_lecture_hours'=>'2'],['category'=>'lecture','lecture_mode'=>'fraction','lecture_fraction'=>'0.3','lecture_literal_hours'=>null]); check($r['hours']==='27','expected 27');
};
$tests['three-way lecture contribution split'] = static function (): void {
    $values=[]; foreach (['0.4','0.3','0.3'] as $fraction) $values[]=calc('lecture',['weekly_lecture_hours'=>'2'],['lecture_mode'=>'fraction','lecture_fraction'=>$fraction]);
    check($values===['36','27','27'] && array_reduce($values,static fn($sum,$v)=>$sum+(int)$v,0)===90,'expected 36, 27, 27 and total 90');
};
$tests['literal lecture formula'] = static function (): void { check(calc('lecture',[],['lecture_mode'=>'literal','lecture_literal_hours'=>'12.375'])==='12.375','literal precision'); };
$tests['literal explicit zero'] = static function (): void { check(calc('lecture',[],['lecture_mode'=>'literal','lecture_literal_hours'=>'0'])==='0','literal zero'); };
$tests['literal lecture missing value is incomplete'] = static function (): void { $r=UcscWorkloadCalculator::calculateAllocation([],['category'=>'lecture','lecture_mode'=>'literal']); check($r['hours']===null && in_array('lecture_literal_hours',$r['missing_inputs'],true),'missing literal is incomplete'); };
$tests['unresolved lecture is incomplete'] = static function (): void { $r=UcscWorkloadCalculator::calculateAllocation([],['category'=>'lecture','lecture_mode'=>'unresolved']); check($r['hours']===null && !$r['complete'] && in_array('lecture_mode',$r['missing_inputs'],true),'unresolved draft must be incomplete'); };
$tests['practical formula'] = static function (): void { check(calc('practical',['weekly_coursework_hours'=>'4'])==='60','practical 60'); };
$tests['tutorial formula'] = static function (): void { check(calc('tutorial',['weekly_coursework_hours'=>'4'])==='120','tutorial 120'); };
$tests['marking formula'] = static function (): void { check(calc('assignment_marking',['student_count'=>230])==='15','marking 15'); };
$tests['marking Excel boundary 7'] = static function (): void { check(calc('assignment_marking',['student_count'=>7])==='0','7 maps to zero'); };
$tests['marking Excel boundary 8'] = static function (): void { check(calc('assignment_marking',['student_count'=>8])==='1','8 maps to one'); };
$tests['lecture coordination uses G'] = static function (): void { check(calc('lecture_coordination',['weekly_lecture_hours'=>'2'])==='30','coordination 30'); };
$tests['project coordination uses G'] = static function (): void { check(calc('project_coordination',['weekly_lecture_hours'=>'2'])==='30','project coordination 30'); };
$tests['lecture intermediate override explicit zero'] = static function (): void { check(calc('lecture_coordination',['weekly_lecture_hours'=>null,'lecture_semester_override'=>'0'])==='0','zero G override'); };
$tests['coursework override feeds tutorial multiplier'] = static function (): void { check(calc('tutorial',['weekly_coursework_hours'=>'99','coursework_semester_override'=>'7.5'])==='15','override then tutorial x2'); };
$tests['marking override explicit zero'] = static function (): void { check(calc('assignment_marking',['student_count'=>25,'marking_semester_override'=>'0'])==='0','zero marking override'); };
$tests['missing weekly input is incomplete'] = static function (): void { $r=UcscWorkloadCalculator::calculateAllocation([],['category'=>'practical']); check($r['hours']===null && $r['missing_inputs']===['weekly_coursework_hours'],'missing not zero'); };
$tests['missing students is incomplete'] = static function (): void { $r=UcscWorkloadCalculator::calculateAllocation([],['category'=>'assignment_marking']); check($r['hours']===null && $r['missing_inputs']===['student_count'],'missing student count'); };
$tests['invalid negative hour rejected'] = static function (): void { expectInvalid(static fn()=>calc('practical',['weekly_coursework_hours'=>'-1'])); };
$tests['invalid fraction range rejected'] = static function (): void { expectInvalid(static fn()=>calc('lecture',['weekly_lecture_hours'=>'1'],['lecture_mode'=>'fraction','lecture_fraction'=>'1.01'])); };
$tests['fraction mode requires fraction'] = static function (): void { $r=UcscWorkloadCalculator::calculateAllocation(['weekly_lecture_hours'=>'1'],['category'=>'lecture','lecture_mode'=>'fraction']); check(!$r['complete'] && in_array('lecture_fraction',$r['missing_inputs'],true),'fraction missing remains incomplete'); };
$tests['invalid lecture mode rejected'] = static function (): void { expectInvalid(static fn()=>calc('lecture',['weekly_lecture_hours'=>'1'],['lecture_mode'=>'mystery'])); };
$tests['wrong formula version rejected'] = static function (): void { expectInvalid(static fn()=>UcscWorkloadCalculator::calculateAllocation([],['category'=>'practical'],'ucsc-v99')); };
$tests['binary float input rejected'] = static function (): void { expectInvalid(static fn()=>calc('practical',['weekly_coursework_hours'=>0.1])); };
$tests['decimal maximum precision accepted exactly'] = static function (): void { check(calc('lecture_coordination',['weekly_lecture_hours'=>'999999.999999'])==='14999999.999985','exact decimal multiplication'); };
$tests['all six formulas aggregate to 345'] = static function (): void {
    $off=[1=>['weekly_lecture_hours'=>'2','weekly_coursework_hours'=>'4','student_count'=>230]];
    $alloc=[]; foreach (['lecture'=>['lecture_mode'=>'full'],'practical'=>[],'tutorial'=>[],'assignment_marking'=>[],'lecture_coordination'=>[],'project_coordination'=>[]] as $cat=>$fields) $alloc[]=array_merge(['id'=>count($alloc)+1,'offering_id'=>1,'instructor_id'=>10,'category'=>$cat,'occurrence_key'=>$cat,'lecture_fraction'=>null,'lecture_literal_hours'=>null],$fields);
    $s=UcscWorkloadCalculator::summarize($off,$alloc,[10=>'confirmed']); check($s['semester_total']['total_hours']==='345' && $s['semester_total']['activity_count']===6,'expected total 345 / six activities');
};
$tests['multiple instructors each receive full non-lecture credit'] = static function (): void {
    $a=['id'=>1,'offering_id'=>1,'instructor_id'=>10,'category'=>'practical','occurrence_key'=>'lab-A']; $b=array_merge($a,['id'=>2,'instructor_id'=>11]);
    $s=UcscWorkloadCalculator::summarize([1=>['weekly_coursework_hours'=>'2']],[$a,$b],[10=>'confirmed',11=>'confirmed']); check($s['instructors']['10']['total_hours']==='30' && $s['instructors']['11']['total_hours']==='30','full credit per instructor');
};
$tests['distinct activity occurrences are legitimate'] = static function (): void {
    $base=['offering_id'=>1,'instructor_id'=>10,'category'=>'practical']; $a=array_merge($base,['id'=>1,'occurrence_key'=>'lab-A']); $b=array_merge($base,['id'=>2,'occurrence_key'=>'lab-B']);
    $s=UcscWorkloadCalculator::summarize([1=>['weekly_coursework_hours'=>'1']],[$a,$b],[10=>'confirmed']); check($s['instructors']['10']['total_hours']==='30' && $s['instructors']['10']['activity_count']===2,'two occurrences counted');
};
$tests['duplicate aggregation identity rejected'] = static function (): void {
    $a=['id'=>1,'offering_id'=>1,'instructor_id'=>10,'category'=>'practical','occurrence_key'=>'lab-A']; $b=array_merge($a,['id'=>2]);
    expectInvalid(static fn()=>UcscWorkloadCalculator::summarize([1=>['weekly_coursework_hours'=>'1']],[$a,$b],[10=>'confirmed']));
};
$tests['incomplete workload coverage reports unknown total'] = static function (): void {
    $s=UcscWorkloadCalculator::summarize([1=>['weekly_coursework_hours'=>null]],[['id'=>1,'offering_id'=>1,'instructor_id'=>10,'category'=>'practical','occurrence_key'=>'lab-A']],[10=>'confirmed',11=>'pending']);
    check($s['semester_total']['total_hours']===null && $s['semester_total']['known_hours']==='0' && $s['semester_total']['counts']['practical']===1,'coverage and missing allocation inputs visible');
};
$tests['incomplete category hours retain known partial amounts'] = static function (): void {
    $a=['id'=>1,'offering_id'=>1,'instructor_id'=>10,'category'=>'practical','occurrence_key'=>'a']; $b=array_merge($a,['id'=>2,'offering_id'=>2,'occurrence_key'=>'b']);
    $s=UcscWorkloadCalculator::summarize([1=>['weekly_coursework_hours'=>'1'],2=>['weekly_coursework_hours'=>null]],[$a,$b],[10=>'confirmed']);
    check($s['instructors']['10']['hours']['practical']===null && $s['instructors']['10']['known_hours_by_category']['practical']==='15' && $s['instructors']['10']['counts']['practical']===2,'partial known amount retained without presenting a complete total');
    check($s['courses']['1']['total_hours']==='15' && $s['courses']['2']['total_hours']===null,'course totals reflect completeness');
};

function calc(string $category, array $offering, array $extra=[]): ?string {
    $allocation=array_merge(['category'=>$category,'lecture_mode'=>null,'lecture_fraction'=>null,'lecture_literal_hours'=>null],$extra);
    return UcscWorkloadCalculator::calculateAllocation($offering,$allocation)['hours'];
}
function check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function expectInvalid(callable $fn): void { try { $fn(); } catch (InvalidArgumentException $e) { return; } throw new RuntimeException('Expected InvalidArgumentException.'); }
$passed=0; $failed=[];
foreach ($tests as $name=>$test) { try { $test(); $passed++; } catch (Throwable $e) { $failed[]=['test'=>$name,'error'=>$e->getMessage()]; } }
echo 'Tests: '.count($tests).'; Passed: '.$passed.'; Failed: '.count($failed).'; Skipped: 0'.PHP_EOL;
foreach ($failed as $failure) echo 'FAIL '.$failure['test'].': '.$failure['error'].PHP_EOL;
exit($failed ? 1 : 0);
