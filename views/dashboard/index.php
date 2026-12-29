<?php $u = user(); $h = (int) date('G'); $greet = $h < 12 ? 'Good morning' : ($h < 17 ? 'Good afternoon' : 'Good evening');
$quick = array_filter([
  can('todos.use') ? ['/todos', 'check-square', 'My tasks'] : (can('projects.view') ? ['/tasks', 'check-square', 'My tasks'] : null),
  can('attendance.track') ? ['/time', 'timer', 'Time tracking'] : null,
  can('crm.finance.manage') ? ['/invoices/create', 'receipt', 'New invoice'] : null,
  can('crm.clients.manage') ? ['/clients/create', 'briefcase', 'New client'] : null,
  can('hr.leave.request') ? ['/hr/leave', 'umbrella', 'Request leave'] : null], static fn ($q) => $q && route_on($q[0])); ?>
<div class="dash">
<div class="dash-top<?= $widgets['hero'] ? '' : ' one' ?>">
<section class="card hero dash-hero">
  <div>
    <span class="pill"><?= icon('calendar', 'sm') ?> <?= e(date('l, d F Y')) ?></span>
    <h1 class="mt"><?= e($greet) ?>, <?= e(explode(' ', $u['name'])[0]) ?>!&nbsp;👋</h1>
    <p class="mb0">Here's what's happening across your workspace today.</p>
    <?php if ($quick): ?><div class="hero-actions"><?php foreach (array_slice($quick, 0, 4) as [$href, $ic, $label]): ?><a class="btn ghost sm" href="<?= e(url($href)) ?>"><?= icon($ic, 'sm') ?> <?= e($label) ?></a><?php endforeach ?></div><?php endif ?>
  </div>
  <?= illus('dashboard-hero') ?>
</section>
<?php foreach ($widgets['hero'] as $w): ?><?= $w['html'] ?><?php endforeach ?>
</div>
<div class="grid g-side">
  <div class="stack">
<div class="da">
<?php if ($attention): ?>
<?php $hot = array_values(array_filter($attention, static fn ($a) => $a['red'])); $rest = array_values(array_filter($attention, static fn ($a) => !$a['red'])); $c = count($hot); $num = static fn ($a) => $a['n'] === '!' ? '!' : ($a['n'] > 99 ? '99+' : (string) $a['n']); ?>
<section class="card attn" aria-labelledby="attn-t"><div class="attn-h"><h2 id="attn-t">Needs your attention</h2><?php if ($hot): ?><span class="pill pill-red"><?= $c ?> urgent</span><?php endif ?></div>
  <?php if ($hot): ?><div class="attn-u" style="--n:<?= $c < 6 ? $c : (int) ceil($c / 2) ?>"><?php foreach ($hot as $a): ?><a class="attn-i" href="<?= e(url($a['url'])) ?>"><span class="attn-n"><?= e($num($a)) ?></span><span class="attn-ic"><?= icon($a['icon'], 'sm') ?></span><span class="attn-t"><b><?= e($a['label']) ?></b><?php if ($a['sub'] !== ''): ?><small><?= e($a['sub']) ?></small><?php endif ?></span></a><?php endforeach ?></div><?php endif ?>
  <?php if ($rest): ?><div class="attn-m"><?php foreach ($rest as $a): ?><a class="attn-p" href="<?= e(url($a['url'])) ?>"<?= $a['sub'] !== '' ? ' title="'.e($a['sub']).'"' : '' ?>><?= icon($a['icon'], 'sm') ?> <?= e($a['label']) ?> <i><?= e($num($a)) ?></i></a><?php endforeach ?></div><?php endif ?>
</section>
<?php else: ?><div class="card attn-ok"><?= icon('check-circle') ?> Nothing urgent right now.</div><?php endif ?>
</div>
<?php if ($widgets['kpis']): ?><div class="dk"><div class="grid g4 kpi-row"><?php foreach ($widgets['kpis'] as $w): ?><?= $w['html'] ?><?php endforeach ?></div></div><?php endif ?>
<?php $cards = static function (array $l): void { foreach ($l as $w): ?><div class="dw" style="order:<?= (int) $w['order'] ?>"><?= $w['html'] ?></div><?php endforeach; }; $cards($widgets['main']) ?>
    <?php if (!$widgets['main'] && !$widgets['kpis']): ?><div class="card"><?= empty_state('Your dashboard is ready', 'Features you have access to will show their highlights here.', 'empty-box') ?></div><?php endif ?>
  </div>
  <?php if ($widgets['side']): ?><div class="stack"><?php $cards($widgets['side']) ?></div><?php endif ?>
</div>
</div>
