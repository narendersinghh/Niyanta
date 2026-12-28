<?php use Modules\Notes\Services\Notes; ?>
<section class="card nt-w"><div class="card-head"><div><h3>Shared with you</h3><p class="xs muted mb0">Notes waiting for you to read</p></div><a class="btn sm ghost" href="<?= e(url('/notes?view=with_me')) ?>">All <?= icon('arrow-right', 'sm') ?></a></div>
<?php foreach ($rows as $n): [$h, $x] = Notes::heading($n['title'], $n['excerpt']); $new = $n['seen_rev'] === null; ?>
  <a class="nt-wi" href="<?= e(url('/notes/'.$n['id'])) ?>" data-c="<?= e($n['color']) ?>"><?= avatar($n['owner_name'], $n['owner_avatar'], 'sm') ?><span class="grow"><b class="truncate"><?= e($h) ?></b><span class="xs muted truncate"><?= e($n['owner_name']) ?> · <?= e(ago($new ? $n['created_at'] : $n['updated_at'])) ?></span><?php if ($new && $n['message'] !== ''): ?><span class="nt-wm">“<?= e($n['message']) ?>”</span><?php endif ?></span><span class="pill pill-<?= $new ? 'pink' : 'sky' ?>"><?= $new ? 'New' : 'Updated' ?></span></a>
<?php endforeach ?></section>
