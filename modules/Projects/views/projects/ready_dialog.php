<?php
/* "Add ready tasks" on the board and the list: tasks of the project's services that it does not have yet ($ready from ReadyTasks::missing()). */
[$n, $days, $there] = $ready; $names = array_column($prServices, 'name'); $names = array_slice($names, 0, 3); $first = max(date('Y-m-d'), (string) $pr['start_date']);
?>
<dialog class="modal" id="rt-add" aria-label="Add ready tasks"><div class="modal-head"><h3>Add ready tasks</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
<form class="modal-body form" method="post" action="<?= e(url('/projects/'.$pr['id'].'/ready-tasks')) ?>"><?= csrf_field() ?><?= Modules\Projects\Services\ProjectService::returnField() ?>
  <p><b><?= e(plural($n, 'task')) ?></b> from <?= e(implode(', ', $names)) ?>, about <?= e(plural($days, 'working day')) ?>. People and dates are set for you.<?= $there ? ' '.($there === 1 ? 'One task is here already and is left out.' : $there.' tasks are here already and are left out.') : '' ?></p>
  <div class="field"><label for="rt-start">First day</label><input id="rt-start" type="date" name="start_date" required value="<?= e($first) ?>"></div>
  <div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary"><?= icon('plus', 'sm') ?> Add <?= e(plural($n, 'task')) ?></button></div>
</form></dialog>
