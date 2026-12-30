<?php
use Modules\Crm\Services\ClientRequests as CR;
$q = static fn (string $s) => url('/client-requests').'?'.http_build_query(array_filter(['state' => $s, 'client' => $f['client'], 'project' => $f['project']]));
$empty = ['new' => ['No new requests', 'What clients send through their private link appears here. You find the link on the page of each client.'], 'accepted' => ['Nothing in progress', 'Requests with an open task appear here.'], 'done' => ['Nothing done yet', 'Requests appear here when their task is done.'], 'declined' => ['Nothing declined', 'Declined requests appear here.']][$f['state']];
?>
<div class="crm">
<?= partial('partials/page_head', ['title' => 'Client requests', 'subtitle' => 'What clients sent through their private link.', 'crumbs' => [['Clients'], ['Client requests']]]) ?>
<nav class="tabs mb rq-tabs" aria-label="Status"><?php foreach (CR::STATES as $s => $l): ?><a href="<?= e($q($s)) ?>" class="<?= $f['state'] === $s ? 'active' : '' ?>"<?= $f['state'] === $s ? ' aria-current="page"' : '' ?>><?= $l ?><?php if ($counts[$s]): ?> <span class="tab-n<?= $s === 'new' ? ' hot' : '' ?>"><?= (int) $counts[$s] ?></span><?php endif ?></a><?php endforeach ?></nav>
<?php if ($f['client'] || $f['project']): ?><p class="chips mb"><span class="chip on"><?= e($only ?? 'Filtered') ?></span><a class="chip" href="<?= e(url('/client-requests')) ?>"><?= icon('x', 'sm') ?> Show all</a></p><?php endif ?>
<section class="card">
  <?php if (!$p['items']): ?><?= empty_state($empty[0], $empty[1]) ?><?php else: ?>
  <div class="rq-list"><?php foreach ($p['items'] as $r): ?><?= partial('crm::requests/item', ['r' => $r]) ?><?php endforeach ?></div>
  <?= $p['pages'] > 1 ? '<div class="mt">'.pager($p).'</div>' : '' ?>
  <?php endif ?>
</section>
</div>
<?php if ($mk): $r = $mk['r']; $err = errors(); $fe = static fn (string $k) => isset($err[$k]) ? '<div class="field-error">'.e($err[$k]).'</div>' : ''; ?>
<dialog class="modal tk-dialog" id="rq-make" data-open aria-labelledby="rq-make-t">
  <div class="modal-head"><h3 id="rq-make-t">Make a task</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
  <?php if (!$mk['projects']): ?><div class="modal-body"><p>There is no open project of <?= e($r['client']) ?> that you can add tasks to.</p><div class="form-actions"><button type="button" class="btn ghost" data-close>Close</button><?php if (can('projects.manage')): ?><a class="btn primary" href="<?= e(url('/projects/create?client_id='.$r['client_id'])) ?>"><?= icon('plus', 'sm') ?> New project</a><?php endif ?></div></div><?php else: ?>
  <form class="modal-body form" method="post" action="<?= e(url('/client-requests/'.$r['id'].'/task')) ?>" data-task-form data-mode="project" data-project-data="projects/__ID__/task-form"><?= csrf_field() ?>
    <div class="field"><label for="rq-m-t">Title</label><input id="rq-m-t" type="text" name="title" required maxlength="255" value="<?= e(old('title', $mk['title'])) ?>" autofocus><?= $fe('title') ?></div>
    <div class="field"><label for="rq-m-p">Project</label><select id="rq-m-p" name="project_id" required data-task-project><?php if (!$mk['pid']): ?><option value="">Choose…</option><?php endif ?><?php foreach ($mk['projects'] as $k => $l): ?><option value="<?= (int) $k ?>"<?= selected($k, $mk['pid']) ?>><?= e($l) ?></option><?php endforeach ?></select><?= $fe('project_id') ?></div>
    <div class="form-grid">
      <div class="field"><label for="rq-m-a">Person <span class="muted">(optional)</span></label><select id="rq-m-a" name="assignee_id" data-task-team><option value="">Unassigned</option><?php foreach ($mk['team'] as $k => $l): ?><option value="<?= (int) $k ?>"<?= selected($k, old('assignee_id', '')) ?>><?= e($l) ?></option><?php endforeach ?></select><?= $fe('assignee_id') ?></div>
      <div class="field"><label for="rq-m-d">Due date <span class="muted">(optional)</span></label><input id="rq-m-d" type="date" name="due_date" value="<?= e(old('due_date', '')) ?>"><?= $fe('due_date') ?></div>
    </div>
    <p class="hint">The text and files of the client are added to the task.</p>
    <div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary"><?= icon('plus', 'sm') ?> Create task</button></div>
  </form><?php endif ?>
</dialog>
<?php endif ?>
