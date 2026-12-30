<?php
use Core\Storage;
/* One folder the client can see. Files are served by ClientPortalController::file(), which checks link, client, project and folder again. */
$media = array_filter($fp['items'], static fn ($f) => in_array(Storage::kind((string) $f['mime']), ['image', 'video'], true)); $other = array_diff_key($fp['items'], $media);
?>
<div class="cp-hello"><a class="cp-back" href="<?= e(url($base).'#folders') ?>"><?= icon('chevron-left', 'sm') ?> Back</a><h1><?= e($title) ?></h1><p class="muted"><?= e($d['project']) ?> · <?= e(plural($fp['total'], 'file')) ?></p></div>
<section class="card">
  <?php if (!$fp['items']): ?><p class="muted mb0">There are no files in this folder yet.</p><?php endif ?>
  <?php if ($media): ?><div class="fl-grid"><?php foreach ($media as $f): $v = Storage::kind((string) $f['mime']) === 'video'; $u = url($base.'/files/'.$f['id']); ?>
    <figure class="fl-tile"><a class="fl-thumb<?= $v ? ' vid' : '' ?>" href="<?= e($u) ?>" target="_blank" rel="noopener noreferrer" data-view="<?= $v ? 'video' : 'image' ?>" data-name="<?= e($f['original_name']) ?>" data-get="<?= e($u.'?dl=1') ?>" aria-label="Open <?= e($f['original_name']) ?>"><?= $v ? '<span class="fl-play">'.icon('play').'</span>' : '<img src="'.e($u).'" alt="" loading="lazy" decoding="async">' ?></a>
      <figcaption><span class="grow"><b class="truncate" title="<?= e($f['original_name']) ?>"><?= e($f['original_name']) ?></b><span class="xs muted"><?= e(size_text((int) $f['size'])) ?></span></span><a class="btn icon sm ghost" href="<?= e($u.'?dl=1') ?>" aria-label="Download <?= e($f['original_name']) ?>" title="Download"><?= icon('download', 'sm') ?></a></figcaption></figure>
  <?php endforeach ?></div><?php endif ?>
  <?php if ($other): ?><div class="file-list<?= $media ? ' mt' : '' ?>"><?php foreach ($other as $f): ?><?= partial('projects::partials/file_row', ['f' => $f, 'meta' => e(fdate($f['created_at'])), 'view' => $base.'/files/'.$f['id'], 'get' => $base.'/files/'.$f['id'].'?dl=1']) ?><?php endforeach ?></div><?php endif ?>
  <?= $fp['pages'] > 1 ? '<div class="mt">'.pager($fp).'</div>' : '' ?>
  <?php if ($open): ?><a class="btn soft mt" href="<?= e(url($base).($d['is_inbox'] ? '?project_id='.$d['project_id'] : '?folder='.$d['id']).'#send') ?>"><?= icon('upload', 'sm') ?> Add files</a><?php endif ?>
</section>
