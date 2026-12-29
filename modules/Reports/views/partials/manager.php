<?php use Modules\Reports\Services\{Charts, Tiles, Ui};
/** One manager on the first tab. Needs $r, $p, $unread. */ $t = $r['tasks'] ?? null; $u = Ui::url('managers/'.(int) $r['id'], $p); ?>
<article class="card rp-pm" data-row data-h="<?= e($r['health'][0]) ?>" data-name="<?= e(mb_strtolower($r['name'])) ?>">
  <header><?= avatar($r['name'], $r['avatar'], '') ?><div class="grow"><h3><a href="<?= e($u) ?>"><?= e($r['name']) ?></a></h3><span class="muted small"><?= e($r['designation'] ?: $r['role']) ?></span></div><?= Ui::status($r['health']) ?></header>
  <?= Ui::reasons($r['health']) ?>
  <?php if ($t): ?><div class="rp-due"><div class="between flex"><span class="small b"><?= $r['staff'] ? 'Tasks of the team' : 'Tasks on their projects' ?>, due in this period</span><span class="small"><?= $t['rate'] === null ? '<span class="muted">Nothing was due</span>' : '<b>'.$t['rate'].'%</b> on time '.Ui::delta($t['rate'], $t['rate_prev'], true, true, $t['rate_prev'].'%') ?></span></div><?= Charts::due($t, null, 'tall') ?></div><?php endif ?>
  <dl class="rp-dl"><?php foreach (Tiles::facts($r) as [$l, $v, $words, $late]): ?><div><dt><?= e($l) ?></dt><dd><b<?= $late ? ' class="rp-late"' : '' ?>><?= e($v) ?></b></dd><small><?= e($words) ?></small></div><?php endforeach ?>
  </dl>
  <footer><span class="muted small"><?= icon('activity', 'sm') ?> <?= $r['last_active'] ? 'Last active '.e(ago($r['last_active'])) : 'No activity yet' ?><?= $unread ? ' · '.e(Ui::n($unread, 'unread note')) : '' ?></span><span class="flex"><?= Ui::noteButton((int) $r['id']) ?><a class="btn sm soft" href="<?= e($u) ?>">Open report</a></span></footer>
</article>
