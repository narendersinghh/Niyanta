<?php
use Modules\Projects\Services\ProjectService as PS;
$f = ['client' => (string) ($_GET['client'] ?? ''), 'service' => $service, 'q' => (string) ($_GET['q'] ?? ''), 'due' => $overdueOnly ? 'overdue' : ''];
$total = $tabCounts[$tab];
$inact = $tab === 'inactive';
$clear = url('/projects?view='.$viewMode.($tab !== 'active' ? '&tab='.$tab : ''));
$tabDef = ['active' => ['Active', 'zap', ''], 'on_hold' => ['On hold', 'clock', ''], 'inactive' => ['Inactive', 'pause', 'Projects marked inactive, and open projects of inactive clients'], 'completed' => ['Completed', 'check-circle', '']];
$manage = can('projects.manage');
$today = date('Y-m-d');
$actions = $manage ? '<a class="btn ghost" href="'.e(url('/services')).'">'.icon('layers', 'sm').' Services</a>'.($bulkClients ? '<button type="button" class="btn soft" data-modal="svc-bulk">'.icon('copy', 'sm').' From services</button>' : '').'<a class="btn primary" href="'.e(url('/projects/create')).'">'.icon('plus', 'sm').' New project</a>' : '';
$svc = array_column($services, null, 'id');
/** Pills of every linked service (main first), each linking to the list filtered by that service. */
$svcPill = static fn (array $pr) => implode('', array_map(static fn ($s) => '<a class="pill pill-'.e($s['color']).' svc-pill" href="'.e(query_merge(['service' => $s['id'], 'page' => null])).'" title="Show '.e($s['name']).' projects">'.icon('layers', 'sm').' '.e($s['name']).'</a>', $linked[$pr['id']] ?? []));
$initials = static fn (string $n) => mb_strtoupper(implode('', array_map(static fn ($w) => mb_substr($w, 0, 1), array_slice(preg_split('/[^\p{L}\p{N}]+/u', $n, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 2))));
/** [used, budget, pct] or null, cost = billable hours × hourly rate. */
$budget = static function (array $pr) use ($sec): ?array {
  $b = (float) $pr['budget']; $rate = (float) $pr['hourly_rate'];
  if ($b <= 0 || !$rate || !PS::on('time')) { return null; }
  $used = ($sec[$pr['id']]['billable'] ?? 0) / 3600 * $rate;
  return [$used, $b, (int) round($used / $b * 100)]; };
$showClient = PS::on('crm') || $clients;
?>
<div class="pj">
<?= partial('partials/page_head', ['title' => 'Projects', 'subtitle' => 'Every engagement with its team, timeline, budget and progress.', 'crumbs' => [['Work'], ['Projects']], 'actions' => $actions]) ?>
<div class="grid g4 mb">
  <a class="tile bg-mint" href="<?= e(url('/projects')) ?>"><span class="tile-ic"><?= icon('zap') ?></span><div><div class="num"><?= (int) ($stats['active'] ?? 0) ?></div><div class="lbl">Active projects</div></div></a>
  <a class="tile bg-lav" href="<?= e(url('/projects?tab=on_hold')) ?>"><span class="tile-ic"><?= icon('clock') ?></span><div><div class="num"><?= (int) ($stats['on_hold'] ?? 0) ?></div><div class="lbl">On hold</div></div></a>
  <a class="tile bg-sky" href="<?= e(url('/projects?tab=completed')) ?>"><span class="tile-ic"><?= icon('check-circle') ?></span><div><div class="num"><?= (int) ($stats['completed'] ?? 0) ?></div><div class="lbl">Completed</div></div></a>
  <a class="tile bg-peach" href="<?= e(url('/projects?due=overdue')) ?>"><span class="tile-ic"><?= icon('alert') ?></span><div><div class="num"><?= (int) $overdue ?></div><div class="lbl">Past deadline</div></div></a>
</div>
<nav class="tabs mb" aria-label="Project status"><?php foreach ($tabDef as $t => [$l, $ic, $tip]): ?><a href="<?= e(query_merge(['tab' => $t === 'active' ? null : $t, 'status' => null, 'client' => null, 'page' => null])) ?>" class="<?= $tab === $t ? 'active' : '' ?>"<?= $tab === $t ? ' aria-current="page"' : '' ?><?= $tip ? ' title="'.e($tip).'"' : '' ?>><?= icon($ic, 'sm') ?> <?= $l ?> <span class="tab-n"><?= (int) $tabCounts[$t] ?></span></a><?php endforeach ?></nav>
<form class="toolbar" method="get" role="search">
  <input type="hidden" name="view" value="<?= e($viewMode) ?>">
  <?php if ($tab !== 'active'): ?><input type="hidden" name="tab" value="<?= e($tab) ?>"><?php endif ?>
  <?php if ($overdueOnly): ?><input type="hidden" name="due" value="overdue"><?php endif ?>
  <label class="search-in"><?= icon('search') ?><input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Search name, code or client" aria-label="Search projects"></label>
  <?php if ($clients): ?><select name="client" data-autosubmit aria-label="Client"><option value="">All clients</option><?php foreach ($clients as $cid => $n): ?><option value="<?= (int) $cid ?>"<?= selected($cid, $f['client']) ?>><?= e($n) ?></option><?php endforeach ?></select><?php endif ?>
  <?php if ($service !== ''): ?><input type="hidden" name="service" value="<?= e($service) ?>"><?php endif ?>
  <?= per_page_select($viewMode === 'table' ? 20 : 12, 'projects') ?>
  <?php if ($overdueOnly): ?><span class="pill pill-peach">Past deadline</span><?php endif ?>
  <?php if (array_filter($f)): ?><a class="clear" href="<?= e($clear) ?>">Clear filters</a><?php endif ?>
  <noscript><button class="btn ghost sm">Apply</button></noscript>
  <nav class="tabs view-toggle ml-a" aria-label="Layout">
    <a href="<?= e(query_merge(['view' => 'cards', 'page' => 1])) ?>" class="<?= $viewMode === 'cards' ? 'active' : '' ?>" title="Card view" aria-label="Card view"><?= icon('grid', 'sm') ?></a>
    <a href="<?= e(query_merge(['view' => 'table', 'page' => 1])) ?>" class="<?= $viewMode === 'table' ? 'active' : '' ?>" title="Table view" aria-label="Table view"><?= icon('list', 'sm') ?></a>
  </nav>
</form>
<?php if ($services): $svcOpts = ['' => 'All services'] + array_map(static fn ($s) => $s['name'].($s['status'] === 'archived' ? ' (archived)' : ''), $svc) + ['none' => 'No service']; ?>
<nav class="chips mb" aria-label="Service"><?php foreach ($svcOpts as $k => $l): $on = (string) $k === (string) $service; ?><a class="chip<?= $on ? ' on' : '' ?>" href="<?= e(query_merge(['service' => $k === '' ? null : $k, 'page' => null])) ?>"<?= $on ? ' aria-current="true"' : '' ?>><?= e($l) ?></a><?php endforeach ?></nav>
<?php endif ?>
<?php if (!$p['items']): ?>
  <div class="card"><?= $tab !== 'active' && !$total ? empty_state('No '.strtolower($tabDef[$tab][0]).' projects', $inact ? 'Projects marked inactive, and open projects of inactive clients, show up here.' : 'Projects with this status show up here.', 'empty-box') : (!$total && $allTotal ? empty_state('No active projects', 'Open the other tabs to see on hold, inactive and completed projects.', 'empty-box') : empty_state($total ? 'No projects match these filters' : 'No projects yet', $total ? 'Try a different search or clear the filters to see everything.' : ($manage ? 'Create your first project to plan milestones, assign tasks and track progress.' : 'Projects you are added to will show up here.'), $total ? 'empty-box' : 'rocket', $total ? '<a class="btn ghost mt" href="'.e($clear).'">Clear filters</a>' : ($manage ? '<a class="btn primary mt" href="'.e(url('/projects/create')).'">'.icon('plus', 'sm').' New project</a>' : ''))) ?></div>
<?php elseif ($viewMode === 'cards'): ?>
<div class="pgrid">
  <?php foreach ($p['items'] as $pr): $c = $counts[$pr['id']] ?? ['total' => 0, 'done' => 0]; $ms = $members[$pr['id']] ?? []; [$cd, $tone] = PS::countdown($pr['deadline'], $pr['status']); $bu = $budget($pr); ?>
  <article class="pcard ac-<?= e($pr['color']) ?>">
    <div class="pc-head">
      <span class="p-ic"><?= e($initials($pr['name'])) ?></span>
      <div class="grow">
        <h3 class="pc-title"><a href="<?= e(url('/projects/'.$pr['id'])) ?>"><?= e($pr['name']) ?></a></h3>
        <div class="pc-sub"><?= PS::client($pr['client_id'] ? (int) $pr['client_id'] : null, $pr['client_name']) ?><?= $pr['code'] ? ' · <span class="mono">'.e($pr['code']).'</span>' : '' ?></div>
      </div>
      <div class="ring pring" style="--v:<?= (int) $pr['progress'] ?>" data-label="<?= (int) $pr['progress'] ?>%" role="img" aria-label="<?= (int) $pr['progress'] ?>% complete"></div>
    </div>
    <div class="pc-pills"><?= PS::statusMenu($pr, $manage, $inact && $pr['status'] !== 'inactive') ?><?= $svcPill($pr) ?><?php if (in_array($pr['priority'], ['high', 'urgent'], true)): ?><?= badge($pr['priority'], PS::PRIORITIES[$pr['priority']].' priority') ?><?php endif ?></div>
    <div class="pc-stats">
      <div class="pc-stat"><span>Tasks done</span><b><?= (int) $c['done'] ?> / <?= (int) $c['total'] ?></b></div>
      <div class="pc-stat"><span><?= $pr['deadline'] ? e(fdate($pr['deadline'], 'd M Y')) : 'Deadline' ?></span><b class="<?= e($tone) ?>"><?= e($cd) ?></b></div>
    </div>
    <div class="pc-budget">
      <?php if ($bu): ?>
      <div class="flex between"><span class="muted">Budget used</span><span><b><?= e(money($bu[0])) ?></b> <span class="muted">of <?= e(money($bu[1])) ?></span></span></div>
      <div class="progress<?= $bu[2] >= 100 ? ' over' : ($bu[2] >= 80 ? ' warn' : '') ?>" title="<?= $bu[2] ?>% of budget"><span style="width:<?= min(100, $bu[2]) ?>%"></span></div>
      <?php elseif ((float) $pr['budget'] > 0): ?>
      <div class="flex between"><span class="muted">Budget</span><b><?= e(money($pr['budget'])) ?></b></div>
      <div class="progress" title="Progress"><span style="width:<?= (int) $pr['progress'] ?>%"></span></div>
      <?php else: ?>
      <div class="flex between"><span class="muted">Progress</span><b><?= (int) $pr['progress'] ?>%</b></div>
      <div class="progress"><span style="width:<?= (int) $pr['progress'] ?>%"></span></div>
      <?php endif ?>
    </div>
    <div class="pc-foot">
      <?= PS::stack($ms, 4, 'No members yet') ?>
      <?php if ($pr['manager_name']): ?><span class="mgr" title="Project manager"><?= avatar($pr['manager_name'], $pr['manager_avatar'], 'sm') ?><span class="truncate"><?= e($pr['manager_name']) ?></span></span><?php endif ?>
    </div>
  </article>
  <?php endforeach ?>
</div>
<div class="mt"><?= pager($p) ?></div>
<?php else: ?>
<div class="card">
  <div class="table-wrap"><table class="table ptable">
    <thead><tr><th>Project</th><?php if ($showClient): ?><th>Client</th><?php endif ?><?php if ($services): ?><th class="t-opt">Services</th><?php endif ?><th>Manager</th><th class="t-opt">Team</th><th class="num-r t-opt">Tasks</th><th>Progress</th><th class="num-r">Budget</th><th>Deadline</th><th>Status</th></tr></thead>
    <tbody><?php foreach ($p['items'] as $pr): $c = $counts[$pr['id']] ?? ['total' => 0, 'done' => 0]; $ms = $members[$pr['id']] ?? []; [$cd, $tone] = PS::countdown($pr['deadline'], $pr['status']); $bu = $budget($pr); ?>
      <tr class="ac-<?= e($pr['color']) ?>">
        <td class="wrap"><a class="row-link pname" href="<?= e(url('/projects/'.$pr['id'])) ?>"><span class="p-ic"><?= e($initials($pr['name'])) ?></span><span><?= e($pr['name']) ?><?php if ($pr['code']): ?><span class="xs muted mono db"><?= e($pr['code']) ?></span><?php endif ?></span></a></td>
        <?php if ($showClient): ?><td><?= PS::client($pr['client_id'] ? (int) $pr['client_id'] : null, $pr['client_name'], '-') ?></td><?php endif ?>
        <?php if ($services): ?><td><?= $svcPill($pr) ?: '<span class="muted">-</span>' ?></td><?php endif ?>
        <td><?php if ($pr['manager_name']): ?><span class="tcell"><?= avatar($pr['manager_name'], $pr['manager_avatar'], 'sm') ?> <?= e($pr['manager_name']) ?></span><?php else: ?><span class="muted">-</span><?php endif ?></td>
        <td><?= PS::stack($ms, 3, '-') ?></td>
        <td class="num-r"><?= (int) $c['done'] ?>/<?= (int) $c['total'] ?></td>
        <td><div class="mini-prog"><div class="progress"><span style="width:<?= (int) $pr['progress'] ?>%"></span></div><b><?= (int) $pr['progress'] ?>%</b></div></td>
        <td class="num-r"><?php if ($bu): ?><?= e(money($bu[1])) ?><div class="xs <?= $bu[2] >= 100 ? 'late-text' : 'muted' ?>"><?= $bu[2] ?>% used</div><?php elseif ((float) $pr['budget'] > 0): ?><?= e(money($pr['budget'])) ?><?php else: ?><span class="muted">-</span><?php endif ?></td>
        <td><?php if ($pr['deadline']): ?><div class="small"><?= e(fdate($pr['deadline'])) ?></div><?php endif ?><span class="pill pill-<?= e($tone) ?>"><?= e($cd) ?></span></td>
        <td><?= PS::statusMenu($pr, $manage, $inact && $pr['status'] !== 'inactive') ?></td>
      </tr>
    <?php endforeach ?></tbody>
  </table></div>
  <?= pager($p) ?>
</div>
<?php endif ?>
<?php if ($bulkClients): ?><?= partial('projects::services/bulk_dialog', ['services' => array_filter($services, static fn ($s) => $s['status'] === 'active'), 'clients' => $bulkClients, 'return' => '/projects']) ?><?php endif ?>
</div>
