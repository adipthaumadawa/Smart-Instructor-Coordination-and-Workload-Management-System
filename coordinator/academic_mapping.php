<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/role_check.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/dashboard_ui.php';
require_once __DIR__ . '/../includes/ucsc/CoordinatorMappingRepository.php';
require_once __DIR__ . '/../includes/ucsc/CoordinatorMappingPreview.php';
require_once __DIR__ . '/../includes/ucsc/TimetableSyncRepository.php';
require_once __DIR__ . '/../includes/ucsc/TimetableSync.php';

checkRole(ROLE_COORDINATOR);
if (!canPerformAction('ucsc_mapping_write')) {
    http_response_code(403);
    exit('Access denied.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action=$_POST['mapping_action']??'';
    $fields=[];
    foreach (['term_id','revision','offering_id','requirement_id','category','occurrence_key'] as $key) {
        if (!isset($_POST[$key]) || !is_string($_POST[$key])) { http_response_code(400); exit('Invalid academic mapping request.'); }
        $fields[$key]=$_POST[$key];
    }
    if (!preg_match('/^[1-9][0-9]{0,4}$/D',$fields['revision']) || (int)$fields['revision']>65535) {
        http_response_code(400); exit('Invalid academic term revision.');
    }
    if ($action==='synchronize' && !canPerformAction('ucsc_sync_execute')) { http_response_code(403); exit('Access denied.'); }
    try {
        $sync=new UcscTimetableSync(
            new UcscTimetableSyncRepository($pdo),
            static fn():int=>(int)($_SESSION['user_id']??0),
            static function(string $capability,int $actor):bool {
                $capability=strtr($capability,['ucsc.mapping.write'=>'ucsc_mapping_write','ucsc.sync.execute'=>'ucsc_sync_execute']);
                return canPerformAction($capability) && $actor===(int)($_SESSION['user_id']??0);
            }
        );
        if ($action==='save_mapping') {
            $result=$sync->saveDraftMapping($fields['term_id'],(int)$fields['revision'],$fields['requirement_id'],$fields['offering_id'],$fields['category'],$fields['occurrence_key']);
            $_SESSION['ucsc_mapping_notice']=$result['status']==='saved'?'Draft mapping saved. Instructor allocations were not synchronized.':'This mapping was already saved; no changes were made.';
        } elseif ($action==='update_mapping') {
            $result=$sync->updateDraftMapping($fields['term_id'],(int)$fields['revision'],$fields['requirement_id'],$fields['offering_id'],$fields['category'],$fields['occurrence_key']);
            $_SESSION['ucsc_mapping_notice']=$result['status']==='updated'?'Draft mapping updated. Existing academic allocations were not changed.':'The mapping was unchanged.';
        } elseif ($action==='synchronize') {
            $result=$sync->synchronizeRequirement($fields['term_id'],(int)$fields['revision'],$fields['requirement_id'],$fields['offering_id'],$fields['category'],$fields['occurrence_key']);
            $_SESSION['ucsc_mapping_notice']=$result['status']==='review_required'?'Synchronization completed with items requiring review. No allocation was deleted.':'Explicit synchronization completed. No academic records were published.';
        } else { http_response_code(400); exit('Unsupported academic mapping action.'); }
        $query=http_build_query(['term_id'=>$fields['term_id'],'revision'=>$fields['revision']]);
        header('Location: academic_mapping.php?'.$query, true, 303); exit;
    } catch (DomainException|InvalidArgumentException|OutOfBoundsException $e) {
        $_SESSION['ucsc_mapping_notice']='The requested mapping action was not completed: '.$e->getMessage();
        $query=http_build_query(['term_id'=>$fields['term_id'],'revision'=>$fields['revision']]);
        header('Location: academic_mapping.php?'.$query, true, 303); exit;
    } catch (Throwable $e) {
        error_log('UCSC coordinator mapping write failed.');
        $_SESSION['ucsc_mapping_notice']='The mapping action failed. No success was reported; review the mapping state before retrying.';
        $query=http_build_query(['term_id'=>$fields['term_id'],'revision'=>$fields['revision']]);
        header('Location: academic_mapping.php?'.$query, true, 303); exit;
    }
}

$pageTitle='Academic Workload Mapping';
$selection=[];
foreach (['term_id','revision','offering_id','requirement_id','category','occurrence_key'] as $key) {
    if (isset($_GET[$key]) && is_string($_GET[$key])) $selection[$key]=$_GET[$key];
}
if (isset($_GET['term_key']) && is_string($_GET['term_key'])
    && preg_match('/^([1-9][0-9]*)@([1-9][0-9]*)$/D',$_GET['term_key'],$termMatch)) {
    $selection['term_id']=$termMatch[1];
    $selection['revision']=$termMatch[2];
}
$mappingData=null;
$reconciliationPreview=null;
$validationError='';
$mappingNotice=is_string($_SESSION['ucsc_mapping_notice']??null)?$_SESSION['ucsc_mapping_notice']:'';
unset($_SESSION['ucsc_mapping_notice']);
$schemaReadError=false;
try {
    $expectedSchema=defined('DB_NAME')?(string)DB_NAME:'';
    $repository=new UcscCoordinatorMappingRepository($pdo,$expectedSchema);
    $previewService=new UcscCoordinatorMappingPreview(
        $repository,
        static fn(string $capability): bool=>canPerformAction($capability),
        ROLE_COORDINATOR
    );
    $syncService=new UcscTimetableSync(
        new UcscTimetableSyncRepository($pdo),
        static fn():int=>(int)($_SESSION['user_id']??0),
        static function(string $capability,int $actor):bool {
            $capability=strtr($capability,['ucsc.mapping.write'=>'ucsc_mapping_write','ucsc.sync.execute'=>'ucsc_sync_execute']);
            return canPerformAction($capability) && $actor===(int)($_SESSION['user_id']??0);
        }
    );
    try {
        $viewSelection=$selection;
        if (($_GET['reconcile_preview']??'')==='1' || ($_GET['edit_mapping']??'')==='1') unset($viewSelection['offering_id'],$viewSelection['requirement_id'],$viewSelection['category'],$viewSelection['occurrence_key']);
        $mappingData=$previewService->load(getCurrentRoleId(),$viewSelection);
        if (($_GET['reconcile_preview']??'')==='1') {
            foreach (['term_id','revision','requirement_id','offering_id','category','occurrence_key'] as $key) {
                if (!isset($selection[$key])) throw new DomainException('Select a complete persisted mapping before opening reconciliation preview.');
            }
            $reconciliationPreview=$syncService->previewRequirementSynchronization(
                $selection['term_id'],(int)$selection['revision'],$selection['requirement_id'],$selection['offering_id'],$selection['category'],$selection['occurrence_key']);
        }
    } catch (DomainException $e) {
        $validationError=$e->getMessage();
        $termSelection=[];
        if (isset($selection['term_id'],$selection['revision'])) {
            $termSelection=['term_id'=>$selection['term_id'],'revision'=>$selection['revision']];
        }
        $mappingData=$previewService->load(getCurrentRoleId(),$termSelection);
    }
} catch (Throwable $e) {
    $schemaReadError=true;
    error_log('UCSC coordinator mapping workspace unavailable.');
}

include __DIR__ . '/../includes/header.php';
?>
<div class="page-toolbar">
    <div>
        <h1>Academic Workload Mapping</h1>
        <p>Review how an existing timetable requirement would map to a draft UCSC academic activity.</p>
    </div>
</div>
<?php if ($mappingNotice!==''): ?><div class="alert alert-info"><?= htmlspecialchars($mappingNotice,ENT_QUOTES,'UTF-8') ?></div><?php endif; ?>

<?php if ($schemaReadError || $mappingData===null): ?>
    <div class="alert alert-warning">Academic mapping is unavailable because the database schema could not be verified. No mapping or synchronization was attempted.</div>
<?php elseif (($mappingData['schema_readiness']['ready']??false)!==true): ?>
    <div class="alert alert-warning">
        <strong>Schema readiness check failed.</strong> Mapping preview, persistence, and synchronization are disabled until the required schema is verified. The legacy <code>timetable_requirements.finalized</code> column is a separate prerequisite; this page does not create or bypass it.
        <?php if (!empty($mappingData['schema_readiness']['missing'])): ?>
            <ul class="mb-0 mt-2"><?php foreach ($mappingData['schema_readiness']['missing'] as $reason): ?><li><?= htmlspecialchars((string)$reason,ENT_QUOTES,'UTF-8') ?></li><?php endforeach; ?></ul>
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="alert alert-info">
        Saving records a draft mapping only. Instructor allocation synchronization is available only through a separate explicit action. This page never publishes academic records.
    </div>
    <?php if ($validationError!==''): ?><div class="alert alert-warning"><?= htmlspecialchars($validationError,ENT_QUOTES,'UTF-8') ?></div><?php endif; ?>

    <section class="card mb-4">
        <div class="card-header"><h5 class="mb-0">Select a draft academic term</h5></div>
        <div class="card-body">
            <?php if (empty($mappingData['terms'])): ?>
                <p class="text-muted mb-0">No draft academic terms are available for review.</p>
            <?php else: ?>
                <form method="get" class="row g-2 align-items-end">
                    <div class="col-md-8">
                        <label class="form-label" for="term-id">Term revision</label>
                        <select class="form-select" id="term-id" name="term_key" required>
                            <option value="">Select a draft term</option>
                            <?php foreach ($mappingData['terms'] as $term): ?>
                                <option value="<?= htmlspecialchars((string)$term['id'].'@'.(string)$term['revision'],ENT_QUOTES,'UTF-8') ?>" <?= ($selection['term_id']??'')===(string)$term['id'] && (int)($selection['revision']??0)===(int)$term['revision']?'selected':'' ?>><?= htmlspecialchars($term['academic_year'].' — Semester '.$term['semester'].' — Revision '.$term['revision'],ENT_QUOTES,'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-auto"><button class="btn btn-outline-primary" type="submit">Load draft</button></div>
                </form>
            <?php endif; ?>
        </div>
    </section>

    <?php if ($mappingData['selected_term']!==null): ?>
        <section class="card mb-4">
            <div class="card-header"><h5 class="mb-0">Roster review — <?= htmlspecialchars($mappingData['selected_term']['academic_year'].' Semester '.$mappingData['selected_term']['semester'].' Revision '.$mappingData['selected_term']['revision'],ENT_QUOTES,'UTF-8') ?></h5></div>
            <div class="card-body">
                <?php if (empty($mappingData['roster'])): ?><p class="text-muted mb-0">No instructor roster entries exist for this draft.</p>
                <?php else: ?>
                    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Instructor</th><th>Employee identifier</th><th>Coverage status</th><th>Confirmed by</th><th>Confirmed at</th></tr></thead>
                        <tbody><?php foreach ($mappingData['roster'] as $member): ?>
                            <tr><td><?= htmlspecialchars((string)$member['full_name'],ENT_QUOTES,'UTF-8') ?></td><td><?= htmlspecialchars((string)$member['employee_id'],ENT_QUOTES,'UTF-8') ?></td><td><?= htmlspecialchars((string)$member['coverage'],ENT_QUOTES,'UTF-8') ?></td><td><?= $member['confirmed_by']===null?'—':(int)$member['confirmed_by'] ?></td><td><?= htmlspecialchars((string)($member['confirmed_at']??'—'),ENT_QUOTES,'UTF-8') ?></td></tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                <?php endif; ?>
            </div>
        </section>

        <section class="card mb-4">
            <div class="card-header"><h5 class="mb-0">Mapping preview</h5></div>
            <div class="card-body">
                <?php if (empty($mappingData['offerings']) || empty($mappingData['requirements'])): ?>
                    <p class="text-muted mb-0">A preview requires an offering and a timetable requirement with an exact matching academic year and semester.</p>
                <?php else: ?>
                    <form method="<?= ($_GET['edit_mapping']??'')==='1'?'post':'get' ?>" class="row g-3">
                        <?php if (($_GET['edit_mapping']??'')==='1'): ?><?= csrf_field() ?><?php endif; ?>
                        <input type="hidden" name="term_id" value="<?= htmlspecialchars((string)$mappingData['selected_term']['id'],ENT_QUOTES,'UTF-8') ?>">
                        <input type="hidden" name="revision" value="<?= (int)$mappingData['selected_term']['revision'] ?>">
                        <div class="col-lg-6"><label for="offering-id" class="form-label">Course offering</label><select id="offering-id" name="offering_id" class="form-select" required><option value="">Select offering</option>
                            <?php foreach ($mappingData['offerings'] as $offering): ?><option value="<?= htmlspecialchars((string)$offering['id'],ENT_QUOTES,'UTF-8') ?>" <?= ($selection['offering_id']??'')===(string)$offering['id']?'selected':'' ?>><?= htmlspecialchars(trim(($offering['course_code']??'').' — '.$offering['title'].' ['.$offering['offering_key'].']'),ENT_QUOTES,'UTF-8') ?></option><?php endforeach; ?>
                        </select></div>
                        <div class="col-lg-6"><label for="requirement-id" class="form-label">Timetable requirement</label><select id="requirement-id" name="requirement_id" class="form-select" required><option value="">Select requirement</option>
                            <?php foreach ($mappingData['requirements'] as $requirement): ?><option value="<?= (int)$requirement['id'] ?>" <?= ($selection['requirement_id']??'')===(string)$requirement['id']?'selected':'' ?>><?= htmlspecialchars('#'.$requirement['id'].' — '.$requirement['subject'].' — '.$requirement['day_of_week'].' '.$requirement['start_time'].'–'.$requirement['end_time'].' — '.(!empty($requirement['finalized'])?'finalized':'not finalized'),ENT_QUOTES,'UTF-8') ?></option><?php endforeach; ?>
                        </select></div>
                        <div class="col-lg-6"><label for="category" class="form-label">Academic activity category</label><select id="category" name="category" class="form-select" required><option value="">Select category</option>
                            <?php foreach (['lecture'=>'Lecture','practical'=>'Practical','tutorial'=>'Tutorial','assignment_marking'=>'Assignment marking','lecture_coordination'=>'Lecture coordination','project_coordination'=>'Project coordination'] as $value=>$label): ?><option value="<?= $value ?>" <?= ($selection['category']??'')===$value?'selected':'' ?>><?= $label ?></option><?php endforeach; ?>
                        </select></div>
                        <div class="col-lg-6"><label for="occurrence-key" class="form-label">Occurrence key</label><input id="occurrence-key" name="occurrence_key" class="form-control" maxlength="64" pattern="[A-Za-z0-9][A-Za-z0-9._:-]*" value="<?= htmlspecialchars($selection['occurrence_key']??'',ENT_QUOTES,'UTF-8') ?>" required><div class="form-text">Enter a stable identifier explicitly. Do not derive it from subject, date, time, or timetable slot.</div></div>
                        <div class="col-12"><button class="btn btn-primary" type="submit" <?php if (($_GET['edit_mapping']??'')==='1'): ?>name="mapping_action" value="update_mapping"<?php endif; ?>><?= ($_GET['edit_mapping']??'')==='1'?'Save draft mapping changes':'Review mapping preview' ?></button></div>
                    </form>
                <?php endif; ?>
                <?php if ($mappingData['preview']!==null): ?>
                    <div class="alert alert-success mt-4 mb-0"><strong>Preview passed.</strong> <?= htmlspecialchars($mappingData['preview']['message'],ENT_QUOTES,'UTF-8') ?><div class="mt-2">Would map requirement #<?= (int)$mappingData['preview']['requirement']['id'] ?> to <?= htmlspecialchars($mappingData['preview']['offering']['title'],ENT_QUOTES,'UTF-8') ?> / <?= htmlspecialchars($mappingData['preview']['category'],ENT_QUOTES,'UTF-8') ?> / <code><?= htmlspecialchars($mappingData['preview']['occurrence_key'],ENT_QUOTES,'UTF-8') ?></code>. Confirmed instructors: <?= count($mappingData['preview']['instructors']) ?>.</div></div>
                    <form method="post" class="mt-3">
                        <?= csrf_field() ?>
                        <?php foreach (['term_id'=>$mappingData['selected_term']['id'],'revision'=>$mappingData['selected_term']['revision'],'offering_id'=>$mappingData['preview']['offering']['id'],'requirement_id'=>$mappingData['preview']['requirement']['id'],'category'=>$mappingData['preview']['category'],'occurrence_key'=>$mappingData['preview']['occurrence_key']] as $key=>$value): ?><input type="hidden" name="<?= htmlspecialchars($key,ENT_QUOTES,'UTF-8') ?>" value="<?= htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8') ?>"><?php endforeach; ?>
                        <button class="btn btn-primary" type="submit" name="mapping_action" value="save_mapping">Save draft mapping only</button>
                    </form>
                <?php endif; ?>
            </div>
        </section>

        <section class="card mb-4">
            <div class="card-header"><h5 class="mb-0">Existing draft mappings</h5></div>
            <div class="card-body">
                <?php if (empty($mappingData['draft_mappings'])): ?><p class="text-muted mb-0">No mapped requirements exist in this draft revision.</p>
                <?php else: ?><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Requirement</th><th>Offering</th><th>Activity</th><th>Occurrence</th><th>Action</th></tr></thead><tbody>
                    <?php foreach ($mappingData['draft_mappings'] as $mapping): ?><tr><td>#<?= (int)$mapping['requirement_id'] ?></td><td><?= htmlspecialchars(($mapping['course_code']??'').' — '.$mapping['title'],ENT_QUOTES,'UTF-8') ?></td><td><?= htmlspecialchars((string)$mapping['category'],ENT_QUOTES,'UTF-8') ?></td><td><code><?= htmlspecialchars((string)$mapping['occurrence_key'],ENT_QUOTES,'UTF-8') ?></code></td><td><form method="get" class="d-inline-block me-1">
                        <?php foreach (['term_id'=>$mappingData['selected_term']['id'],'revision'=>$mappingData['selected_term']['revision'],'requirement_id'=>$mapping['requirement_id'],'offering_id'=>$mapping['offering_id'],'category'=>$mapping['category'],'occurrence_key'=>$mapping['occurrence_key']] as $key=>$value): ?><input type="hidden" name="<?= htmlspecialchars($key,ENT_QUOTES,'UTF-8') ?>" value="<?= htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8') ?>"><?php endforeach; ?><button class="btn btn-sm btn-outline-secondary" type="submit" name="edit_mapping" value="1">Edit draft mapping</button></form><form method="get" class="d-inline-block me-1">
                        <?php foreach (['term_id'=>$mappingData['selected_term']['id'],'revision'=>$mappingData['selected_term']['revision'],'requirement_id'=>$mapping['requirement_id'],'offering_id'=>$mapping['offering_id'],'category'=>$mapping['category'],'occurrence_key'=>$mapping['occurrence_key']] as $key=>$value): ?><input type="hidden" name="<?= htmlspecialchars($key,ENT_QUOTES,'UTF-8') ?>" value="<?= htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8') ?>"><?php endforeach; ?>
                        <button class="btn btn-sm btn-outline-secondary" type="submit" name="reconcile_preview" value="1">Preview reconciliation</button></form><form method="post" class="d-inline-block" onsubmit="return confirm('Synchronize this draft mapping with the current timetable instructor assignments? This will not publish academic records.');">
                        <?= csrf_field() ?>
                        <?php foreach (['term_id'=>$mappingData['selected_term']['id'],'revision'=>$mappingData['selected_term']['revision'],'offering_id'=>$mapping['offering_id'],'requirement_id'=>$mapping['requirement_id'],'category'=>$mapping['category'],'occurrence_key'=>$mapping['occurrence_key']] as $key=>$value): ?><input type="hidden" name="<?= htmlspecialchars($key,ENT_QUOTES,'UTF-8') ?>" value="<?= htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8') ?>"><?php endforeach; ?>
                        <button class="btn btn-sm btn-outline-primary" type="submit" name="mapping_action" value="synchronize">Synchronize explicitly</button></form></td></tr><?php endforeach; ?>
                </tbody></table></div><?php endif; ?>
            </div>
        </section>
        <?php if ($reconciliationPreview!==null): ?><section class="card mb-4"><div class="card-header"><h5 class="mb-0">Synchronization reconciliation preview</h5></div><div class="card-body"><p>This is a read-only preview for requirement #<?= (int)$reconciliationPreview['requirement_id'] ?>. Pending instructor IDs: <?= count($reconciliationPreview['pending_instructor_ids']) ?>. Proposed allocations: <?= count($reconciliationPreview['would_create_allocations']) ?>. Additional support links: <?= count($reconciliationPreview['would_add_support']) ?>. Support releases: <?= count($reconciliationPreview['would_release_support']) ?>. Protected existing allocations: <?= count($reconciliationPreview['protected_allocations']) ?>.</p><p class="mb-0">Academic allocation deletions: 0. Publication: not performed.</p></div></section><?php endif; ?>
        <?php if (!empty($mappingData['mapping_history'])): ?><section class="card mb-4"><div class="card-header"><h5 class="mb-0">Mapping history</h5></div><div class="card-body"><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Time</th><th>Requirement</th><th>Action</th><th>Actor ID</th><th>Reason</th></tr></thead><tbody><?php foreach ($mappingData['mapping_history'] as $event): ?><tr><td><?= htmlspecialchars((string)$event['occurred_at'],ENT_QUOTES,'UTF-8') ?></td><td>#<?= (int)$event['requirement_id'] ?></td><td><?= htmlspecialchars((string)$event['action'],ENT_QUOTES,'UTF-8') ?></td><td><?= $event['actor_user_id']===null?'—':(int)$event['actor_user_id'] ?></td><td><?= htmlspecialchars((string)($event['reason']??''),ENT_QUOTES,'UTF-8') ?></td></tr><?php endforeach; ?></tbody></table></div></div></section><?php endif; ?>
    <?php endif; ?>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
