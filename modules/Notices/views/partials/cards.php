<?php /* Cards of notices. $rows (Notices::listSql), $me signed-in id, $who whose "new" marks these are */ use Modules\Notices\Services\Notices as N; $who ??= $me; ?>
<div class="nc-grid"><?php foreach ($rows as $n): [$one, , $ic, $col] = N::KINDS[$n['kind']]; $new = (bool) $n['is_new']; ?>
  <a class="card nc<?= $new ? ' new' : '' ?>" href="<?= e(url('/notices/'.$n['id'])) ?>">
    <span class="nc-ic bg-<?= $col ?>"><?= icon($ic) ?></span>
    <span class="nc-b"><span class="nc-t"><b><?= e($n['title']) ?></b><?php if ((int) $n['pinned']): ?><span class="nc-pin" title="Pinned"><?= icon('pin', 'sm') ?></span><?php endif ?><?php if ($new): ?><span class="pill pill-peach"><?= $who === $me ? 'New' : 'Not opened' ?></span><?php endif ?></span>
      <?php if (trim((string) $n['body_text']) !== ''): ?><span class="nc-x"><?= e(preg_replace(['/\s*\n\s*/u', '/\s+/u'], [' · ', ' '], trim($n['body_text']))) ?></span><?php endif ?>
      <span class="nc-m"><span><?= e($one) ?></span><span><?= e(N::audience($n, $me)) ?></span><?php if ((int) $n['files']): ?><span><?= icon('paperclip', 'sm') ?> <?= (int) $n['files'] ?></span><?php endif ?><span><?= e($n['author'] ?? 'Former colleague') ?>, <?= e(fdate($n['updated_at'])) ?></span></span></span>
  </a><?php endforeach ?></div>
