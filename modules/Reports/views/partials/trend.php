<?php use Modules\Reports\Services\Charts;
/** Finished tasks and tracked hours over time: two small charts on the same dates, never two scales in one. Needs $trend, $p, $what. */
$per = $trend['unit']; ?>
<div class="card rp-trend"><div class="card-head"><h3><?= e($what) ?></h3><span class="muted small"><?= $p->days() < 2 ? 'Last 14 days' : 'Per '.e($per) ?></span></div>
<?php if ($trend['tasks'] === null && $trend['hours'] === null): ?><p class="muted mb0">Nothing to chart with the features switched on.</p><?php else: ?>
  <?php if ($trend['tasks'] !== null): ?><h4 class="rp-ct"><i class="s-lav"></i>Tasks finished <b><?= number_format(array_sum($trend['tasks'])) ?></b></h4><?= Charts::series('bar', $trend['labels'], $trend['tasks'], '', 'lav', 'Tasks finished', $per) ?><?php endif ?>
  <?php if ($trend['hours'] !== null): ?><h4 class="rp-ct"><i class="s-sky"></i>Hours tracked <b><?= number_format(array_sum($trend['hours'])) ?></b></h4><?= Charts::series('line', $trend['labels'], $trend['hours'], ' h', 'sky', 'Hours tracked', $per) ?><?php endif ?>
  <details class="rp-nums"><summary>Show the numbers</summary><div class="rp-numlist"><?php foreach ($trend['labels'] as $k => $l): ?><span><small><?= e($l) ?></small><?php if ($trend['tasks'] !== null): ?><b><?= (int) $trend['tasks'][$k] ?> <?= $trend['tasks'][$k] == 1 ? 'task' : 'tasks' ?></b><?php endif ?><?php if ($trend['hours'] !== null): ?><b><?= e((string) $trend['hours'][$k]) ?> h</b><?php endif ?></span><?php endforeach ?></div></details>
<?php endif ?></div>
