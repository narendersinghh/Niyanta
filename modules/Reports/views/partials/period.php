<?php use Modules\Reports\Services\Ui;
/** Period bar: presets, steps and a custom range. Needs $p (Period), $path (report path), $extra (query values to keep). */
$extra ??= []; $go = static fn (array $q) => url('/reports/'.$path.'?'.http_build_query($q + $extra)); $prev = $p->step(-1); $next = $p->step(1); $preset = in_array(true, array_column($p->presets(), 2), true); ?>
<div class="rp-period">
  <nav class="tabs" aria-label="Period"><?php foreach ($p->presets() as [$l, $q, $on]): ?><a href="<?= e($go($q)) ?>"<?= $on ? ' class="active" aria-current="true"' : '' ?>><?= e($l) ?></a><?php endforeach ?></nav>
  <span class="rp-step"><a class="btn icon sm ghost" href="<?= e($go($prev)) ?>" title="Earlier" aria-label="Earlier period"><?= icon('chevron-left', 'sm') ?></a><b><?= e($p->label()) ?></b><?php if ($next): ?><a class="btn icon sm ghost" href="<?= e($go($next)) ?>" title="Later" aria-label="Later period"><?= icon('chevron-right', 'sm') ?></a><?php else: ?><span class="btn icon sm ghost off" aria-hidden="true"><?= icon('chevron-right', 'sm') ?></span><?php endif ?></span>
  <form class="rp-range<?= $preset ? '' : ' on' ?>" method="get" action="<?= e(url('/reports/'.$path)) ?>"><input type="hidden" name="p" value="custom"><?php foreach ($extra as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach ?>
    <input type="date" name="from" value="<?= e($p->from) ?>" max="<?= e($p->today) ?>" aria-label="From" required><span class="muted">to</span><input type="date" name="to" value="<?= e($p->end) ?>" aria-label="To" required><button class="btn sm ghost">Show</button></form>
</div>
