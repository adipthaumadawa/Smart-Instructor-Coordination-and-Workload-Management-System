<?php
declare(strict_types=1);
require_once __DIR__.'/../config/config.php';
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/role_check.php';
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/../includes/ucsc/WorkloadService.php';
require_once __DIR__.'/../includes/ucsc/CoordinatorMappingRepository.php';
checkRole(str_contains((string)($_SERVER['SCRIPT_NAME']??''),'/director/')?ROLE_DIRECTOR:ROLE_CHIEF_COORDINATOR);
if (!canPerformAction('ucsc_view_workload_distribution')) { http_response_code(403); exit('Access denied.'); }
$service=new UcscWorkloadService(new UcscWorkloadRepository($pdo));
$terms=[]; $selected=null; $result=null; $error=''; $auditRows=[];
try {
    $terms=$service->listPublishedTerms();
    if (isset($_GET['term']) && is_string($_GET['term']) && preg_match('/^([1-9][0-9]*)@([1-9][0-9]*)$/D',$_GET['term'],$m)) {
        $selectedId=$m[1]; $revision=(int)$m[2];
        foreach ($terms as $term) if ($term['id']===$selectedId && $term['revision']===$revision) { $selected=$term; break; }
        if ($selected===null) throw new OutOfBoundsException('Choose an available published term revision.');
        $result=$service->getPublishedSemesterDistribution($selected['academic_year'],$selected['semester'],$selected['revision']);
        if ($result===null || $result['term']['id']!==$selected['id']) throw new OutOfBoundsException('The selected published revision is no longer available.');
        $stmt=$pdo->prepare('SELECT i.id,u.full_name FROM ucsc_term_roster r JOIN instructors i ON i.id=r.instructor_id JOIN users u ON u.id=i.user_id WHERE r.term_id=? ORDER BY u.full_name,i.id');
        $stmt->execute([$selected['id']]); $names=[]; foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $names[(string)$row['id']]=$row['full_name'];
        if (canPerformAction('ucsc_mapping_review')) {
            $auditRows=(new UcscCoordinatorMappingRepository($pdo,defined('DB_NAME')?(string)DB_NAME:''))->listMappingHistory($selected['id'],$selected['revision']);
        }
    }
} catch (Throwable $e) { $error='Academic workload data is unavailable or the selected published revision could not be verified.'; error_log('UCSC aggregate workload view unavailable.'); }
$pageTitle='UCSC Academic Workload'; include __DIR__.'/../includes/header.php';
?>
<div class="page-toolbar"><div><h1>UCSC Academic Workload</h1><p>Published semester workload distribution. Operational weekly capacity and scheduling hours remain separate.</p></div></div>
<?php if ($error!==''): ?><div class="alert alert-warning"><?= htmlspecialchars($error,ENT_QUOTES,'UTF-8') ?></div><?php endif; ?>
<section class="card mb-4"><div class="card-body"><form method="get" class="row g-2 align-items-end"><div class="col-md-8"><label class="form-label" for="term">Published term revision</label><select class="form-select" name="term" id="term" required><option value="">Select an exact published revision</option><?php foreach ($terms as $term): $key=$term['id'].'@'.$term['revision']; ?><option value="<?= htmlspecialchars($key,ENT_QUOTES,'UTF-8') ?>" <?= isset($selected)&&$key===$selected['id'].'@'.$selected['revision']?'selected':'' ?>><?= htmlspecialchars($term['academic_year'].' — Semester '.$term['semester'].' — Revision '.$term['revision'],ENT_QUOTES,'UTF-8') ?></option><?php endforeach; ?></select></div><div class="col-auto"><button class="btn btn-primary">View distribution</button></div></form></div></section>
<?php if ($selected && $result): $dist=$result['distribution']; ?><div class="alert alert-info">Exact published revision selected. Formula version: <?= htmlspecialchars($result['term']['formula_version'],ENT_QUOTES,'UTF-8') ?>. This view does not publish or modify records.</div><div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><tr><th>Instructor</th><th>Coverage</th><th>Known partial hours</th><th>Confirmed total</th><th>Activities</th></tr></thead><tbody><?php foreach ($dist['instructors'] as $id=>$work): ?><tr><td><?= htmlspecialchars((string)($names[(string)$id]??'Instructor #'.$id),ENT_QUOTES,'UTF-8') ?></td><td><?= htmlspecialchars((string)$work['workload_state'],ENT_QUOTES,'UTF-8') ?></td><td><?= htmlspecialchars((string)$work['known_hours'],ENT_QUOTES,'UTF-8') ?> hrs</td><td><?= $work['total_hours']===null?'Unavailable':htmlspecialchars((string)$work['total_hours'],ENT_QUOTES,'UTF-8').' hrs' ?></td><td><?= (int)$work['activity_count'] ?></td></tr><?php endforeach; ?><?php if (!$dist['instructors']): ?><tr><td colspan="5" class="text-muted">No roster coverage is available for this published revision.</td></tr><?php endif; ?></tbody></table></div></div><?php endif; ?>
<?php if ($selected && $auditRows && canPerformAction('ucsc_mapping_review')): ?><section class="card mt-4"><div class="card-header"><h5 class="mb-0">Academic mapping and timetable divergence history</h5></div><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Time</th><th>Requirement</th><th>Event</th><th>Reason and values</th><th>Actor</th></tr></thead><tbody><?php foreach ($auditRows as $event): ?><tr><td><?= htmlspecialchars((string)$event['occurred_at'],ENT_QUOTES,'UTF-8') ?></td><td><?= (int)$event['requirement_id'] ?></td><td><?= htmlspecialchars((string)$event['action'],ENT_QUOTES,'UTF-8') ?></td><td><?= htmlspecialchars((string)($event['reason']??'—'),ENT_QUOTES,'UTF-8') ?><details><summary>Before / after</summary><code><?= htmlspecialchars((string)($event['before_values']??'null'),ENT_QUOTES,'UTF-8') ?></code><br><code><?= htmlspecialchars((string)($event['after_values']??'null'),ENT_QUOTES,'UTF-8') ?></code></details></td><td><?= $event['actor_user_id']===null?'—':(int)$event['actor_user_id'] ?></td></tr><?php endforeach; ?></tbody></table></div></section><?php endif; ?>
<?php include __DIR__.'/../includes/footer.php'; ?>
