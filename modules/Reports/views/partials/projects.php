<?php use Modules\Reports\Services\{Charts, Reports, Ui};
/** Projects table (tab and detail pages). Needs $rows, $p; $compact hides the manager / client columns that the page already says. */
$hide ??= []; $has = static fn (string $k) => array_filter($rows, static fn ($r) => isset($r[$k])) !== []; $time = $has('hours'); $cl = $has('client') && !in_array('client', $hide, true); $mgr = !in_array('manager', $hide, true); $sort = !empty($sortable); ?>
<div class="table-wrap"><table class="table"<?= $sort ? ' data-rp-table' : '' ?>><thead><tr><th>Project</th><?php if ($mgr): ?><th class="t-opt">Manager</th><?php endif ?><th>Progress</th><th>Tasks</th><?php if (!$hide): ?><th class="t-opt">Milestones</th><?php endif ?><th>Overdue</th><?php if ($time): ?><th class="t-opt">Hours</th><?php endif ?><th>Deadline</th><th>Status</th></tr></thead><tbody>
<?php foreach ($rows as $r): $t = $r['tasks']; $n = array_sum($r['by_status']); ?><tr data-row data-h="<?= e($r['health'][0]) ?>">
  <td data-sort="<?= e(mb_strtolower($r['name'])) ?>"><a class="row-link" href="<?= e(Ui::url('projects/'.(int) $r['id'], $p)) ?>"><?= e($r['name']) ?></a><?php if ($cl && $r['client']): ?><span class="t-sub"><?= e($r['client']) ?></span><?php endif ?></td>
  <?php if ($mgr): ?><td data-sort="<?= e(mb_strtolower($r['manager'] ?? '')) ?>"><?= $r['manager'] ? '<span class="rp-who">'.avatar($r['manager'], $r['manager_avatar'], 'sm').'<span>'.e($r['manager']).'</span></span>' : '<span class="muted">Nobody</span>' ?></td><?php endif ?>
  <td data-sort="<?= (int) $r['progress'] ?>"><?= Ui::progress($r['progress']) ?></td>
  <td data-sort="<?= $n ?>"><span class="rp-ts"><?= Charts::split(array_map(static fn ($k, $d) => [$d[0], $r['by_status'][$k], $d[1]], array_keys(Charts::STATUS), Charts::STATUS)) ?><b><?= (int) $r['by_status']['done'] ?> of <?= $n ?></b></span><span class="t-sub"><?= (int) $t['done'] ?> finished in this period</span></td>
  <?php if (!$hide): ?><td data-sort="<?= (int) $r['ms_done'] ?>"><?= $r['ms'] ? (int) $r['ms_done'].' of '.(int) $r['ms'].($r['ms_late'] ? '<span class="t-sub rp-late">'.(int) $r['ms_late'].' late</span>' : ($r['ms_next'] ? '<span class="t-sub">Next '.e(fdate($r['ms_next'])).'</span>' : '')) : '<span class="muted">-</span>' ?></td><?php endif ?>
  <td data-sort="<?= (int) $t['overdue'] ?>"><?= $t['overdue'] ? '<b class="rp-late">'.(int) $t['overdue'].'</b>' : '0' ?></td>
  <?php if ($time): ?><td data-sort="<?= (int) $r['hours']['cur'] ?>"><?= e(Ui::h($r['hours']['cur'])) ?></td><?php endif ?>
  <td data-sort="<?= e($r['deadline'] ?? '9999') ?>"><?= Ui::deadline($r['deadline'], $p->today, $r['status']) ?></td>
  <td data-sort="<?= e($r['health'][0]) ?>"><?= Ui::status($r['health']) ?></td></tr><?php endforeach ?></tbody></table></div>
