<?php
/* History of a written document. $d row, $list (versions, newest first), $v (the one shown, null when never published), $pdf (check of $v) */
$id = (int) $d['id']; $base = '/hr/documents/'.$id; $cur = $d['status'] === 'published' ? (int) $d['version'] : 0;
?>
<div class="no-print"><?= partial('partials/page_head', ['title' => 'History', 'subtitle' => 'Every published version of “'.$d['title'].'”.', 'crumbs' => [['Company documents', '/hr/documents'], [$d['title'], $base], ['History']], 'actions' => '<a class="btn ghost" href="'.e(url($base)).'">'.icon('arrow-left', 'sm').' Back to the document</a>']) ?></div>
<?php if (!$v): ?><div class="card"><?= empty_state('Not published yet', 'A version is kept here every time the document is published.', 'company-docs', '<a class="btn primary" href="'.e(url($base.'/edit')).'">'.icon('edit', 'sm').' Continue writing</a>') ?></div>
<?php else: $n = (int) $v['version']; ?>
<div class="cd-read cd-hist">
  <aside class="card cd-vers no-print"><h3>Versions</h3><ol><?php foreach ($list as $r): $k = (int) $r['version']; ?>
    <li<?= $k === $n ? ' class="on"' : '' ?>><a href="<?= e(url($base.'/versions?v='.$k)) ?>"<?= $k === $n ? ' aria-current="true"' : '' ?>><span class="cd-vno">v<?= $k ?></span><span class="grow"><b><?= e(fdate($r['created_at'])) ?></b><span class="xs muted"><?= e($r['user_name'] ?? 'Removed user') ?><?= $r['note'] ? ' · '.e($r['note']) : '' ?></span></span><?php if ($k === $cur): ?><span class="pill pill-mint">Live</span><?php endif ?></a></li><?php endforeach ?></ol></aside>
  <div class="cd-main"><article class="card cd-paper">
    <div class="cd-verbar no-print"><b class="grow">Version <?= $n ?><?= $n === $cur ? ' (what the team reads now)' : '' ?></b><?php if ($pdf['ok']): ?><a class="btn sm ghost" href="<?= e(url($base.'/pdf?v='.$n)) ?>" target="_blank" rel="noopener"><?= icon('file-text', 'sm') ?> PDF</a><?php else: ?><button type="button" class="btn sm ghost" data-print><?= icon('printer', 'sm') ?> Print</button><?php endif ?><?php if ($n !== $cur): ?><form method="post" action="<?= e(url($base.'/versions/'.(int) $v['id'].'/restore')) ?>" data-confirm="Put version <?= $n ?> into the editor? <?= $d['draft_at'] ? 'It replaces the unpublished changes there. ' : '' ?>Nothing changes for the team until you publish."><?= csrf_field() ?><button class="btn sm primary"><?= icon('refresh', 'sm') ?> Restore</button></form><?php endif ?></div>
    <h1><?= e($v['title']) ?></h1>
    <p class="cd-meta">Version <?= $n ?> · Published <?= e(fdate($v['created_at'])) ?><?= $v['user_name'] ? ' by '.e($v['user_name']) : '' ?></p>
    <?php if (trim((string) $v['description']) !== ''): ?><p class="cd-about"><?= nl2br(e($v['description'])) ?></p><?php endif ?>
    <?php if ($v['note']): ?><p class="cd-note"><?= icon('history', 'sm') ?> <span><b>What changed:</b> <?= e($v['note']) ?></span></p><?php endif ?>
    <div class="rte-doc cd-body"><?= $v['body_html'] ?></div></article></div>
</div>
<?php endif ?>
<?php if (!empty($_GET['print'])): ?><span data-print-now hidden></span><?php endif ?>
