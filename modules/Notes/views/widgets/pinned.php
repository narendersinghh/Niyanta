<?php use Modules\Notes\Services\Notes; ?>
<section class="card nt-w"><div class="card-head"><h3>Pinned notes</h3><a class="btn sm ghost" href="<?= e(url('/notes')) ?>">All <?= icon('arrow-right', 'sm') ?></a></div>
<?php foreach ($rows as $n): [$h] = Notes::heading($n['title'], $n['excerpt']); ?>
  <a class="nt-wi" href="<?= e(url('/notes/'.$n['id'])) ?>" data-c="<?= e($n['color']) ?>"><span class="nt-wp"><?= Notes::icon('pin') ?></span><span class="grow"><b class="truncate"><?= e($h) ?></b><span class="xs muted"><?= e(ago($n['updated_at'])) ?><?= $n['checks_total'] ? ' · '.(int) $n['checks_done'].' of '.(int) $n['checks_total'].' done' : '' ?></span></span></a>
<?php endforeach ?></section>
