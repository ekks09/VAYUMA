<?php
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/admin.php';
require_once __DIR__ . '/includes/account_admin.php';
require_once __DIR__ . '/includes/csrf.php';
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true || !vayuma_admin_panel_access()) {
    http_response_code(403); exit('Administrator access is not enabled for this account.');
}
function av_h($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
$allowedRoles=['all','government_officer','extension_officer','veterinary_officer','financial_institution','transport_provider','cooperative','ngo_partner','insurance_provider','manufacturer','buyer','input_supplier','warehouse_provider','agricultural_service_provider','strategic_partner','researcher'];
// The three tabs own status selection; legacy ?status=all links land on Pending.
$tabs=['pending'=>'Pending','verified'=>'Approved','rejected'=>'Rejected'];
$status=(string)($_GET['status']??'pending'); if(!isset($tabs[$status]))$status='pending';
$role=$_GET['role']??'all'; if(!in_array($role,$allowedRoles,true))$role='all';
$q=trim((string)($_GET['q']??''));

// Shared filters (role + search) apply to BOTH the tab counts and the list.
$filters=[];$filterTypes='';$filterParams=[];
if($role!=='all'){$filters[]='sp.role=?';$filterTypes.='s';$filterParams[]=$role;}
if($q!==''){$filters[]='(sp.organization_name LIKE ? OR sp.registration_number LIKE ? OR sp.county LIKE ? OR u.full_name LIKE ? OR u.email LIKE ?)';$filterTypes.='sssss';$like='%'.$q.'%';array_push($filterParams,$like,$like,$like,$like,$like);}
$filterSql=$filters?' WHERE '.implode(' AND ',$filters):'';

$counts=['pending'=>0,'verified'=>0,'rejected'=>0];
$cntStmt=$conn->prepare("SELECT sp.verification_status, COUNT(*) AS n FROM stakeholder_profiles sp INNER JOIN users u ON u.id=sp.user_id{$filterSql} GROUP BY sp.verification_status");
if($cntStmt){ if($filterTypes!==''){$cntStmt->bind_param($filterTypes,...$filterParams);} $cntStmt->execute();$cntRes=$cntStmt->get_result(); while($c=$cntRes->fetch_assoc()){ $counts[(string)$c['verification_status']]=(int)$c['n']; } $cntStmt->close(); }

$where=$filters?array_merge($filters,['sp.verification_status=?']):['sp.verification_status=?'];
$types=$filterTypes.'s';$params=array_merge($filterParams,[$status]);
// Phase 6/7: bound the listing — the queue shows the most recently updated
// N applications (the tab counts above stay exact via GROUP BY).
$vfLimit = 100;
$sql="SELECT sp.id AS profile_id,sp.user_id,sp.role,sp.organization_name,sp.organization_type,sp.county,sp.location,sp.contact_phone,sp.service_focus,sp.description,sp.license_number,sp.registration_number,sp.verification_status,sp.created_at,sp.updated_at,u.full_name,u.email FROM stakeholder_profiles sp INNER JOIN users u ON u.id=sp.user_id WHERE ".implode(' AND ',$where)." ORDER BY sp.updated_at DESC, sp.id DESC LIMIT {$vfLimit}";
$stmt=$conn->prepare($sql); if(!$stmt){http_response_code(500);exit('Unable to load verification records.');}
$stmt->bind_param($types,...$params); $stmt->execute();$rows=$stmt->get_result();

// Review history for exactly the profiles on screen (one query).
$profileIds=[]; $pendingRows=[];
while($r=$rows->fetch_assoc()){$profileIds[]=(int)$r['profile_id'];$pendingRows[]=$r;}
$historyByProfile=[];
if($profileIds){
    $in=implode(',',array_fill(0,count($profileIds),'?'));
    $hTypes=str_repeat('i',count($profileIds));
    $hist=$conn->prepare("SELECT l.stakeholder_profile_id,l.old_status,l.new_status,l.decision_note,l.created_at,ua.full_name AS admin_name FROM stakeholder_verification_logs l LEFT JOIN users ua ON ua.id=l.admin_user_id WHERE l.stakeholder_profile_id IN ($in) ORDER BY l.id DESC");
    if($hist){ $hist->bind_param($hTypes,...$profileIds); $hist->execute(); $hRes=$hist->get_result(); while($lh=$hRes->fetch_assoc()){ $historyByProfile[(int)$lh['stakeholder_profile_id']][]=$lh; } $hist->close(); }
}

// Server-reported outcome (Post/Redirect/Get): the page only ever shows what
// the decision endpoint actually did.
$banner=null;
$errCode=(string)($_GET['err']??'');
$missingRaw=(string)($_GET['missing']??'');
if($errCode!==''){
    $errMap=[
        '400'=>['error','The decision request was invalid. Refresh the page and try again.'],
        '403'=>['error','You do not have permission to make verification decisions.'],
        '404'=>['error','That stakeholder application no longer exists.'],
        '409'=>['conflict',(string)($_GET['err_msg']??'')!=''?'' :'This transition is not allowed. Rejected applications must return to Pending for reconsideration first, so every cross-status review is recorded.'],
        '422'=>['error','The application is not eligible for approval yet.'],
        '500'=>['error','The decision could not be saved. Nothing was changed — please try again.'],
    ];
    $entry=$errMap[$errCode]??['error','The decision could not be saved. Please try again.'];
    $detail=$missingRaw!==''?str_replace(',',' · ',preg_replace('/[^a-z_,]/','',$missingRaw)):'';
    $banner=['kind'=>$entry[0],'text'=>$entry[1].($detail!==''?' Missing: '.$detail.'.':'')];
}elseif(isset($_GET['updated'])&&$_GET['updated']==='1'){
    $banner=['kind'=>'ok','text'=>'Decision saved. The status below reflects the stored database state'.(isset($_GET['noop'])&&$_GET['noop']==='1'?' (no change was needed)':'').'.'];
}elseif(isset($_GET['updated'])&&$_GET['updated']==='0'){
    $banner=['kind'=>'info','text'=>'No status change was applied — the application already holds that status.'];
}

$roleLabels=['government_officer'=>'Government Officer','extension_officer'=>'Extension Officer','veterinary_officer'=>'Veterinary Officer','financial_institution'=>'Financial Institution','transport_provider'=>'Transport Provider','cooperative'=>'Cooperative','ngo_partner'=>'NGO Partner','insurance_provider'=>'Insurance Provider','manufacturer'=>'Manufacturer','buyer'=>'Buyer','input_supplier'=>'Input Supplier','warehouse_provider'=>'Warehouse Provider','agricultural_service_provider'=>'Agricultural Service Provider','strategic_partner'=>'Strategic Partner','researcher'=>'Researcher'];
function av_eligibility($p): array {
    $missing=[];
    if(trim((string)($p['organization_name']??''))==='')$missing[]='organisation name';
    if(trim((string)($p['county']??''))==='')$missing[]='county';
    if(trim((string)($p['contact_phone']??''))==='')$missing[]='contact phone';
    if(trim((string)($p['registration_number']??''))===''&&trim((string)($p['license_number']??''))==='')$missing[]='registration or licence number';
    return $missing;
}
?><!doctype html><html lang="en"><head><?php require __DIR__ . '/includes/pwa.php'; ?><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content"><title>Stakeholder Verification | VAYUMA TRIX</title><link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="frontend/css/components.css">
<link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
<link rel="stylesheet" href="frontend/css/layout.css">
<link rel="stylesheet" href="frontend/css/pages.css">
<style>
/* Phase 2 (2026-12-19): Verification Centre rebuild — contrast-first.
   All text pairs meet WCAG AA on their backgrounds; disabled controls stay
   visibly disabled (never white-on-white); tabs are real server links. */
:root{ --vf-ink:#16211c; --vf-muted:#46554c; --vf-line:#c9d6cd; --vf-surface:#ffffff; --vf-soft:#f2f7f3; --vf-brand:#0f7a52; --vf-brand-ink:#0b5c3e; --vf-pending-bg:#fff4d6; --vf-pending-ink:#6b4c00; --vf-ok-bg:#d9f5e7; --vf-ok-ink:#0b5c3e; --vf-rej-bg:#fde3e3; --vf-rej-ink:#8f1d1d; }
.va-dash-sidebar { width: 260px; background: var(--vf-surface); border-right: 1px solid var(--vf-line); position: fixed; left: 0; top: 0; bottom: 0; padding: var(--va-space-5); overflow-y: auto; z-index: 100; }
.va-dash-sidebar--logo { padding: 0 var(--va-space-4) var(--va-space-6); }
.va-dash-sidebar--logo h1 { color: var(--vf-brand-ink); font-size: var(--va-font-size-xl); font-weight: var(--va-font-weight-bold); letter-spacing: 0.05em; margin: 0; }
.va-dash-sidebar--logo p { color: var(--vf-muted); font-size: var(--va-font-size-xs); letter-spacing: 0.05em; margin-top: var(--va-space-1); }
.va-dash-main { margin-left: 260px; padding: var(--va-space-6); }
.vf-head h1 { color: var(--vf-ink); font-size: clamp(24px, 4vw, 34px); margin: 0 0 6px; }
.vf-head p { color: var(--vf-muted); font-size: 15px; line-height: 1.55; max-width: 72ch; margin: 0 0 var(--va-space-4); }
.vf-banner { display:flex; gap:10px; align-items:flex-start; padding: 12px 16px; border-radius: 10px; margin: 0 0 18px; font-size: 14px; line-height:1.5; border: 1px solid transparent; }
.vf-banner.ok { background: var(--vf-ok-bg); color: var(--vf-ok-ink); border-color:#9ed9bd; }
.vf-banner.error { background: var(--vf-rej-bg); color: var(--vf-rej-ink); border-color:#f0b4b4; }
.vf-banner.conflict { background: var(--vf-pending-bg); color: var(--vf-pending-ink); border-color:#e8cf8f; }
.vf-banner.info { background: var(--vf-soft); color: var(--vf-muted); border-color: var(--vf-line); }
.vf-tabs { display:flex; gap:8px; flex-wrap:wrap; margin: 0 0 16px; }
.vf-tab { display:inline-flex; align-items:center; gap:8px; padding: 10px 18px; min-height:44px; border-radius: 999px; border:1px solid var(--vf-line); background: var(--vf-surface); color: var(--vf-ink); text-decoration:none; font-size:14px; font-weight:600; }
.vf-tab:hover { border-color: var(--vf-brand); color: var(--vf-brand-ink); }
.vf-tab[aria-current="page"] { background: var(--vf-brand); border-color: var(--vf-brand); color:#ffffff; }
.vf-tab .vf-count { display:inline-flex; min-width:24px; height:24px; align-items:center; justify-content:center; padding:0 7px; border-radius:999px; background: rgba(0,0,0,.08); font-size:12px; font-weight:700; }
.vf-tab[aria-current="page"] .vf-count { background: rgba(255,255,255,.25); color:#ffffff; }
.vf-trunc { margin: -6px 0 14px; font-size: 13px; color: var(--vf-muted); }
.vf-filters { display:flex; gap:10px; flex-wrap:wrap; align-items:center; background: var(--vf-soft); border:1px solid var(--vf-line); border-radius:12px; padding:12px; margin: 0 0 18px; }
.vf-filters select,.vf-filters input[type=search] { min-height:44px; padding:8px 12px; border:1px solid var(--vf-line); border-radius:8px; background:#fff; color:var(--vf-ink); font-size:14px; }
.vf-filters input[type=search]{ flex:1; min-width:200px; }
.vf-btn { min-height:44px; padding:10px 16px; border-radius:8px; border:1px solid transparent; font-size:14px; font-weight:600; cursor:pointer; }
.vf-btn--primary { background: var(--vf-brand); color:#fff; border-color: var(--vf-brand); }
.vf-btn--primary:hover { background: var(--vf-brand-ink); }
.vf-btn--reject { background:#fff; color: var(--vf-rej-ink); border-color:#d98686; }
.vf-btn--reject:hover { background: var(--vf-rej-bg); }
.vf-btn--muted { background:#fff; color: var(--vf-muted); border-color: var(--vf-line); }
.vf-btn[disabled]{ opacity:.6; cursor:not-allowed; border-style:dashed; background:#eef2ef; color:#5c6a61; }
.vf-card { background: var(--vf-surface); border:1px solid var(--vf-line); border-radius:14px; padding:18px; margin:0 0 16px; }
.vf-card__head { display:flex; justify-content:space-between; gap:12px; align-items:flex-start; flex-wrap:wrap; }
.vf-card__head h2 { margin:0 0 4px; font-size:18px; color:var(--vf-ink); }
.vf-card__who { color: var(--vf-muted); font-size:14px; }
.vf-badge { display:inline-block; padding:5px 12px; border-radius:999px; font-size:12px; font-weight:700; letter-spacing:.03em; }
.vf-badge.pending { background: var(--vf-pending-bg); color: var(--vf-pending-ink); border:1px solid #e8cf8f; }
.vf-badge.verified { background: var(--vf-ok-bg); color: var(--vf-ok-ink); border:1px solid #9ed9bd; }
.vf-badge.rejected { background: var(--vf-rej-bg); color: var(--vf-rej-ink); border:1px solid #f0b4b4; }
.vf-grid { display:grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap:10px 18px; margin:14px 0; }
.vf-field b { display:block; font-size:12px; text-transform:uppercase; letter-spacing:.06em; color: var(--vf-muted); margin-bottom:3px; }
.vf-field span { color: var(--vf-ink); font-size:14px; word-break:break-word; }
.vf-docs { background: var(--vf-soft); border:1px dashed var(--vf-line); border-radius:10px; padding:12px 14px; margin: 0 0 14px; }
.vf-docs h3 { margin:0 0 8px; font-size:13px; text-transform:uppercase; letter-spacing:.06em; color: var(--vf-muted); }
.vf-elig { display:inline-flex; gap:6px; align-items:center; font-size:13px; font-weight:600; padding:4px 10px; border-radius:999px; margin-bottom:10px; }
.vf-elig.ok { background: var(--vf-ok-bg); color: var(--vf-ok-ink); }
.vf-elig.miss { background: var(--vf-pending-bg); color: var(--vf-pending-ink); }
.vf-desc { color: var(--vf-ink); font-size:14px; line-height:1.55; margin: 0 0 14px; }
.vf-actions { display:flex; gap:10px; flex-wrap:wrap; align-items:center; }
.vf-actions input[type=text] { flex:1; min-width:220px; min-height:44px; padding:10px 12px; border:1px solid var(--vf-line); border-radius:8px; font-size:14px; color:var(--vf-ink); background:#fff; }
.vf-hint { color: var(--vf-muted); font-size:13px; line-height:1.5; margin:10px 0 0; }
.vf-history { margin-top:14px; border-top:1px solid var(--vf-line); padding-top:12px; }
.vf-history h3 { margin:0 0 8px; font-size:13px; text-transform:uppercase; letter-spacing:.06em; color: var(--vf-muted); }
.vf-history ul { list-style:none; margin:0; padding:0; }
.vf-history li { font-size:13px; color: var(--vf-ink); padding:6px 0; border-bottom:1px solid #e7eee9; }
.vf-history li:last-child{ border-bottom:none; }
.vf-history .vh-when { color: var(--vf-muted); }
.vf-empty { background: var(--vf-soft); border:1px solid var(--vf-line); border-radius:12px; padding:26px; text-align:center; color: var(--vf-muted); font-size:15px; }
.vf-note { color: var(--vf-muted); font-size:13px; margin: 0 0 16px; }
@media (max-width: 800px) { .va-dash-sidebar { width: 220px; } .va-dash-main { margin-left: 220px; } }
@media (max-width: 650px) { .va-dash-sidebar { display:none; } .va-dash-main { margin-left: 0; width: 100%; padding: var(--va-space-4); } .vf-actions { flex-direction: column; align-items: stretch; } .vf-actions .vf-btn { width:100%; } }
</style></head><body class="va-admin-surface"><main class="wrap"><?php require __DIR__ . '/includes/workspace_back.php'; ?><header class="top"><h2 style="color:#0b5c3e">VAYUMA · Verification Centre</h2><?php require __DIR__ . '/includes/admin_crumb.php'; ?></header>
<section class="vf-head">
<h1>Stakeholder Verification</h1>
<p>Review stakeholder applications before granting verified status. Approve only complete applications from <strong>Pending</strong>; reject with a written reason; return rejected applications to Pending for reconsideration. Every decision is locked, audited with reviewer and timestamp, and notified to the applicant — verified privileges are granted by this server-side status alone, never by profile fields.</p>
</section>
<?php if($banner):?><div class="vf-banner <?=av_h($banner['kind'])?>" role="status"><?=av_h($banner['text'])?></div><?php endif;?>
<nav class="vf-tabs" aria-label="Verification status tabs">
<?php foreach($tabs as $key=>$label):?><a class="vf-tab" href="admin_verification.php?status=<?=av_h($key)?>&role=<?=av_h($role)?>&q=<?=av_h($q)?>" <?=$status===$key?'aria-current="page"':''?>><?=av_h($label)?><span class="vf-count"><?=$counts[$key]?></span></a><?php endforeach;?>
</nav>
<?php if (count($pendingRows) >= $vfLimit): ?><p class="vf-trunc" role="status">Showing the <?= (int)$vfLimit ?> most recently updated applications<?= ($q !== '' || $role !== 'all') ? ' for this filter' : '' ?> — narrow the queue with search or filters.</p><?php endif; ?>
<section class="vf-filters"><form method="get" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;width:100%"><input type="hidden" name="status" value="<?=av_h($status)?>">
<select name="role"><option value="all">All stakeholder roles</option><?php foreach($roleLabels as $key=>$label):?><option value="<?=av_h($key)?>" <?=$role===$key?'selected':''?>><?=av_h($label)?></option><?php endforeach;?></select>
<input type="search" name="q" value="<?=av_h($q)?>" placeholder="Search organisation, officer, county, email…">
<button class="vf-btn vf-btn--primary" type="submit">Apply filters</button>
<a class="vf-btn vf-btn--muted" href="admin_verification.php?status=<?=av_h($status)?>" style="text-decoration:none;display:inline-flex;align-items:center">Clear</a>
</form></section>
<p class="vf-note">Counts reflect the current role and search filters. Approve is enabled only for Pending applications; Rejected applications must return to Pending first so the reconsideration is recorded in the review history.</p>
<?php if(!$pendingRows):?><div class="vf-empty">No <?=av_h($tabs[$status])?> applications match these filters.</div><?php endif;?>
<?php foreach($pendingRows as $p):
  $elig=av_eligibility($p);
  $hist=$historyByProfile[(int)$p['profile_id']]??[];
  $isPending=$p['verification_status']==='pending';
  $isRejected=$p['verification_status']==='rejected';
  $isVerified=$p['verification_status']==='verified';
?><article class="vf-card">
<div class="vf-card__head">
<div><h2><?=av_h($p['organization_name'])?></h2><div class="vf-card__who"><?=av_h($p['full_name'])?> · <?=av_h($p['email'])?></div></div>
<span class="vf-badge <?=av_h($p['verification_status'])?>"><?=av_h($tabs[$p['verification_status']]??ucfirst($p['verification_status']))?></span>
</div>
<div class="vf-grid">
<div class="vf-field"><b>Stakeholder category</b><span><?=av_h($roleLabels[$p['role']]??ucwords(str_replace('_',' ',$p['role'])))?></span></div>
<div class="vf-field"><b>Submitted</b><span><?=av_h($p['created_at'])?></span></div>
<div class="vf-field"><b>Last updated</b><span><?=av_h($p['updated_at'])?></span></div>
<div class="vf-field"><b>County / location</b><span><?=av_h($p['county']?:'Not supplied')?><?=!empty($p['location'])?' · '.av_h($p['location']):''?></span></div>
<div class="vf-field"><b>Contact phone</b><span><?=av_h($p['contact_phone']?:'Not supplied')?></span></div>
<div class="vf-field"><b>Organisation type / focus</b><span><?=av_h(trim(($p['organization_type']??'').' '.($p['service_focus']??''))?:'Not supplied')?></span></div>
</div>
<div class="vf-docs"><h3>Submitted documents &amp; registration</h3><div class="vf-grid" style="margin:0">
<div class="vf-field"><b>Registration number</b><span><?=av_h($p['registration_number']?:'Not supplied')?></span></div>
<div class="vf-field"><b>Licence number</b><span><?=av_h($p['license_number']?:'Not supplied')?></span></div>
</div><?php if(!empty($p['description'])):?><p class="vf-desc" style="margin:10px 0 0"><b>Applicant statement:</b> <?=nl2br(av_h($p['description']))?></p><?php endif;?></div>
<?php if($isVerified):?>
  <span class="vf-elig ok">✓ Eligibility validated at approval</span>
<?php elseif($elig):?>
  <span class="vf-elig miss">Approval blocked — missing: <?=av_h(implode(', ',$elig))?></span>
<?php else:?>
  <span class="vf-elig ok">✓ Complete — ready for review</span>
<?php endif;?>
<form method="post" action="auth/admin_update_verification.php"><?=vayuma_csrf_field()?>
<input type="hidden" name="profile_id" value="<?=av_h($p['profile_id'])?>">
<input type="hidden" name="return_role" value="<?=av_h($role)?>">
<div class="vf-actions">
<input type="text" name="decision_note" maxlength="500" placeholder="<?=$isPending?'Decision note — required when rejecting':'Reason (recorded in the review history)'?>" data-note>
<button class="vf-btn vf-btn--primary" name="status" value="verified" onclick="var n=this.form.querySelector('[data-note]'); if(n) n.required=false;" <?=($isPending&&$elig===[])?'':'disabled'?>>Approve / Verify</button>
<button class="vf-btn vf-btn--reject" name="status" value="rejected" onclick="var n=this.form.querySelector('[data-note]'); if(n) n.required=true;" <?=$isPending?'':'disabled'?>>Reject</button>
<button class="vf-btn vf-btn--muted" name="status" value="pending" onclick="var n=this.form.querySelector('[data-note]'); if(n) n.required=false;" <?=($isVerified||$isRejected)?'':'disabled'?>><?=$isVerified?'Revoke verification':'Return to pending (reconsideration)'?></button>
</div>
<p class="vf-hint"><?=$isPending?'Reject requires a reason above. Approval runs server-side eligibility validation before anything is saved.':($isRejected?'This application was rejected. Return it to Pending to record the reconsideration, then approve or reject from Pending.':'Verified applications can be revoked back to Pending with a recorded reason; direct verified ↔ rejected jumps are blocked server-side.')?></p>
</form>
<div class="vf-history"><h3>Review history</h3>
<?php if(!$hist):?><ul><li class="vh-when">No decisions recorded yet — this application is awaiting its first review.</li></ul>
<?php else:?><ul><?php foreach(array_slice($hist,0,6) as $lh):?><li><span class="vh-when"><?=av_h($lh['created_at'])?></span> — <?=av_h(ucfirst((string)$lh['old_status']))?> → <strong><?=av_h($tabs[(string)$lh['new_status']]??ucfirst((string)$lh['new_status']))?></strong> by <?=av_h($lh['admin_name']??'Administrator')?><?=($lh['decision_note']??'')!==''?': '.av_h($lh['decision_note']):''?></li><?php endforeach;?></ul><?php endif;?>
</div>
</article><?php endforeach;$stmt->close();?>
<section class="card" id="decision-history" style="margin-top:25px"><h2>Verification decision history</h2>
<p>Every verification decision is recorded with the administrator, previous status, new status and note.</p>
<?php $hist = null; try { $hist = $conn->query("SELECT l.old_status,l.new_status,l.decision_note,l.created_at,ua.full_name AS admin_name,sp.organization_name FROM stakeholder_verification_logs l LEFT JOIN users ua ON ua.id=l.admin_user_id LEFT JOIN stakeholder_profiles sp ON sp.id=l.stakeholder_profile_id ORDER BY l.id DESC LIMIT 40"); } catch (Throwable $histError) { $hist = null; } ?>
<?php if ($hist === null): ?><p class="muted">The history table is not installed yet — run <a href="admin_setup.php">Database Setup</a> to enable it.</p>
<?php elseif ($hist->num_rows === 0): ?><p class="muted">No decisions recorded yet.</p>
<?php else: ?><div class="va-admin-table-scroll" tabindex="0" role="region" aria-label="Verification decision history, scroll horizontally"><table class="table"><tr><th>When</th><th>Organisation</th><th>Change</th><th>Admin</th><th>Note</th></tr>
<?php while($lh=$hist->fetch_assoc()): ?><tr><td><?=av_h($lh['created_at'])?></td><td><?=av_h($lh['organization_name'] ?? '—')?></td><td><?=av_h(ucfirst((string)$lh['old_status']))?> → <?=av_h(ucfirst((string)$lh['new_status']))?></td><td><?=av_h($lh['admin_name'] ?? '—')?></td><td><?=av_h($lh['decision_note'] !== '' && $lh['decision_note'] !== null ? $lh['decision_note'] : '—')?></td></tr>
<?php endwhile;?></table></div><?php endif; ?>
</section></main></body></html>
