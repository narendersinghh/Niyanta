<?php
/* One file as a row: $f (id, original_name, mime, size), $meta (html), $before / $after (html), $view / $get (own addresses, e.g. the client's page). */
$x = strtolower(pathinfo((string) $f['original_name'], PATHINFO_EXTENSION) ?: 'file');
$kind = \Core\Storage::kind((string) ($f['mime'] ?? ''));
$tone = match (true) { $x === 'pdf' => 'x-pdf', in_array($x, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'heic'], true) => 'x-img', in_array($x, ['doc', 'docx', 'txt', 'rtf', 'odt', 'ppt', 'pptx', 'mp3', 'm4a', 'wav', 'ogg'], true) => 'x-doc', in_array($x, ['xls', 'xlsx', 'csv', 'ods'], true) => 'x-sheet', $x === 'zip' => 'x-zip', default => '' };
$view ??= '/files/'.$f['id'].'/view'; $get ??= '/files/'.$f['id'];
?>
<div class="file-item"><?= $before ?? '' ?><span class="file-ext <?= $tone ?>"><?= $kind === 'audio' ? icon('play', 'sm') : e(mb_strtoupper(mb_substr($x, 0, 4))) ?></span><div class="grow"><a class="b truncate" href="<?= e(url($view)) ?>" target="_blank" rel="noopener"<?= $kind ? ' data-view="'.$kind.'" data-name="'.e($f['original_name']).'" data-get="'.e(url($get)).'"' : '' ?>><?= e($f['original_name']) ?></a><?php if (($meta ?? '') !== ''): ?><div class="xs muted"><?= $meta ?></div><?php endif ?></div><span class="xs muted num-r"><?= e(size_text((int) $f['size'])) ?></span><a class="btn icon sm ghost" href="<?= e(url($get)) ?>" aria-label="Download <?= e($f['original_name']) ?>" title="Download"><?= icon('download', 'sm') ?></a><?= $after ?? '' ?></div>
