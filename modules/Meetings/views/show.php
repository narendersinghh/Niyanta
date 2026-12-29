<?php
use Modules\Meetings\Services\{MeetingService, Recap, Ui};
$id = (int) $t['id'];
$src = Recap::label($t['tool'], $t['source']);
$lines = $t['transcript'] ? explode("\n", (string) $t['transcript']) : [];
$sec = static fn (string $h, array $items) => $items ? '<div class="mt-sum-sec"><h4>'.e($h).'</h4><ul>'.implode('', array_map(static fn ($x) => '<li>'.e($x).'</li>', $items)).'</ul></div>' : '';
$guess = static function (string $owner, array $people): ?int { $f = mb_strtolower(trim(explode(' ', trim($owner))[0] ?? '')); if ($f === '') { return null; } foreach ($people as $pid => $n) { if (str_starts_with(mb_strtolower((string) $n), $f)) { return (int) $pid; } } return null; };
$steps = static fn (array $a) => !empty($a['steps']) && is_array($a['steps']) ? '<ul class="mt-steps">'.implode('', array_map(static fn ($x) => '<li>'.e((string) $x).'</li>', $a['steps'])).'</ul>' : '';
if (is_array($summary)) { $summary += ['overview' => '', 'decisions' => [], 'client_requests' => [], 'open_questions' => [], 'action_items' => [], 'next_meeting' => '']; } /* older or cut summaries miss parts */
$items = is_array($summary['action_items'] ?? null) ? $summary['action_items'] : [];
$day = static fn ($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d) ? fdate($d) : (string) $d;
$canMake = $canEdit && ($taskOk || $todoOk); $open = count(array_diff_key($items, $actions));
$made = static fn (array $d) => '<a href="'.e(url($d[0] === 'task' ? '/tasks/'.(int) $d[1] : '/todos')).'">'; /* [kind, id, title (newer entries)] */
$before = array_filter($actions, 'is_string', ARRAY_FILTER_USE_KEY);
$head = $canDelete ? '<button type="button" class="btn ghost" data-modal="mt-delete">'.icon('trash', 'sm').' Delete</button>' : '';
if ($canEdit && $t['status'] === 'dismissed') { $head = '<form method="post" action="'.e(url('/meetings/'.$id.'/dismiss')).'">'.csrf_field().'<button class="btn">'.icon('refresh', 'sm').' Back to To sort</button></form>'.$head; }
if ($logUrl) { $head = '<a class="btn primary" href="'.e(url($logUrl)).'">'.icon('activity', 'sm').' Open the log</a>'.$head; }
?>
<div class="mt">
<?= partial('partials/page_head', ['title' => $t['title'], 'subtitle' => implode(' · ', array_filter([$t['meeting_at'] ? fdatetime($t['meeting_at']) : 'Date unknown', $t['duration_min'] ? (int) $t['duration_min'].' min' : null, $src, $t['owner_name'] ? 'Added by '.$t['owner_name'] : null])), 'crumbs' => [['Meetings', '/meetings'], [str_limit($t['title'], 40), null]], 'actions' => $head]) ?>
<div class="grid g-main">
  <div class="stack">
    <section class="card mt-summary">
      <div class="card-head"><div class="flex"><span class="mt-ic"><?= icon('goraiya', 'sm') ?></span><h3>Goraiya summary</h3></div><?= Ui::summaryBadge($t['summary_status']) ?></div>
      <?php if ($t['summary_status'] === 'done' && $summary): ?>
        <p class="xs muted"><?= icon('info', 'sm') ?> AI summary from <?= e($src) ?>, review for accuracy.</p>
        <?php if ($summary['overview'] !== ''): ?><p><?= e($summary['overview']) ?></p><?php endif ?>
        <?= $sec('Key decisions', $summary['decisions']) ?><?= $sec('Client requests & requirements', $summary['client_requests']) ?><?= $sec('Open questions', $summary['open_questions']) ?>
        <?php if ($summary['next_meeting'] !== ''): ?><p class="small mt mb0"><b>Next meeting:</b> <?= e($summary['next_meeting']) ?></p><?php endif ?>
      <?php elseif (in_array($t['summary_status'], ['new', 'summarising'], true)): ?><p class="small muted mb0">Goraiya is writing the summary in the background. It appears here and in the log within a minute or two.</p>
      <?php elseif ($t['summary_status'] === 'failed'): ?><div class="alert error"><?= icon('alert') ?><div><?= e($t['summary_error'] ?: 'The summary failed.') ?></div></div>
      <?php else: ?><p class="small muted mb0"><?= $ai ? 'No summary yet.' : 'AI summaries are off or no AI model is set up, so this meeting is kept without a summary.' ?></p><?php endif ?>
      <?php if ($canEdit && $ai && $t['summary_status'] !== 'summarising' && $t['summary_status'] !== 'new' && ($t['transcript'] || $t['source_summary'])): ?><form method="post" action="<?= e(url('/meetings/'.$id.'/summarise')) ?>" class="mt"><?= csrf_field() ?><button class="btn sm soft"><?= icon('refresh', 'sm') ?> <?= $t['summary_status'] === 'failed' ? 'Retry summary' : ($t['summary_status'] === 'done' ? 'Re-run summary' : 'Create summary') ?></button></form><?php endif ?>
    </section>
    <?php if ($items || $before): ?>
    <section class="card" id="actions">
      <div class="card-head"><div><h3>Action items</h3><?php if ($canMake && $open): ?><p class="xs muted mb0">Tick what the team should do. Each item becomes one <?= $taskOk ? 'project task' : '' ?><?= $taskOk && $todoOk ? ' or ' : '' ?><?= $todoOk ? 'to-do' : '' ?>, its steps go into the description.</p><?php endif ?></div></div>
      <?php if ($canMake && $open > \Modules\Meetings\Services\Summarizer::MAX_ACTIONS): ?><div class="alert info"><?= icon('info') ?><div>This summary was split into many small items. <?= $ai ? 'Re-run the summary for fewer, grouped tasks, or tick' : 'Tick' ?> related items and create them as one task.</div></div><?php endif ?>
      <?php if ($canMake && $open): ?><form method="post" action="<?= e(url('/meetings/'.$id.'/actions')) ?>" class="form"><?= csrf_field() ?><?php endif ?>
      <div class="mt-actions">
        <?php foreach ($items as $i => $a): $done = $actions[$i] ?? null; $due = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $a['due']) ? $a['due'] : ''; ?>
        <div class="mt-action<?= $done ? ' done' : '' ?>">
          <?php if ($done): ?><span class="mt-ic ok"><?= icon('check', 'sm') ?></span><div class="grow"><b class="small"><?= e($a['text']) ?></b><?= $steps($a) ?><div class="xs muted mt-made"><?= $made($done) ?><?= $done[0] === 'task' ? 'Project task created' : 'To-do created' ?></a></div></div>
          <?php elseif ($canMake): ?>
            <label class="check"><input aria-label="Create <?= e($a['text']) ?>" type="checkbox" name="items[<?= (int) $i ?>][on]" value="1"></label>
            <div class="grow"><textarea class="mt-title" name="items[<?= (int) $i ?>][title]" rows="2" maxlength="255" aria-label="Task title"><?= e($a['text']) ?></textarea><?= $steps($a) ?><div class="xs muted"><?= e(implode(' · ', array_filter([$a['owner'] ? 'Owner: '.$a['owner'] : '', $a['due'] ? 'Due: '.$day($a['due']) : '']))) ?></div>
              <div class="mt-action-opts">
                <select name="items[<?= (int) $i ?>][kind]" aria-label="Create as" data-mt-kind><?php if ($taskOk): ?><option value="task">Project task</option><?php endif ?><?php if ($todoOk): ?><option value="todo">To-do</option><?php endif ?></select>
                <?php if ($taskOk): ?><select name="items[<?= (int) $i ?>][assignee]" aria-label="Assignee" data-mt-for="task"><option value="">Unassigned</option><?php $g = $guess((string) $a['owner'], $team); foreach ($team as $uid => $un): ?><option value="<?= (int) $uid ?>"<?= selected($g, $uid) ?>><?= e($un) ?></option><?php endforeach ?></select><?php endif ?>
                <?php if ($todoOk): ?><select name="items[<?= (int) $i ?>][assignee]" aria-label="Assignee" data-mt-for="todo"<?= $taskOk ? ' disabled class="hide"' : '' ?>><?php foreach ($assignable as $uid => $un): ?><option value="<?= (int) $uid ?>"><?= e($un) ?></option><?php endforeach ?></select><?php endif ?>
                <input type="date" name="items[<?= (int) $i ?>][due]" value="<?= e($due) ?>" aria-label="Due date">
              </div></div>
          <?php else: ?><span class="mt-ic"><?= icon('check-square', 'sm') ?></span><div class="grow"><b class="small"><?= e($a['text']) ?></b><?= $steps($a) ?><div class="xs muted"><?= e(implode(' · ', array_filter([$a['owner'], $a['due'] ? $day($a['due']) : '']))) ?></div></div><?php endif ?>
        </div>
        <?php endforeach ?>
      </div>
      <?php if ($canMake && $open): ?><?= error_for('items') ?><div class="flex between wrap mt"><?php if ($open > 1): ?><label class="check mt-all"><input type="checkbox" data-mt-all> Select all</label><?php endif ?><div class="form-actions grow"><?php if ($open > 1): ?><button class="btn soft sm" name="one" value="1" title="The ticked items become the steps of a single task"><?= icon('layers', 'sm') ?> Create as one task</button><?php endif ?><button class="btn primary sm"><?= icon('plus', 'sm') ?> Create selected</button></div></div></form><?php endif ?>
      <?php if ($before): ?><p class="xs muted mt mb0">Created from an earlier summary: <?php foreach (array_values($before) as $i => $d): ?><?= $i ? ', ' : '' ?><?= $made($d) ?><?= e((string) ($d[2] ?? ($d[0] === 'task' ? 'Project task' : 'To-do'))) ?></a><?php endforeach ?></p><?php endif ?>
      <?php if (!$taskOk && $t['project_id'] === null): ?><p class="xs muted mt mb0">Link the meeting to a project to create project tasks.</p><?php endif ?>
    </section>
    <?php endif ?>
    <section class="card">
      <details class="mt-transcript"<?= $t['summary_status'] === 'done' ? '' : ' open' ?>>
        <summary><span class="flex"><span class="mt-ic"><?= icon('file-text', 'sm') ?></span><b>Full transcript</b> <span class="xs muted"><?= number_format((int) $t['chars']) ?> characters<?= $t['file_name'] ? ' · '.e($t['file_name']) : '' ?></span></span><?= icon('chevron-down', 'sm') ?></summary>
        <?php if ($t['purged_at']): ?><p class="small muted">The full text was removed on <?= e(fdate($t['purged_at'])) ?> by the retention policy. The summary in the log stays.</p>
        <?php else: ?><div class="mt-lines"><?php foreach (array_slice($lines, 0, 4000) as $l): if (trim($l) === '') { continue; } ?><?php if (preg_match('/^([^:]{1,60}):\s+(.+)$/u', $l, $m)): ?><p><b><?= e($m[1]) ?></b> <?= e($m[2]) ?></p><?php else: ?><p><?= e($l) ?></p><?php endif ?><?php endforeach ?></div><?php endif ?>
        <?php if ($t['source_summary']): ?><div class="mt-sum-sec"><h4>Notes from <?= e($src) ?></h4><p class="small"><?= nl2br(e(str_limit((string) $t['source_summary'], 6000))) ?></p></div><?php endif ?>
      </details>
    </section>
  </div>
  <div class="stack">
    <section class="card">
      <div class="card-head"><h3>Logged on</h3><?= Ui::confidence($t['confidence']) ?></div>
      <dl class="kv">
        <dt>Client</dt><dd><?= $t['client_id'] ? (!\Modules\Crm\Services\ClientAccess::linked(user(), (int) $t['client_id']) ? e($t['client_name']) : '<a href="'.e(url('/clients/'.(int) $t['client_id'])).'">'.e($t['client_name']).'</a>') : '<span class="muted">-</span>' ?></dd>
        <dt>Project</dt><dd><?= $t['project_id'] ? '<a href="'.e(url('/projects/'.(int) $t['project_id'])).'">'.e($t['project_name']).'</a>' : '<span class="muted">Non-project</span>' ?></dd>
        <dt>Log</dt><dd><?= $logUrl ? '<a href="'.e(url($logUrl)).'">'.e($t['log_title']).'</a>' : ($t['status'] === 'dismissed' ? 'Dismissed'.($t['dismissed_at'] ? '<div class="xs muted">Will be deleted on '.e(fdate(date('Y-m-d', strtotime($t['dismissed_at'].' +'.MeetingService::DISMISSED_DAYS.' days')))).'</div>' : '') : '<span class="pill pill-lemon">To sort</span>') ?></dd>
      </dl>
      <?php if ($reasons): ?><div class="mt-reasons"><b class="xs">Why</b><ul class="xs"><?php foreach ($reasons as $r): ?><li><?= e(ucfirst((string) $r)) ?></li><?php endforeach ?></ul></div><?php endif ?>
      <?php if ($t['status'] === 'to_sort' && $canEdit && can('crm.clients.manage')): ?>
      <form method="post" action="<?= e(url('/meetings/'.$id.'/assign')) ?>" class="form mt" data-mt-assign><?= csrf_field() ?>
        <?= partial('meetings::partials/assign', ['clientOptions' => $clientOptions, 'projectRows' => $projectRows, 'selClient' => $t['client_id'], 'selProject' => $t['project_id'], 'prefix' => 'mt-s']) ?>
        <button class="btn primary sm"><?= icon('check', 'sm') ?> Save log</button>
      </form>
      <?php endif ?>
    </section>
    <section class="card">
      <div class="card-head"><h3>Details</h3></div>
      <dl class="kv">
        <dt>Source</dt><dd><?= e($src) ?><?= $t['sender_email'] ? '<div class="xs muted">'.e($t['sender_email']).'</div>' : '' ?></dd>
        <?php if ($others): ?><dt>Also recorded by</dt><dd><?= e(implode(', ', array_map(static fn ($o) => $o['name'].($o['tool'] ? ' ('.Recap::label($o['tool'], $o['tool']).')' : ''), $others))) ?></dd><?php endif ?>
        <dt>Added</dt><dd><?= e(fdatetime($t['created_at'])) ?></dd>
        <?php if ($keep && $t['status'] !== 'dismissed'): ?><dt>Kept until</dt><dd><?= e(fdate(date('Y-m-d', strtotime($t['created_at'].' +'.$keep.' days')))) ?></dd><?php endif ?>
        <?php if ($t['external_id']): ?><dt>Reference</dt><dd class="mono xs"><?= e($t['external_id']) ?></dd><?php endif ?>
      </dl>
      <?php if ($people): ?><h4 class="small mt">Participants</h4><div class="chips"><?php foreach (array_slice($people, 0, 30) as $p): ?><span class="pill pill-gray" title="<?= e((string) ($p['email'] ?? '')) ?>"><?= e(($p['name'] ?? '') ?: ($p['email'] ?? '')) ?></span><?php endforeach ?></div><?php endif ?>
    </section>
  </div>
</div>
<p class="xs muted mt mt-priv"><?= icon('shield', 'sm') ?> <span><?= e(Ui::PRIVACY) ?></span></p>
</div>
<?php if ($canDelete): ?>
<dialog class="modal" id="mt-delete" aria-labelledby="mt-delete-t">
  <div class="modal-head"><h3 id="mt-delete-t">Delete this meeting?</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
  <form class="modal-body form" method="post" action="<?= e(url('/meetings/'.$id.'/delete')) ?>"><?= csrf_field() ?>
    <p class="small muted mb0">The notes, the transcript and the summary are deleted for everyone<?= $others ? ', also for '.e(preg_replace('/, ([^,]+)$/', ' and $1', implode(', ', array_column($others, 'name')))) : '' ?>. This cannot be undone.</p>
    <?php if ($delLog): ?><label class="check"><input type="checkbox" name="log" value="1"> <span>Also delete its entry in the <?= $t['log_client'] ? 'client' : ($t['log_project'] ? 'project' : 'meeting') ?> log</span></label><?php endif ?>
    <div class="form-actions"><button type="button" class="btn ghost" data-close>Keep it</button><button class="btn danger"><?= icon('trash', 'sm') ?> Delete meeting</button></div>
  </form>
</dialog>
<?php endif ?>
