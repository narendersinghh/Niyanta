<?php $u = user(); $h = (int) date('G'); $greet = $h < 12 ? 'Good morning' : ($h < 17 ? 'Good afternoon' : 'Good evening');
$quick = array_filter([
  can('todos.use') ? ['/todos', 'check-square', 'My tasks'] : (can('projects.view') ? ['/tasks', 'check-square', 'My tasks'] : null),
  can('attendance.track') ? ['/time', 'timer', 'Time tracking'] : null,
  can('crm.finance.manage') ? ['/invoices/create', 'receipt', 'New invoice'] : null,
  can('crm.clients.manage') ? ['/clients/create', 'briefcase', 'New client'] : null,
  can('hr.leave.request') ? ['/hr/leave', 'umbrella', 'Request leave'] : null], static fn ($q) => $q && route_on($q[0])); ?>
<div class="dash">
<section class="card hero dash-hero mb">
  <div><h1><?= e($greet) ?>, <?= e(explode(' ', $u['name'])[0]) ?>! 👋</h1><p><?= e(date('l, d F Y')) ?></p></div>
  <?php if ($quick): ?><div class="hero-actions"><?php foreach (array_slice($quick, 0, 4) as [$href, $ic, $label]): ?><a class="btn ghost sm" href="<?= e(url($href)) ?>"><?= icon($ic, 'sm') ?> <?= e($label) ?></a><?php endforeach ?></div><?php endif ?>
</section>
<?php if ($attention): ?>
<section class="card attn mb" aria-labelledby="attn-t"><div class="attn-h"><h2 id="attn-t">Needs your attention</h2><span class="pill pill-<?= $attention[0]['red'] ? 'red' : 'lemon' ?>"><?= count($attention) ?></span></div>
  <div class="attn-g"><?php foreach ($attention as $a): ?><a class="attn-i<?= $a['red'] ? ' red' : '' ?>" href="<?= e(url($a['url'])) ?>"><span class="attn-n"><?= e($a['n'] === '!' ? '!' : ($a['n'] > 99 ? '99+' : $a['n'])) ?></span><span class="grow"><b><?= e($a['label']) ?></b><?php if ($a['sub'] !== ''): ?><small><?= e($a['sub']) ?></small><?php endif ?></span><?= icon($a['icon'], 'sm') ?></a><?php endforeach ?></div>
</section>
<?php else: ?><div class="card attn-ok mb"><?= icon('check-circle') ?> Nothing urgent right now. You are all caught up.</div><?php endif ?>
<?php foreach ($widgets['top'] ?? [] as $w): ?><div class="mb"><?= $w['html'] ?></div><?php endforeach ?>
<?php if ($widgets['kpis']): ?><div class="grid g4 mb kpi-row"><?php foreach ($widgets['kpis'] as $w): ?><?= $w['html'] ?><?php endforeach ?></div><?php endif ?>
<div class="grid g-side">
<?php foreach (['main', 'side'] as $z): ?>
  <div class="stack"><?php foreach ($widgets[$z] as $w): ?><div class="dw" style="order:<?= (int) $w['order'] ?>"><?= $w['html'] ?></div><?php endforeach ?>
    <?php if ($z === 'main' && !$widgets['main'] && !$widgets['kpis']): ?><div class="card"><?= empty_state('Your dashboard is ready', 'Features you have access to will show their highlights here.', 'empty-box') ?></div><?php endif ?>
  </div>
<?php endforeach ?>
</div>
</div>
