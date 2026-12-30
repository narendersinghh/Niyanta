<?php
use Modules\Projects\Services\ReadyTasks as RT;
/* The rows are sent in the order they stand in; js/projects.js adds, moves, fills and counts them. */
if (is_array($o = old('tasks', null))) { $rows = array_map(static fn ($r) => ['person' => null, 'active' => true, 'after' => !empty($r['after'])] + array_map(static fn ($v) => is_scalar($v) ? (string) $v : '', (array) $r) + ['title' => '', 'description' => '', 'assignee_id' => '', 'days' => 1, 'hours' => ''], array_values($o)); }
$people += array_column(array_filter($rows, static fn ($r) => $r['person'] && !$r['active']), 'person', 'assignee_id');
$n = count($rows); if (!$n) { $rows = array_fill(0, 3, ['title' => '', 'description' => '', 'assignee_id' => '', 'days' => 1, 'hours' => '', 'after' => true]); }
$row = static function (array $r, string $i) use ($people): string { $nm = 'tasks['.$i.']'; ob_start(); ?>
<li class="rt-row" data-rt-row>
  <span class="rt-no"><span class="rt-grip" data-rt-grip aria-hidden="true" title="Drag to move"><?= icon('menu', 'sm') ?></span><b data-rt-n></b></span>
  <div class="rt-what"><input type="text" name="<?= $nm ?>[title]" value="<?= e($r['title']) ?>" maxlength="255" placeholder="What has to be done" aria-label="Task" autocomplete="off">
    <button type="button" class="rt-more" data-rt-more aria-expanded="false"><?= icon('file-text', 'sm') ?><span data-rt-text>Add details</span></button>
    <textarea name="<?= $nm ?>[description]" rows="3" maxlength="5000" hidden placeholder="What is finished at the end" aria-label="Details" data-write="details of a task"><?= e($r['description']) ?></textarea></div>
  <label class="rt-f rt-who"><span>Person</span><select name="<?= $nm ?>[assignee_id]" data-find aria-label="Person"><option value="">Nobody yet</option><?php foreach ($people as $id => $p): ?><option value="<?= (int) $id ?>"<?= selected($id, $r['assignee_id']) ?>><?= e($p) ?></option><?php endforeach ?></select></label>
  <label class="rt-f"><span>Days</span><input type="number" name="<?= $nm ?>[days]" min="1" max="<?= RT::MAX_DAYS ?>" step="1" inputmode="numeric" value="<?= e((string) $r['days']) ?>" aria-label="Working days"></label>
  <label class="rt-f"><span>Hours</span><input type="number" name="<?= $nm ?>[hours]" min="0" max="9999" step="any" inputmode="decimal" value="<?= e((string) $r['hours']) ?>" placeholder="-" aria-label="Estimated hours"></label>
  <label class="check rt-after"><input type="checkbox" name="<?= $nm ?>[after]" value="1"<?= checked($r['after']) ?>><span>After the task above</span></label>
  <span class="rt-day" data-rt-day></span>
  <span class="rt-acts"><button type="button" class="btn icon sm ghost" data-rt-up aria-label="Move up" title="Move up"><?= icon('chevron-down', 'sm') ?></button><button type="button" class="btn icon sm ghost" data-rt-down aria-label="Move down" title="Move down"><?= icon('chevron-down', 'sm') ?></button><button type="button" class="btn icon sm ghost" data-rt-del aria-label="Remove task" title="Remove"><?= icon('trash', 'sm') ?></button></span>
</li>
<?php return (string) ob_get_clean(); };
$actions = ($projects ? '<button type="button" class="btn ghost" data-modal="rt-copy">'.icon('copy', 'sm').' Copy from a project</button>' : '').($ai ? '<button type="button" class="btn gor-b" data-rt-suggest="services/'.(int) $s['id'].'/tasks/suggest">'.icon('goraiya').' <span>Suggest with Goraiya</span></button>' : '');
?>
<div class="pj">
<?= partial('partials/page_head', ['title' => $s['name'].': ready tasks', 'subtitle' => 'Every new project of this service starts with these tasks.', 'crumbs' => [['Work'], ['Projects', '/projects'], ['Services', '/services'], ['Ready tasks']], 'actions' => $actions]) ?>
<form method="post" action="<?= e(url('/services/'.$s['id'].'/tasks')) ?>" data-rt data-max="<?= RT::MAX ?>"><?= csrf_field() ?>
  <section class="card rt-card">
    <?php if ($er = errors()['tasks'] ?? null): ?><div class="alert error"><?= icon('alert') ?><div><?= e($er) ?></div></div><?php endif ?>
    <div class="rt-row rt-head" aria-hidden="true"><span></span><span>Task</span><span>Person</span><span>Days</span><span>Hours</span><span>After the task above</span><span>Plan</span><span></span></div>
    <ol class="rt-list" data-rt-list><?php foreach (array_values($rows) as $i => $r): ?><?= $row($r, (string) $i) ?><?php endforeach ?></ol>
    <div class="rt-foot"><button type="button" class="btn soft" data-rt-add><?= icon('plus', 'sm') ?> Add task</button><button type="button" class="rt-help" data-modal="rt-how"><?= icon('info', 'sm') ?> How days and people work</button></div>
    <template data-rt-tpl><?= $row(['title' => '', 'description' => '', 'assignee_id' => '', 'days' => 1, 'hours' => '', 'after' => true], '__') ?></template>
  </section>
  <div class="form-bar"><span class="hint rt-sum" data-rt-sum role="status"></span><a class="btn ghost" href="<?= e(url('/services')) ?>">Cancel</a><button class="btn primary"><?= icon('check', 'sm') ?> Save list</button></div>
</form>
<dialog class="modal" id="rt-how" aria-label="How days and people work"><div class="modal-head"><h3>How days and people work</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div><div class="modal-body">
  <p><b>Days.</b> Working days the task takes. Day 1 is the first day of the project. Days off and holidays are skipped.</p>
  <p><b>After the task above.</b> With the tick, the task starts when everything above it is planned to be finished, and it waits for it. Without the tick, it runs at the same time as the task above.</p>
  <p><b>Person.</b> Gets the task in every new project and joins its team. When a task is done, the next person is told that they can start.</p>
  <p class="mb0"><b>Projects that run already</b> stay as they are. On their board, open the menu and choose “Add ready tasks”.</p>
</div></dialog>
<?php if ($projects): ?><dialog class="modal" id="rt-copy" aria-label="Copy from a project"><div class="modal-head"><h3>Copy from a project</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div><form class="modal-body form" method="post" data-rt-copy="services/<?= (int) $s['id'] ?>/tasks/copy">
  <div class="field"><label for="rt-pr">Project</label><select id="rt-pr" name="project" required><option value="">Choose a project</option><?php foreach ($projects as $pid => $pn): ?><option value="<?= (int) $pid ?>"><?= e($pn) ?></option><?php endforeach ?></select><div class="hint">Its tasks replace the ones in the form. Nothing is saved until you press Save list.</div></div>
  <div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary"><?= icon('copy', 'sm') ?> Fill in the list</button></div>
</form></dialog><?php endif ?>
</div>
