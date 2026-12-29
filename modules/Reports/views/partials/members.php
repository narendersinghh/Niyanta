<?php use Modules\Reports\Services\{Charts, Ui};
/** Team members table. Needs $rows, $p, $notes. */ $one = reset($rows); $work = isset($one['tasks']); $time = isset($one['hours']); $pr = isset($one['project_n']); $lv = isset($one['leave']); ?>
<div class="table-wrap"><table class="table" data-rp-table><thead><tr><th>Person</th><?php if ($work): ?><th>Finished</th><th>On time</th><th>Overdue</th><?php endif ?><?php if ($pr): ?><th class="t-opt">Projects</th><?php endif ?><?php if ($time): ?><th>Hours</th><th class="t-opt"><?= $lv ? 'Attendance' : 'Present' ?></th><?php elseif ($lv): ?><th>Leave</th><?php endif ?><th class="t-opt">Last active</th><th>Status</th><th class="actions" data-nosort><span class="sr">Note</span></th></tr></thead><tbody>
<?php foreach ($rows as $r): $t = $r['tasks'] ?? null; $ex = $r['expected'] ?? 0; $pc = $ex > 0 ? (int) round(100 * $r['hours'] / $ex) : null; ?><tr data-row data-h="<?= e($r['health'][0]) ?>">
  <td data-sort="<?= e(mb_strtolower($r['name'])) ?>"><?= Ui::person($r, 'members', $p, $r['designation'] ?: $r['role']) ?></td>
  <?php if ($work): ?><td data-sort="<?= (int) $t['done'] ?>"><b><?= (int) $t['done'] ?></b> <?= Ui::delta($t['done'], $t['done_prev'], true, false, (string) $t['done_prev']) ?><span class="t-sub"><?= (int) $t['open'] ?> open</span></td>
  <td data-sort="<?= $t['rate'] ?? -1 ?>"><?php if ($t['rate'] === null): ?><span class="muted">Nothing due</span><?php else: ?><b><?= $t['rate'] ?>%</b><?= Charts::due($t) ?><?php endif ?></td>
  <td data-sort="<?= (int) $t['overdue'] ?>"><?= $t['overdue'] ? '<b class="rp-late">'.(int) $t['overdue'].'</b>' : '0' ?></td><?php endif ?>
  <?php if ($pr): ?><td data-sort="<?= (int) $r['project_n'] ?>"><?= (int) $r['project_n'] ?></td><?php endif ?>
  <?php if ($time): ?><td data-sort="<?= (int) $r['hours'] ?>"><b><?= e(Ui::h($r['hours'])) ?></b><?php if ($ex > 0): ?><span class="t-sub">of <?= e(Ui::h($ex)) ?> (<?= $pc ?>%)</span><?php endif ?></td><td data-sort="<?= $r['present'] ?>"><?= e(Ui::days($r['present'])) ?><?php if ($lv && $r['leave']): ?><span class="t-sub"><?= e(Ui::days($r['leave'])) ?> leave</span><?php endif ?></td>
  <?php elseif ($lv): ?><td data-sort="<?= $r['leave'] ?>"><?= e(Ui::days($r['leave'])) ?></td><?php endif ?>
  <td data-sort="<?= e($r['last_active'] ?? '') ?>"><?= $r['last_active'] ? e(ago($r['last_active'])) : '<span class="muted">Not yet</span>' ?></td>
  <td data-sort="<?= e($r['health'][0]) ?>"><?= Ui::status($r['health']) ?><?php if (!empty($notes[(int) $r['id']])): ?><span class="t-sub"><?= e(Ui::n($notes[(int) $r['id']], 'unread note')) ?></span><?php endif ?></td>
  <td class="actions"><?= Ui::noteButton((int) $r['id'], 'performance', '', 'btn icon sm ghost', '') ?></td></tr><?php endforeach ?></tbody></table></div>
