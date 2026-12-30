<?php
use Modules\Projects\Services\{DayUpdate, ProjectService as PS};
$today = $day === date('Y-m-d'); $v = static fn (string $k): string => (string) old($k, $text[$k]); $was = old('task', []); $was = is_array($was) ? $was : []; $rejected = $r && $r['status'] === 'rejected';
$tasks = array_filter($f['tasks'], static fn ($t) => $t['worked'] && ($t['seconds'] || !$t['finished'] || !isset($f['tasks'][(int) $t['parent_id']]))); /* finished subtasks are told by their task */ $fin = count(array_filter($f['tasks'], static fn ($t) => $t['finished'])) + count($f['todos']);
$sub = implode(' · ', array_filter([date('l', strtotime($day)).', '.fdate($day), $time && $f['seconds'] >= 60 ? hours($f['seconds']).' tracked' : '', $fin ? plural($fin, 'task').' finished' : '']));
$links = ($today ? ($missed ? '<a class="btn ghost" href="'.e(url('/work-reports/day?date='.$missed)).'">'.icon('calendar', 'sm').' '.e(DayUpdate::label($missed)).'</a>' : '') : '<a class="btn ghost" href="'.e(url('/work-reports/day')).'">'.icon('calendar', 'sm').' Today\'s update</a>').($r ? '' : '<a class="btn ghost" href="'.e(url('/work-reports/create')).'">'.icon('edit', 'sm').' Full form</a>');
$field = static fn (string $k, string $label, int $rows, string $ph, string $kind, bool $req = false): string => '<div class="field'.(error_for($k) ? ' has-error' : '').'"><label for="du-'.$k.'">'.e($label).'</label><textarea id="du-'.$k.'" name="'.$k.'" rows="'.$rows.'" maxlength="5000" data-write="'.e($kind).'" placeholder="'.e($ph).'"'.($req ? ' required' : '').'>'.e($v($k)).'</textarea>'.error_for($k).'</div>';
?>
<div class="pj">
<?= partial('partials/page_head', ['title' => DayUpdate::label($day), 'subtitle' => $sub, 'crumbs' => [['Work'], ['Work reports', '/work-reports'], [DayUpdate::label($day)]], 'actions' => $links]) ?>
<?php if (!$write): ?>
<section class="card"><?= empty_state($today ? 'Nothing to report yet today' : 'Nothing was tracked that day', $time ? ($today ? 'Start the timer or finish a task and your update fills itself.' : 'There is no time, finished task or comment to build the update from.') : 'Finish a task or comment on one and your update fills itself.', 'reports-chart', '<a class="btn primary mt" href="'.e(url('/work-reports/day?write=1&date='.$day)).'">'.icon('edit', 'sm').' Write it by hand</a>') ?></section>
<?php else: ?>
<?php if ($rejected && $r['review_note']): ?><div class="alert error"><?= icon('alert', 'sm') ?><div><b>Reviewer note:</b> <?= e($r['review_note']) ?></div></div><?php endif ?>
<form method="post" action="<?= e(url('/work-reports/day')) ?>" data-day="<?= e($ai) ?>"><?= csrf_field() ?><input type="hidden" name="date" value="<?= e($day) ?>"><?php if ($r): ?><input type="hidden" name="report" value="<?= (int) $r['id'] ?>"><?php endif ?>
  <section class="card form">
    <?php if ($ai): ?><div class="du-ai" data-du-ai<?= $ai === 'kept' ? ' data-plain="'.e(json_encode($plain, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)).'"' : '' ?>><span class="du-ava"><?= icon('goraiya') ?></span><span class="small" role="status" data-du-say><?= ['kept' => 'Goraiya worded this from your day.', 'old' => 'You did more since Goraiya wrote this text at '.e(ftime($at)).'. This is the plain list.', 'auto' => 'Goraiya is wording it for you…', 'idle' => 'This is the plain list of your day.'][$ai] ?></span><button type="button" class="btn ghost sm hide" data-du-undo></button><button type="button" class="btn ghost sm<?= $ai === 'auto' ? ' hide' : '' ?>" data-du-again><?= icon('refresh', 'sm') ?> <?= $ai === 'idle' ? 'Let Goraiya word it' : 'Write again' ?></button></div><?php endif ?>
    <?= $field('did', 'What I did', max(4, min(9, substr_count($v('did'), "\n") + 2)), $f['otherSeconds'] >= 60 ? 'Your time has no project or note. What did you work on?' : 'What you worked on, one line per project', 'work report: what I did, one line per project', true) ?>
    <div class="form-grid"><?= $field('stuck', 'Stuck on', 3, 'Nothing? Leave it empty.', 'work report: problems') ?><?= $field('next', 'Next', 3, 'What you do next', 'work report: next steps') ?></div>
  </section>
  <?php if ($tasks): ?>
  <section class="card mt du-tasks"><div class="card-head"><h3>Tasks you worked on <?= $today ? 'today' : 'that day' ?></h3></div>
    <div class="du-list"><?php foreach ($tasks as $id => $t): $c = is_string($was[$id] ?? null) ? $was[$id] : ($r && !$t['finished'] ? ($t['status'] === 'done' || $t['status'] === 'review' ? $t['status'] : 'open') : $t['choice']); ?>
      <div class="du-task"><div class="grow"><a class="du-t" href="<?= e(url('/tasks/'.$id)) ?>"><?= e($t['title']) ?></a><div class="xs muted"><?= e($t['project_name']) ?><?= $t['seconds'] >= 60 ? ' · '.e(hours($t['seconds'])) : '' ?></div><?php if ($t['sign'] !== '' && ($t['status'] !== 'done')): ?><div class="xs du-why<?= $t['suggested'] ? ' on' : '' ?>"><?= icon($t['suggested'] ? 'check-circle' : ($t['wait'] ? 'clock' : 'info'), 'sm') ?> <?= $t['suggested'] ? 'Suggested: '.e(lcfirst($t['sign'])) : e($t['sign']) ?></div><?php endif ?></div>
      <?php if ($t['edit']): ?><input type="hidden" name="was[<?= $id ?>]" value="<?= e($t['status']) ?>"><div class="du-seg" role="radiogroup" aria-label="Status of <?= e($t['title']) ?>"><?php foreach (DayUpdate::CHOICES as $k => $l): $off = $k === 'done' && $t['wait'] && $t['status'] !== 'done'; ?><label<?= $off ? ' class="off" title="'.e($t['sign']).'"' : '' ?>><input class="sr" type="radio" name="task[<?= $id ?>]" value="<?= $k ?>"<?= checked($c === $k) ?><?= $off ? ' disabled' : '' ?>><span><?= e($l) ?></span></label><?php endforeach ?></div>
      <?php else: ?><span class="pill pill-<?= e(PS::TASK_COLORS[$t['status']]) ?>"><?= e(PS::TASK_STATUSES[$t['status']]) ?></span><?php endif ?></div>
    <?php endforeach ?></div>
  </section>
  <?php endif ?>
  <div class="form-bar"><span class="hint"><?= $to !== '' ? 'Goes to '.e($to).'.' : '' ?><?= $tasks ? ' Task changes are saved with it.' : '' ?></span><button class="btn primary"><?= icon('send', 'sm') ?> <?= $r ? ($rejected ? 'Send again' : 'Save changes') : 'Send update' ?></button></div>
</form>
<?php endif ?>
</div>
