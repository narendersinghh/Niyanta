<?php use Modules\Notices\Services\Notices as N;
[$one, , $ic, $col] = N::KINDS[$n['kind']]; $id = (int) $n['id']; $changed = strtotime($n['updated_at']) - strtotime($n['created_at']) > 60;
$size = static fn ($b) => $b >= 1048576 ? round($b / 1048576, 1).' MB' : max(1, (int) round($b / 1024)).' KB';
$act = $edit ? '<a class="btn ghost" href="'.e(url('/notices/'.$id.'/edit')).'">'.icon('edit', 'sm').' Edit</a><form method="post" action="'.e(url('/notices/'.$id.'/delete')).'" data-confirm="Delete “'.e($n['title']).'” for everyone? This cannot be undone.">'.csrf_field().'<button class="btn danger">'.icon('trash', 'sm').' Delete</button></form>' : ''; ?>
<?= partial('partials/page_head', ['title' => $n['title'], 'subtitle' => '', 'crumbs' => [['Notices & guides', '/notices'], [$one]], 'actions' => $act]) ?>
<div class="nc-read<?= $edit ? ' has-side' : '' ?>">
  <article class="card">
    <header class="nc-by"><?= avatar($n['author'], $n['author_avatar'], 'sm') ?><div class="grow"><b><?= e($n['author'] ?? 'Former colleague') ?></b><div class="xs muted"><?= e(fdate($n['created_at'])) ?><?= $changed ? ' · changed '.e(ago($n['updated_at'])) : '' ?></div></div><span class="pill pill-<?= $col ?>"><?= icon($ic, 'sm') ?> <?= e($one) ?></span></header>
    <?php if ($n['body_html'] !== ''): ?><div class="rte-doc nc-body"><?= $n['body_html'] ?></div><?php endif ?>
    <?php if ($files): ?><div class="nc-files"><?php foreach ($files as $f): ?><a class="nc-file" href="<?= e(url('/files/'.$f['id'].'/view')) ?>" target="_blank" rel="noopener"><?= icon('paperclip', 'sm') ?><span class="grow truncate"><?= e($f['original_name']) ?></span><span class="xs muted"><?= e($size($f['size'])) ?></span></a><?php endforeach ?></div><?php endif ?>
  </article>
  <?php if ($edit): ?><aside class="stack"><div class="card">
    <div class="card-head"><h3>Who sees it</h3></div>
    <p class="mb0"><b><?= e(N::audience($n, $me)) ?></b></p><?php $c = count($to); if ($c): ?><p class="small muted mb0"><?= $opened ?> of <?= $c ?> opened it</p><div class="progress mt"><span style="width:<?= (int) round($opened / $c * 100) ?>%"></span></div><?php else: ?><p class="small muted mb0">Nobody at the moment.</p><?php endif ?>
    <?php if ($names): ?><div class="nc-names"><?php foreach ($names as $p): ?><span class="chip"><?= avatar($p['name'], $p['avatar'], 'xs') ?> <?= e($p['name']) ?></span><?php endforeach ?></div><?php endif ?>
  </div></aside><?php endif ?>
</div>
