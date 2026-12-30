<?php
use Modules\Crm\Services\{ClientAccess, ClientRequests as CR};
/* One client request for the team ($r from ClientRequests::page(), $who: what the row is called by: 'client', 'project' or 'date'). */
$who ??= 'client'; $me = user(); $tone = ['new' => 'sky', 'accepted' => 'peach', 'done' => 'mint', 'declined' => 'gray'][$r['state']];
$id = (int) $r['id']; $open = $r['state'] === 'new'; $answer = $open && CR::canAnswer($me, $r); $task = $open && can('projects.tasks.manage');
$client = ClientAccess::linked($me, (int) $r['client_id']) ? '<a href="'.e(url('/clients/'.$r['client_id'])).'">'.e($r['client']).'</a>' : e($r['client']);
?>
<article class="rq" id="r<?= $id ?>">
  <div class="rq-h"><?php if ($who === 'client'): ?><?= avatar($r['client'], $r['logo'] ?? null) ?><?php endif ?>
    <div class="grow"><b><?= $who === 'client' ? $client : e($who === 'date' ? fdatetime($r['sent_at']) : ($r['project'] ?? 'Something new')) ?></b><?php if ($who !== 'date'): ?><div class="xs muted"><?= e(($who === 'client' ? ($r['project'] ?? 'Something new').' · ' : '').fdatetime($r['sent_at'])) ?></div><?php endif ?></div>
    <span class="pill pill-<?= $tone ?>"><?= CR::STATES[$r['state']] ?></span></div>
  <?php if ((string) $r['body'] !== ''): ?><div class="rq-t"><?= nl2br(e($r['body'])) ?></div><?php endif ?>
  <?= $r['files'] ? partial('crm::requests/files', ['files' => $r['files']]) : '' ?>
  <?php if ($r['state'] === 'declined'): ?><p class="small muted mb0">Declined<?= $r['decided'] ? ' by '.e($r['decided']) : '' ?><?= $r['decline_note'] ? ': “'.e($r['decline_note']).'”' : '' ?></p>
  <?php elseif (!$open && $r['task']): ?><p class="small mb0"><?= icon('check-square', 'sm') ?> Task: <a class="rq-task" href="<?= e(url('/tasks/'.$r['task_id'])) ?>"><?= e($r['task']) ?></a></p>
  <?php elseif (!$open): ?><p class="small muted mb0">Marked as done<?= $r['decided'] ? ' by '.e($r['decided']) : '' ?></p><?php endif ?>
  <?php if ($task || $answer): ?>
  <div class="rq-a"><?php if ($task): ?><a class="btn sm primary" href="<?= e(url('/client-requests?make='.$id)) ?>"><?= icon('plus', 'sm') ?> Make task</a><?php endif ?>
    <?php if ($answer): ?><form method="post" action="<?= e(url('/client-requests/'.$id.'/done')) ?>"><?= csrf_field() ?><button class="btn sm ghost"><?= icon('check', 'sm') ?> Mark as done</button></form>
    <button type="button" class="btn sm ghost" data-modal="rq-no-<?= $id ?>">Decline</button><?php endif ?></div>
  <?php if ($answer): ?>
  <dialog class="modal" id="rq-no-<?= $id ?>" aria-labelledby="rq-no-<?= $id ?>-t"><div class="modal-head"><h3 id="rq-no-<?= $id ?>-t">Decline this request?</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
    <form class="modal-body form" method="post" action="<?= e(url('/client-requests/'.$id.'/decline')) ?>"><?= csrf_field() ?>
      <div class="field"><label for="rq-n-<?= $id ?>">Answer for the client (optional)</label><textarea id="rq-n-<?= $id ?>" name="note" rows="3" maxlength="500" placeholder="e.g. We talked about this on the phone."></textarea><div class="hint">The client reads this on their private page.</div></div>
      <div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary">Decline request</button></div></form></dialog>
  <?php endif ?>
  <?php endif ?>
</article>
