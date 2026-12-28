<?php use Modules\Reports\Services\{Charts, Ui};
/** One project manager on the first tab. Needs $r, $p, $unread. */ $t = $r['tasks'] ?? null; $x = $r['projects'] ?? null; $u = Ui::url('managers/'.(int) $r['id'], $p); ?>
<article class="card rp-pm" data-row data-h="<?= e($r['health'][0]) ?>" data-name="<?= e(mb_strtolower($r['name'])) ?>">
  <header><?= avatar($r['name'], $r['avatar'], '') ?><div class="grow"><h3><a href="<?= e($u) ?>"><?= e($r['name']) ?></a></h3><span class="muted small"><?= e($r['designation'] ?: $r['role']) ?></span></div><?= Ui::status($r['health']) ?></header>
  <?= Ui::reasons($r['health']) ?>
  <?php if ($t): ?><div class="rp-due"><div class="between flex"><span class="small b">Tasks due in this period</span><span class="small"><?= $t['rate'] === null ? '<span class="muted">Nothing was due</span>' : '<b>'.$t['rate'].'%</b> on time '.Ui::delta($t['rate'], $t['rate_prev'], true, true, $t['rate_prev'].'%') ?></span></div><?= Charts::due($t, null, 'tall') ?></div><?php endif ?>
  <dl class="rp-dl">
    <?php if ($x): ?><div><dt>Projects</dt><dd><b><?= (int) $x['active'] ?></b> active</dd><small><?= $x['overdue'] ? '<span class="rp-late">'.(int) $x['overdue'].' late</span>' : 'None late' ?><?= $x['on_hold'] ? ', '.(int) $x['on_hold'].' on hold' : '' ?></small></div>
    <div><dt>Average progress</dt><dd><?= Ui::progress($x['open_n'] ? $x['progress'] : null) ?></dd></div>
    <div><dt>Tasks finished</dt><dd><b><?= (int) $t['done'] ?></b> <?= Ui::delta($t['done'], $t['done_prev'], true, false, (string) $t['done_prev']) ?></dd><small><?= (int) $t['open'] ?> open</small></div>
    <div><dt>Overdue now</dt><dd><b<?= $t['overdue'] ? ' class="rp-late"' : '' ?>><?= (int) $t['overdue'] ?></b> <?= $t['overdue'] === 1 ? 'task' : 'tasks' ?></dd></div><?php endif ?>
    <?php if (isset($r['hours'])): ?><div><dt>Hours</dt><dd><b><?= e(Ui::h($r['hours']['cur'])) ?></b> own</dd><?php if (isset($r['team_hours'])): ?><small><?= e(Ui::h($r['team_hours']['cur'])) ?> on their projects</small><?php endif ?></div><?php endif ?>
    <?php if (isset($r['meetings'])): ?><div><dt>Meetings</dt><dd><b><?= (int) $r['meetings']['held'] ?></b> held</dd><small><?= (int) $r['meetings']['planned'] ?> planned</small></div><?php endif ?>
    <?php if (isset($r['clients'])): ?><div><dt>Clients</dt><dd><b><?= (int) $r['clients'] ?></b> <?= $r['clients'] === 1 ? 'client' : 'clients' ?></dd><small><?= e(Ui::n((int) $r['logs']['cur'], 'update')) ?> logged</small></div><?php endif ?>
    <?php if (isset($r['waiting'])): ?><div><dt>Work reports</dt><dd><b><?= (int) $r['reviewed'] ?></b> reviewed</dd><small><?= (int) $r['waiting'] ?> waiting</small></div><?php endif ?>
  </dl>
  <footer><span class="muted small"><?= icon('activity', 'sm') ?> <?= $r['last_active'] ? 'Last active '.e(ago($r['last_active'])) : 'No activity yet' ?><?= $unread ? ' · '.e(Ui::n($unread, 'unread note')) : '' ?></span><span class="flex"><?= Ui::noteButton($r) ?><a class="btn sm soft" href="<?= e($u) ?>">Open report</a></span></footer>
</article>
