<?php
/* Morning summary. $r: Morning::forUser() with people. The last working day shows everything; other days what was finished, blockers and people. */
$today = date('Y-m-d'); $day = $r['day']; $cur = $r['current']; $n = $r['n']; $late = [...$r['projects'], ...$r['late']]; usort($late, static fn ($a, $b) => $b['days'] <=> $a['days']); $link = static fn (string $d): string => url('/projects/summary?date='.$d);
$end = date('Y-m-d', strtotime($r['to'].' -1 day')); $name = $day === $today ? 'Today so far' : ($day === date('Y-m-d', strtotime('-1 day')) ? 'Yesterday' : fdate($day, 'l')); $span = $end > $day && $day < $today && $end < $today ? ' to '.fdate($end, 'd M') : '';
$worked = (bool) array_filter($r['people'], static fn ($p) => $p['sec'] !== null);
$acts = static fn (array $t): string => !$t['id'] || !$t['edit'] ? '' : '<span class="mo-acts">'.($t['uid'] && $t['uid'] !== (int) user()['id'] && !$t['gone'] ? '<a class="btn icon sm ghost" href="'.e(url('/tasks/'.$t['id'].'#comments')).'" data-mo-ask="'.$t['id'].'" title="Ask '.e($t['who']).'" aria-label="Ask '.e($t['who']).' about '.e($t['title']).'">'.icon('message', 'sm').'</a>' : '')
  .'<a class="btn icon sm ghost" href="'.e(url('/tasks/'.$t['id'])).'" data-mo-plan="'.$t['id'].'" data-project="'.$t['pid'].'" data-due="'.e((string) $t['due']).'" data-uid="'.(int) $t['uid'].'" data-who="'.e($t['who']).'" title="Change date or person" aria-label="Change date or person of '.e($t['title']).'">'.icon('calendar', 'sm').'</a></span>';
$kinds = ['wait' => ['lock', 'Waiting', 'sky'], 'review' => ['eye', 'Review', 'sky'], 'idle' => ['clock', 'No progress', 'gray'], 'blocker' => ['alert', 'Blocked', 'peach']];
$row = static function (array $t) use ($acts, $kinds): string {
  $proj = !isset($t['uid']) && isset($t['days']); $k = $kinds[$t['kind'] ?? ''] ?? null;
  $meta = array_filter([$proj ? 'Project past its deadline'.($t['who'] !== '' ? ', led by '.$t['who'] : '') : ($t['who'] !== '' ? $t['who'].(!empty($t['gone']) ? ' (left the team)' : '') : 'Nobody assigned'), $proj ? '' : (($t['kind'] ?? '') === 'blocker' ? $t['note'] : ($t['project'] ?: 'No project'))]);
  return '<li class="mo-row" data-mo-row>'.($proj ? '<span class="mo-ic">'.icon('folder', 'sm').'</span>' : ($t['uid'] ? avatar($t['who'], $t['avatar'], 'sm') : '<span class="mo-ic">'.icon('user', 'sm').'</span>'))
    .'<span class="mo-t"><a href="'.e(url($t['url'])).'">'.e($t['title']).'</a><small data-mo-meta>'.e(implode(' · ', $meta)).'</small>'.(!empty($t['note']) && ($t['kind'] ?? '') !== 'blocker' ? '<small class="mo-note">'.icon($k[0], 'sm').' <span>'.e($t['note']).'</span></small>' : '').'</span>'
    .(isset($t['days']) ? '<span class="pill pill-red" data-mo-pill>'.plural($t['days'], 'day').'</span>' : ($k ? '<span class="pill pill-'.$k[2].'" data-mo-pill>'.$k[1].'</span>' : '')).($proj ? '' : $acts($t)).'</li>'; };
/* the first rows are open, the rest behind one click */
$rows = static function (array $l, int $max) use ($row): string {
  if (count($l) <= $max + 2) { $max += 2; }
  $h = '<ul class="mo-list">'.implode('', array_map($row, array_slice($l, 0, $max))).'</ul>'; $more = array_slice($l, $max);
  return $h.($more ? '<details class="mo-more"><summary>Show '.count($more).' more '.icon('chevron-down', 'sm').'</summary><ul class="mo-list">'.implode('', array_map($row, $more)).'</ul></details>' : ''); };
$head = static fn (string $ic, string $c, string $t, string $sub = ''): string => '<div class="sec-head"><span class="sec-ic ac-'.$c.'">'.icon($ic).'</span><div><h3>'.$t.'</h3>'.($sub !== '' ? '<p class="xs muted mb0">'.e($sub).'</p>' : '').'</div></div>';
$tile = static fn (string $c, string $ic, int|string $num, string $lbl, string $to): string => '<a class="tile bg-'.$c.'" href="#'.$to.'"><span class="tile-ic">'.icon($ic).'</span><div><div class="num">'.$num.'</div><div class="lbl">'.e($lbl).'</div></div></a>';
$done = static function (array $l): string {
  $g = []; foreach ($l as $t) { $g[$t['project'] ?: 'No project'][] = $t; } $h = '';
  foreach ($g as $p => $ts) { $h .= '<h4 class="mo-sub">'.e($p).'</h4><ul class="mo-done">'.implode('', array_map(static fn ($t) => '<li>'.icon('check', 'sm').'<span><a href="'.e(url($t['url'])).'">'.e($t['title']).'</a>'.($t['who'] !== '' ? ' <small>'.e($t['who']).'</small>' : '').'</span></li>', $ts)).'</ul>'; }
  return $h; };
$nav = '<div class="mo-nav"><a class="btn icon ghost" href="'.e($link($r['prev'])).'" aria-label="Previous working day" title="Previous working day">'.icon('chevron-left', 'sm').'</a><b>'.e(fdate($day, 'D, d M')).'</b>'
  .($r['next'] ? '<a class="btn icon ghost" href="'.e($link($r['next'])).'" aria-label="Next working day" title="Next working day">'.icon('chevron-right', 'sm').'</a>' : '<span class="btn icon ghost is-disabled" aria-hidden="true">'.icon('chevron-right', 'sm').'</span>').'</div>';
?>
<div class="pj mo">
<?= partial('partials/page_head', ['title' => 'Morning summary', 'subtitle' => $cur ? 'What was finished, what is late and who is stuck.' : $name.', '.fdate($day).'. What is late or stuck is on the page of the last working day.', 'crumbs' => [['Work'], ['Projects', '/projects'], ['Morning summary']], 'actions' => ($cur ? '' : '<a class="btn ghost" href="'.e(url('/projects/summary')).'">Latest summary</a>').$nav]) ?>
<?php if ($r['extra']): ?><section class="card mb"><ul class="mo-list"><?php foreach ($r['extra'] as [$ic, $text, $to]): ?><li class="mo-row"><span class="mo-ic"><?= icon($ic, 'sm') ?></span><span class="mo-t"><a href="<?= e(url($to)) ?>"><?= e($text) ?></a></span><a class="btn sm ghost" href="<?= e(url($to)) ?>" aria-label="Open <?= e($text) ?>">Open <?= icon('arrow-right', 'sm') ?></a></li><?php endforeach ?></ul></section><?php endif ?>
<?php if ($cur): ?><div class="grid g4 mb mo-tiles"><?= $tile('lav', 'check-circle', $n['done'], 'Finished', 'finished').$tile('peach', 'alert', $n['late'], 'Late', 'late').$tile('peach', 'lock', $n['stuck'], 'Stuck', 'stuck').$tile('lav', 'calendar', $n['today'], 'Due today', 'today') ?></div><?php endif ?>
<div class="grid <?= $cur || $r['people'] || $r['stuck'] ? 'g-main' : '' ?>">
  <?php if ($cur || $r['people'] || $r['stuck']): ?><div class="stack">
    <?php if ($cur && !$late && !$r['stuck']): ?><section class="card mo-ok" id="late"><span class="sec-ic ac-lav" id="stuck"><?= icon('check-circle') ?></span><div><h3>All on track</h3><p class="small muted mb0">Nothing is late and nobody is stuck.</p></div></section><?php endif ?>
    <?php if ($late): ?><section class="card" id="late"><?= $head('alert', 'peach', 'Late', 'Longest first') ?><?= $rows($late, 6) ?></section><?php elseif ($cur && $r['stuck']): ?><section class="card mo-ok" id="late"><span class="sec-ic ac-lav"><?= icon('check-circle') ?></span><div><h3>Nothing is late</h3></div></section><?php endif ?>
    <?php if ($r['stuck']): ?><section class="card" id="stuck"><?= $head('lock', 'peach', $cur ? 'Stuck' : 'Blockers in work reports', $cur && $late ? 'Not late yet, but not moving' : '') ?><?= $rows($r['stuck'], 6) ?></section><?php elseif ($late): ?><section class="card mo-ok" id="stuck"><span class="sec-ic ac-lav"><?= icon('check-circle') ?></span><div><h3>Nobody else is stuck</h3></div></section><?php endif ?>
    <?php if ($r['people']): ?>
    <section class="card" id="people"><?= $head('users', 'lav', 'People', $day === $today ? 'Today so far' : ($span !== '' ? fdate($day, 'l') : $name).', '.fdate($day, 'd M')) ?>
      <ul class="mo-people<?= $worked ? '' : ' no-time' ?>">
        <?php foreach ($r['people'] as $p): $busy = $p['sec'] || $p['done'] || $p['extra']; ?>
        <li><?= avatar($p['name'], $p['avatar'], 'sm') ?>
          <span class="mo-t"><b><?= e($p['name']) ?></b><small><?php $w = array_slice($p['on'], 0, 2); $bits = array_filter([$w ? implode(', ', $w).(count($p['on']) > 2 ? ' and '.(count($p['on']) - 2).' more' : '') : '', $p['done'] ? $p['done'].' finished' : '', $p['extra'] >= 60 ? '+ '.hours($p['extra']).' on days off' : '']); echo e($bits ? implode(' · ', $bits) : ($p['away'] === 'full' ? 'Not working' : ($p['off'] && !$busy ? 'Day off' : ($p['sec'] === null ? '' : 'No time tracked')))) ?></small></span>
          <?php if ($worked): ?><span class="mo-h"><?php if ($p['sec']): ?><a href="<?= e(url('/time/daily?user='.$p['id'].'&date='.$day)) ?>" title="Open the day"><?= e(hours($p['sec'])) ?></a><?php endif ?></span><?php endif ?>
          <span class="mo-pills"><?php if ($p['away']): ?><span class="pill pill-lav"><?= $p['away'] === 'half' ? 'Half day leave' : 'On leave' ?></span><?php endif ?><?php if ($p['report']): ?><a class="pill pill-sky" href="<?= e(url('/work-reports/'.$p['report'])) ?>">Update sent</a><?php elseif ($p['missing']): ?><span class="pill pill-gray">No update</span><?php endif ?></span></li>
        <?php endforeach ?>
      </ul></section>
    <?php endif ?>
  </div><?php endif ?>
  <div class="stack">
    <?php if ($cur): ?><section class="card" id="today"><?= $head('calendar', 'lav', 'Today', fdate($today, 'l, d M')) ?>
      <?php if ($r['today']): ?><ul class="mo-list"><?php foreach ($r['today'] as $t): $ms = ($t['kind'] ?? '') === 'milestone'; ?><li class="mo-row"><?= $ms ? '<span class="mo-ic">'.icon('flag', 'sm').'</span>' : ($t['uid'] ? avatar($t['who'], $t['avatar'], 'sm') : '<span class="mo-ic">'.icon('user', 'sm').'</span>') ?><span class="mo-t"><a href="<?= e(url($t['url'])) ?>"><?= e($t['title']) ?></a><small><?= e(($ms ? 'Milestone' : ($t['who'] ?: 'Nobody assigned')).' · '.($t['project'] ?: 'No project')) ?></small></span></li><?php endforeach ?></ul>
      <?php else: ?><p class="small muted mb0">Nothing is due today.</p><?php endif ?>
      <?php if ($r['away']): ?><h4 class="mo-sub">On leave today</h4><ul class="mo-away"><?php foreach ($r['away'] as $p): ?><li><?= avatar($p['name'], $p['avatar'], 'sm') ?> <?= e($p['name']) ?><?= $p['half'] ? ' <span class="xs muted">half day</span>' : '' ?></li><?php endforeach ?></ul><?php endif ?>
    </section><?php endif ?>
    <section class="card" id="finished"><?= $head('check-circle', 'lav', 'Finished', $name.($name === 'Yesterday' || $name === 'Today so far' ? '' : ', '.fdate($day, 'd M')).$span) ?>
      <?php if (!$r['done']): ?><p class="small muted mb0">No task was marked as done.</p><?php endif ?>
      <?= $done(array_slice($r['done'], 0, 12)) ?><?php if ($more = array_slice($r['done'], 12)): ?><details class="mo-more"><summary>Show <?= count($more) ?> more <?= icon('chevron-down', 'sm') ?></summary><?= $done($more) ?></details><?php endif ?>
    </section>
  </div>
</div>
<p class="center mt"><button type="button" class="btn sm ghost" data-modal="mo-help"><?= icon('info', 'sm') ?> How is this counted?</button></p>
<dialog id="mo-help" class="modal"><div class="modal-head"><h3>How is this counted?</h3><button type="button" class="btn icon ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
  <div class="modal-body prose small"><p><b>Finished</b>: tasks marked as done on the last working day, or on the days off after it.</p><p><b>Late</b>: open tasks past their due date and projects past their deadline. Projects on hold are left out.</p>
  <p><b>Stuck</b>: a task that waits for another late task, a blocker somebody wrote in a work report, a task in progress without tracked time for 3 working days, or a task waiting for review for more than 1 working day. A late task is listed once, under Late, with the reason below it.</p>
  <p><b>Tasks without a project</b> count when somebody else asked for them. Routines do not.</p><p class="mb0">You see the projects you run and the tasks of the people who report to you<?= \Modules\Projects\Services\ProjectAccess::unrestricted(user()) ? '. As you may see all projects, that is everything' : '' ?>.</p></div></dialog>
<?php if (can('projects.tasks.manage')): ?>
<dialog id="mo-ask" class="modal"><form method="post" action="" data-mo-form><?= csrf_field() ?><div class="modal-head"><h3 data-mo-title>Ask</h3><button type="button" class="btn icon ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
  <div class="modal-body form"><p class="small muted" data-mo-task></p><div class="field"><label for="mo-body">Your question</label><textarea id="mo-body" name="body" rows="3" required maxlength="5000" data-write="question about a task"></textarea><div class="hint">Saved as a comment on the task. The person gets a notification.</div></div>
  <p class="field-error" data-mo-err role="alert" hidden></p><div class="form-actions"><button class="btn primary"><?= icon('send', 'sm') ?> Send</button></div></div></form></dialog>
<dialog id="mo-plan" class="modal"><form method="post" action="" data-mo-form><?= csrf_field() ?><div class="modal-head"><h3>Change date or person</h3><button type="button" class="btn icon ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
  <div class="modal-body form"><p class="small muted" data-mo-task></p><div class="form-grid"><div class="field"><label for="mo-due">Due date</label><input id="mo-due" type="date" name="due_date"></div><div class="field"><label for="mo-who">Person</label><select id="mo-who" name="assignee_id" data-find><option value="">Nobody</option></select></div></div>
  <p class="field-error" data-mo-err role="alert" hidden></p><div class="form-actions"><button class="btn primary">Save</button></div></div></form></dialog>
<?php endif ?>
</div>
