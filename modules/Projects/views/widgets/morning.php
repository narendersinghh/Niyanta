<?php /* Dashboard: the numbers of the morning summary and the three most urgent lines. */ $n = $r['n'];
$bits = [['done', 'finished', 'check-circle', 'lav'], ['late', 'late', 'alert', 'peach'], ['stuck', 'stuck', 'lock', 'peach'], ['today', 'due today', 'calendar', 'lav']]; ?>
<section class="card pj mo">
  <div class="card-head"><h3>Morning summary</h3><a class="btn sm ghost" href="<?= e(url('/projects/summary')) ?>">Open <?= icon('arrow-right', 'sm') ?></a></div>
  <div class="mo-nums"><?php foreach ($bits as [$k, $l, $ic, $c]): ?><a href="<?= e(url('/projects/summary').'#'.($k === 'done' ? 'finished' : $k)) ?>"><span class="sec-ic ac-<?= $c ?>"><?= icon($ic) ?></span><span><b><?= (int) $n[$k] ?></b> <?= $l ?></span></a><?php endforeach ?></div>
  <?php if ($lines): ?><ul class="mo-list"><?php foreach ($lines as $t): ?><li class="mo-row"><?= $t['uid'] ? avatar($t['who'], $t['avatar'], 'sm') : '<span class="mo-ic">'.icon('user', 'sm').'</span>' ?><span class="mo-t"><a href="<?= e(url($t['url'])) ?>"><?= e($t['title']) ?></a><small><?= e(($t['who'] ?: 'Nobody assigned').' · '.($t['project'] ?: ($t['note'] ?: 'No project'))) ?></small></span><?= isset($t['days']) ? '<span class="pill pill-red">'.plural($t['days'], 'day').' late</span>' : '<span class="pill pill-peach">Stuck</span>' ?></li><?php endforeach ?></ul><?php endif ?>
</section>
