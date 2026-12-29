<?php
$ext = static function (?string $name): array { $x = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));
  return match (true) { $x === 'pdf' => ['PDF', 'pdf'], in_array($x, ['doc', 'docx'], true) => ['DOC', 'doc'], in_array($x, ['xls', 'xlsx', 'csv'], true) => [strtoupper($x === 'csv' ? 'CSV' : 'XLS'), 'xls'], in_array($x, ['ppt', 'pptx'], true) => ['PPT', 'ppt'], in_array($x, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true) => ['IMG', 'img'], $x === 'zip' => ['ZIP', 'zip'], default => [$x !== '' ? strtoupper(substr($x, 0, 4)) : 'FILE', 'txt'] }; };
$size = static fn ($b) => $b >= 1048576 ? round($b / 1048576, 1).' MB' : ($b >= 1024 ? round($b / 1024).' KB' : (int) $b.' B');
$maxMb = (int) setting('storage.max_upload_mb', 10);
$docForm = static function (?array $d) use ($cats, $maxMb): string { ob_start(); $fid = 'd'.($d['id'] ?? 'new'); ?>
  <div class="field"><label for="<?= $fid ?>-t">Title *</label><input id="<?= $fid ?>-t" type="text" name="title" maxlength="190" value="<?= e($d['title'] ?? old('title')) ?>" placeholder="<?= feature_on('leave') ? 'e.g. Leave & holiday policy 2026' : 'e.g. Employee handbook 2026' ?>" required></div>
  <div class="form-grid">
    <div class="field"><label for="<?= $fid ?>-c">Category *</label><select id="<?= $fid ?>-c" name="category" required><?php foreach ($cats as $k => [$l]): ?><option value="<?= e($k) ?>"<?= selected($k, $d['category'] ?? old('category', 'policy')) ?>><?= e($l) ?></option><?php endforeach ?></select></div>
    <div class="field"><label for="<?= $fid ?>-f"><?= $d ? 'Replace file' : 'File *' ?></label><input id="<?= $fid ?>-f" class="hr-file" type="file" name="file"<?= $d ? '' : ' required' ?>><div class="hint">PDF, Word, Excel, PowerPoint, images or ZIP up to <?= $maxMb ?> MB.<?= $d ? ' Leave empty to keep the current file.' : '' ?></div></div>
  </div>
  <div class="field"><label for="<?= $fid ?>-d">Short description</label><textarea id="<?= $fid ?>-d" name="description" rows="3" maxlength="2000" data-write="short description of a company document" placeholder="What is it and who should read it?"><?= e($d['description'] ?? old('description')) ?></textarea></div>
  <label class="check small"><input type="checkbox" name="notify" value="1" checked> <?= $d ? 'When replacing the file, tell the team in Niyanta' : 'Tell the team in Niyanta' ?></label>
<?php return (string) ob_get_clean(); };

$upload = $manage ? '<button type="button" class="btn ghost" data-modal="doc-new">'.icon('upload', 'sm').' Upload a file</button>' : '';
$write = $manage ? '<a class="btn primary" href="'.e(url('/hr/documents/write'.(isset($cats[$cat]) ? '?category='.$cat : ''))).'">'.icon('edit', 'sm').' Write a document</a>' : '';
$gor = $super && $ai[0] ? '<a class="btn icon soft gor-b" href="'.e(url('/hr/documents/goraiya')).'" aria-label="Create with Goraiya" title="Create with Goraiya">'.icon('goraiya').'</a>' : '';
$link = static fn (array $set) => e(url('/hr/documents'.(($x = array_filter($set + ['category' => $cat, 'show' => $show, 'q' => $q], static fn ($v) => (string) $v !== '')) ? '?'.http_build_query($x) : '')));
$groups = []; foreach ($docs as $d) { $groups[$d['category']][] = $d; } $groups = array_filter(array_replace(array_fill_keys(array_keys($cats), []), $groups));
$filtered = $q !== '' || isset($cats[$cat]) || $show !== '';
?>
<?= partial('partials/page_head', ['title' => 'Company documents', 'subtitle' => 'Policies, the handbook, forms and benefits, always the latest version.', 'crumbs' => [['My HR'], ['Company documents']], 'actions' => $n['all'] + $n['draft'] ? $upload.$gor.$write : '']) ?>
<?php if ($super && !$ai[0]): ?><p class="cd-aihint small muted"><?= icon('goraiya', 'sm') ?> <span><?= e((string) $ai[1]) ?> <a href="<?= e(url('/admin/settings')) ?>">Settings</a></span></p><?php endif ?>
<?php if ($n['all'] + $n['draft']): ?>
<div class="card cd-filter">
  <form class="hr-toolbar mb0" method="get" action="<?= e(url('/hr/documents')) ?>">
    <div class="chips cd-chips" aria-label="Status"><?php foreach (['' => ['All', $n['all'] + $n['draft']], 'new' => ['New', $n['new']]] + ($manage ? ['draft' => ['Drafts', $n['draft']]] : []) as $k => [$l, $c]): ?><a class="chip<?= $show === $k ? ' on' : '' ?>" href="<?= $link(['show' => $k]) ?>"><?= e($l) ?> <span class="n"><?= $c ?></span></a><?php endforeach ?></div>
    <?php if ($show !== ''): ?><input type="hidden" name="show" value="<?= e($show) ?>"><?php endif ?>
    <select name="category" data-autosubmit aria-label="Category"><option value="">All categories</option><?php foreach ($cats as $k => [$l]): if ($counts[$k] || $cat === $k || $manage): ?><option value="<?= e($k) ?>"<?= selected($k, $cat) ?>><?= e($l) ?> (<?= $counts[$k] ?>)</option><?php endif; endforeach ?></select>
    <label class="hr-search hr-push"><span class="sr">Search documents</span><?= icon('search', 'sm') ?><input type="search" name="q" value="<?= e($q) ?>" placeholder="Search titles and text"></label>
  </form>
</div>
<?php endif ?>
<?php if (!$docs): ?>
  <div class="card"><?= $filtered && $n['all'] + $n['draft']
    ? empty_state('No documents match', 'Try another search or category.', 'empty-box', '<a class="btn ghost" href="'.e(url('/hr/documents')).'">Show all documents</a>')
    : empty_state('No company documents yet', $manage ? 'Write your policies and handbook right here. Niyanta turns them into a clean page and a PDF for your team.' : 'HR has not published any documents yet.', 'company-docs', $manage ? '<div class="flex wrap" style="justify-content:center">'.$write.$gor.$upload.'</div>' : '') ?></div>
<?php endif ?>
<?php foreach ($groups as $key => $list): [$catLabel, $catIc, $catCol] = $cats[$key]; ?>
<section class="card cd-group"><h2><span class="cd-gic bg-<?= e($catCol) ?>"><?= icon($catIc, 'sm') ?></span><?= e($catLabel) ?><span class="cd-n"><?= count($list) ?></span></h2>
  <?php foreach ($list as $d): $id = (int) $d['id']; $written = $d['source'] === 'written'; $draft = $d['status'] === 'draft'; [$ftLabel, $ftCls] = $written ? ['', ''] : $ext($d['original_name']); [, $stLabel, $stCol] = $d['state'];
    $page = '/hr/documents/'.$id; $href = $written ? url($draft ? $page.'/edit' : $page) : ($d['file_id'] ? url('/files/'.$d['file_id'].'/view') : null); $at = $draft ? $d['draft_at'] : ($d['published_at'] ?? $d['updated_at'] ?? $d['created_at']); ?>
  <article class="cd-row" id="doc-<?= $id ?>">
    <?php if ($written): ?><span class="cd-ic bg-<?= e($draft ? 'lemon' : $catCol) ?>" aria-hidden="true"><?= icon($draft ? 'edit' : 'file-text') ?></span><?php else: ?><span class="hr-ft hr-ft-<?= e($ftCls) ?>" aria-hidden="true"><?= e($ftLabel) ?></span><?php endif ?>
    <div class="cd-info">
      <div class="cd-name"><?php if ($href): ?><a href="<?= e($href) ?>"<?= $written ? '' : ' target="_blank" rel="noopener"' ?>><?= e($d['title']) ?></a><?php else: ?><b><?= e($d['title']) ?></b><?php endif ?><?php if ($stLabel !== ''): ?><span class="pill pill-<?= e($stCol) ?>"><?= e($stLabel) ?></span><?php endif ?><?php if ($manage && !$draft && $d['draft_at']): ?><a class="pill pill-peach" href="<?= e(url($page.'/edit')) ?>">Unpublished changes</a><?php endif ?></div>
      <?php if (trim((string) $d['description']) !== ''): ?><p class="cd-desc"><?= e($d['description']) ?></p><?php endif ?>
      <div class="cd-sub-meta"><span><?= $draft ? 'Saved' : 'Updated' ?> <?= e(fdate($at)) ?></span><?php if ($written && !$draft): ?><span>Version <?= (int) $d['version'] ?></span><?php elseif ($d['size']): ?><span><?= e($size($d['size'])) ?></span><?php endif ?><?php if ($d['author']): ?><span><?= e($d['author']) ?></span><?php endif ?></div>
    </div>
    <div class="cd-do">
      <?php if ($written && $draft): ?><a class="btn sm soft" href="<?= e(url($page.'/edit')) ?>"><?= icon('edit', 'sm') ?> Continue</a><?php endif ?>
      <?php if ($written): ?><button type="button" class="btn icon sm ghost" data-cd-peek="<?= $id ?>" title="Quick view" aria-label="Quick view of <?= e($d['title']) ?>"><?= icon('eye', 'sm') ?></button><?php if (!$draft): ?><a class="btn icon sm ghost" href="<?= e(url($page.'/pdf?download=1')) ?>" title="Download PDF" aria-label="Download <?= e($d['title']) ?> as PDF"><?= icon('download', 'sm') ?></a><?php endif ?>
      <?php elseif ($d['file_id']): ?><a class="btn icon sm ghost" href="<?= e(url('/files/'.$d['file_id'].'/view')) ?>" target="_blank" rel="noopener" title="Open" aria-label="Open <?= e($d['title']) ?>"><?= icon('eye', 'sm') ?></a><a class="btn icon sm ghost" href="<?= e(url('/files/'.$d['file_id'])) ?>" title="Download <?= e($d['original_name']) ?>" aria-label="Download <?= e($d['title']) ?>"><?= icon('download', 'sm') ?></a><?php endif ?>
      <?php if ($contacts && !$draft): ?><button type="button" class="btn icon sm ghost" data-cd-contact="<?= $id ?>" data-title="<?= e($d['title']) ?>" title="Disagree? Contact manager or admin" aria-label="Contact manager or admin about <?= e($d['title']) ?>"><?= icon('message', 'sm') ?></button><?php endif ?>
      <?php if ($manage): ?><details class="dd"><summary class="btn icon sm ghost" aria-label="Manage <?= e($d['title']) ?>"><?= icon('more-v', 'sm') ?></summary><div class="dd-menu"><?php if ($written): ?><a href="<?= e(url($page.'/edit')) ?>"><?= icon('edit', 'sm') ?> Edit</a><?php if ((int) $d['version']): ?><a href="<?= e(url($page.'/versions')) ?>"><?= icon('history', 'sm') ?> History</a><?php endif ?><?php if (!$draft): ?><form method="post" action="<?= e(url($page.'/unpublish')) ?>" data-confirm="Take “<?= e($d['title']) ?>” offline? It becomes a draft and the team can no longer open it."><?= csrf_field() ?><button><?= icon('eye-off', 'sm') ?> Take offline</button></form><?php endif ?><?php else: ?><button type="button" data-modal="docedit-<?= $id ?>"><?= icon('edit', 'sm') ?> Edit or replace file</button><?php endif ?><form method="post" action="<?= e(url($page.'/delete')) ?>" data-confirm="Delete “<?= e($d['title']) ?>”<?= $written ? ' with all its versions' : ' and its file' ?>?"><?= csrf_field() ?><button class="danger"><?= icon('trash', 'sm') ?> Delete</button></form></div></details><?php endif ?>
    </div>
  </article>
  <?php endforeach ?></section>
<?php endforeach ?>
<dialog class="modal wide cd-peek" id="cd-peek" aria-labelledby="cd-peek-t"><div class="modal-head"><div><h3 id="cd-peek-t" data-cd-peek-t></h3><div class="xs muted" data-cd-peek-m></div></div><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div><div class="modal-body"><div class="rte-doc" data-cd-peek-b></div></div><div class="cd-peek-foot"><a class="btn ghost" target="_blank" rel="noopener" data-cd-peek-pdf><?= icon('file-text', 'sm') ?> Open PDF</a><a class="btn primary" data-cd-peek-url><?= icon('book', 'sm') ?> Open the page</a></div></dialog>
<?= $contacts && $docs ? partial('hr::documents/_contact', ['contacts' => $contacts]) : '' ?>
<?php if ($manage): ?>
<dialog class="modal" id="doc-new"<?= errors() && old('title', null) !== null ? ' data-open' : '' ?>><div class="modal-head"><h3>Upload a file</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
  <form class="modal-body form" method="post" action="<?= e(url('/hr/documents')) ?>" enctype="multipart/form-data"><?= csrf_field() ?><?php if (errors()): ?><div class="alert error mb0"><?= icon('alert', 'sm') ?> <?= e(implode(' ', errors())) ?></div><?php endif ?><?= $docForm(null) ?>
    <p class="xs muted mb0"><?= icon('info', 'sm') ?> Tip: a document <a href="<?= e(url('/hr/documents/write')) ?>">written in Niyanta</a> can be read on every phone, searched and updated without a new file.</p><div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary"><?= icon('upload', 'sm') ?> Publish</button></div></form></dialog>
<?php foreach ($docs as $d): $id = (int) $d['id']; if ($d['source'] === 'file'): ?>
<dialog class="modal" id="docedit-<?= $id ?>"><div class="modal-head"><h3>Edit document</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
  <form class="modal-body form" method="post" action="<?= e(url('/hr/documents/'.$id)) ?>" enctype="multipart/form-data"><?= csrf_field() ?><?php if ($d['original_name']): ?><div class="hr-note"><?= icon('paperclip', 'sm') ?><div>Current file: <b><?= e($d['original_name']) ?></b></div></div><?php endif ?><?= $docForm($d) ?>
    <div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary"><?= icon('check', 'sm') ?> Save changes</button></div></form></dialog>
<?php endif; endforeach ?>
<?php endif ?>
