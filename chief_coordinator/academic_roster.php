<?php
declare(strict_types=1);
require_once __DIR__.'/../config/config.php'; require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/auth.php'; require_once __DIR__.'/../includes/role_check.php';
require_once __DIR__.'/../includes/functions.php'; require_once __DIR__.'/../includes/ucsc/CoordinatorMappingRepository.php';
require_once __DIR__.'/../includes/ucsc/TimetableSyncRepository.php'; require_once __DIR__.'/../includes/ucsc/TimetableSync.php';
checkRole(ROLE_CHIEF_COORDINATOR);
if (!canPerformAction('ucsc_roster_confirm') || !canPerformAction('ucsc_mapping_review')) { http_response_code(403); exit('Access denied.'); }
$repo=new UcscCoordinatorMappingRepository($pdo,defined('DB_NAME')?(string)DB_NAME:'');
$notice='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    csrf_verify();
    $termId=is_string($_POST['term_id']??null)?$_POST['term_id']:'';
    $revision=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT);
    $instructorId=filter_var($_POST['instructor_id']??null,FILTER_VALIDATE_INT);
    if (!preg_match('/^[1-9][0-9]*$/D',$termId) || $revision===false || $revision<1 || $instructorId===false || $instructorId<1) { http_response_code(400); exit('Invalid roster action.'); }
    try {
        $sync=new UcscTimetableSync(new UcscTimetableSyncRepository($pdo),static fn():int=>(int)($_SESSION['user_id']??0),static fn(string $cap,int $actor):bool=>canPerformAction(strtr($cap,['ucsc.roster.confirm'=>'ucsc_roster_confirm'])) && $actor===(int)($_SESSION['user_id']??0));
        $r=$sync->confirmRosterMember($termId,(int)$revision,(int)$instructorId);
        $_SESSION['ucsc_roster_notice']=$r['status']==='confirmed'?'Instructor roster coverage confirmed for this draft revision.':'Roster coverage was already confirmed.';
    } catch (Throwable $e) { $_SESSION['ucsc_roster_notice']='Roster confirmation was not completed. Refresh and review the draft roster.'; error_log('UCSC roster confirmation failed.'); }
    header('Location: academic_roster.php?term_key='.rawurlencode($termId.'@'.$revision),true,303); exit;
}
$notice=is_string($_SESSION['ucsc_roster_notice']??null)?$_SESSION['ucsc_roster_notice']:''; unset($_SESSION['ucsc_roster_notice']);
$terms=[]; $selected=null; $roster=[]; $unavailable=false;
try {
    $data=$repo->schemaReadiness(); if (!$data['ready']) throw new RuntimeException('schema unavailable');
    $terms=$repo->listDraftTerms();
    if (isset($_GET['term_key']) && is_string($_GET['term_key']) && preg_match('/^([1-9][0-9]*)@([1-9][0-9]*)$/D',$_GET['term_key'],$m)) {
        foreach ($terms as $term) if ((string)$term['id']===$m[1] && (int)$term['revision']===(int)$m[2]) { $selected=$term; break; }
        if ($selected) $roster=$repo->listTermRoster((string)$selected['id']);
    }
} catch (Throwable $e) { $unavailable=true; error_log('UCSC roster review unavailable.'); }
$pageTitle='Academic Roster Confirmation'; include __DIR__.'/../includes/header.php';
?>
<div class="page-toolbar"><div><h1>Academic Roster Confirmation</h1><p>Review roster membership and explicitly confirm instructor coverage for a draft term. Confirmation does not publish workload.</p></div></div>
<?php if ($notice!==''): ?><div class="alert alert-info"><?= htmlspecialchars($notice,ENT_QUOTES,'UTF-8') ?></div><?php endif; ?>
<?php if ($unavailable): ?><div class="alert alert-warning">Roster review is unavailable because required academic schema could not be verified. No changes were made.</div><?php else: ?><section class="card mb-4"><div class="card-body"><form method="get" class="row g-2 align-items-end"><div class="col-md-8"><label class="form-label" for="term">Draft revision</label><select class="form-select" id="term" name="term_key" required><option value="">Select a draft revision</option><?php foreach ($terms as $term): $key=$term['id'].'@'.$term['revision']; ?><option value="<?= htmlspecialchars($key,ENT_QUOTES,'UTF-8') ?>" <?= isset($selected)&&$key===$selected['id'].'@'.$selected['revision']?'selected':'' ?>><?= htmlspecialchars($term['academic_year'].' — Semester '.$term['semester'].' — Revision '.$term['revision'],ENT_QUOTES,'UTF-8') ?></option><?php endforeach; ?></select></div><div class="col-auto"><button class="btn btn-primary">Load roster</button></div></form></div></section>
<?php if ($selected): ?><div class="alert alert-warning">Only existing pending roster entries can be confirmed. No instructor is added automatically. Published revisions are immutable.</div><div class="card"><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>Instructor</th><th>Employee identifier</th><th>Coverage</th><th>Confirmation</th><th>Action</th></tr></thead><tbody><?php foreach ($roster as $member): ?><tr><td><?= htmlspecialchars((string)$member['full_name'],ENT_QUOTES,'UTF-8') ?></td><td><?= htmlspecialchars((string)$member['employee_id'],ENT_QUOTES,'UTF-8') ?></td><td><?= htmlspecialchars((string)$member['coverage'],ENT_QUOTES,'UTF-8') ?></td><td><?= htmlspecialchars((string)($member['confirmed_at']??'—'),ENT_QUOTES,'UTF-8') ?></td><td><?php if ($member['coverage']==='pending'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="term_id" value="<?= htmlspecialchars((string)$selected['id'],ENT_QUOTES,'UTF-8') ?>"><input type="hidden" name="revision" value="<?= (int)$selected['revision'] ?>"><input type="hidden" name="instructor_id" value="<?= (int)$member['instructor_id'] ?>"><button class="btn btn-sm btn-outline-primary" type="submit">Confirm roster</button></form><?php else: ?>Confirmed<?php endif; ?></td></tr><?php endforeach; ?><?php if (!$roster): ?><tr><td colspan="5" class="text-muted">No instructor roster entries exist for this draft.</td></tr><?php endif; ?></tbody></table></div></div><?php endif; ?><?php endif; ?>
<?php include __DIR__.'/../includes/footer.php'; ?>
