<?php
use Core\Storage;
/* Files tab: folder tiles, photos and videos as a grid, other files as a list, then what is attached to tasks. Data: ProjectController::filesTab(). */
$size = static fn (int $b) => size_text($b);
$me = (int) user()['id'];
$base = '/projects/'.$pr['id'];
$items = $fp['items']; $search = $fq !== '' || $fkind !== '';
$media = array_filter($items, static fn ($f) => in_array(Storage::kind((string) $f['mime']), ['image', 'video'], true));
$other = array_diff_key($items, $media);
$canPick = $canUpload && $folders;
$mine = static fn (array $f) => $folderManage || (int) $f['uploaded_by'] === $me;
$del = static fn (array $f) => $canManage || (int) $f['uploaded_by'] === $me ? '<form method="post" action="'.e(url('/files/'.$f['id'].'/delete')).'" data-confirm="Delete this file?">'.csrf_field().'<button class="btn icon sm ghost" aria-label="Delete '.e($f['original_name']).'" title="Delete">'.icon('trash', 'sm').'</button></form>' : '';
$pick = static fn (array $f) => $canPick && $mine($f) ? '<label class="fl-pick"><input type="checkbox" name="ids[]" value="'.(int) $f['id'].'" form="fl-move" aria-label="Select '.e($f['original_name']).'"></label>' : '';
$cats = ['brief' => 'Brief', 'design' => 'Design', 'contract' => 'Contract', 'deliverable' => 'Deliverable'];
$from = static fn (array $f) => ($f['uploader'] ?? (!$f['uploaded_by'] ? 'Client' : 'Unknown')).' · '.ago($f['created_at']);
$row = static fn (array $f, string $meta, string $before, string $after) => partial('projects::partials/file_row', ['f' => $f, 'meta' => $meta, 'before' => $before, 'after' => $after]);
$eye = static fn (array $d) => $d['client_visible'] && $clientPage ? '<span class="pill pill-peach">'.icon('eye', 'sm').' Client can see</span>' : '';
$uploadBtn = $canUpload ? '<button type="button" class="btn primary mt" data-modal="file-new">'.icon('upload', 'sm').' Upload files</button>' : '';
$folderForm = static function (?array $d) use ($base, $clientPage, $folderManage): string {
  $k = $d ? 'fd-'.$d['id'] : 'fd-new'; ob_start(); ?>
  <dialog class="modal" id="<?= $k ?>" aria-labelledby="<?= $k ?>-t">
    <div class="modal-head"><h3 id="<?= $k ?>-t"><?= $d ? 'Edit folder' : 'New folder' ?></h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
    <form class="modal-body form" method="post" action="<?= e(url($base.'/folders'.($d ? '/'.$d['id'] : ''))) ?>"><?= csrf_field() ?>
      <div class="field"><label for="<?= $k ?>-n">Name</label><input id="<?= $k ?>-n" type="text" name="name" required maxlength="80" value="<?= e($d['name'] ?? '') ?>" placeholder="e.g. Photos" autofocus></div>
      <?php if ($clientPage && $folderManage): ?><input type="hidden" name="client_visible" value="0"><label class="fl-switch"><span><b>Client can see this folder</b><span class="xs muted">They open and download the files on their private page, and can add files.</span></span><span class="switch"><input type="checkbox" name="client_visible" value="1"<?= checked($d['client_visible'] ?? 0) ?>><span></span></span></label><?php endif ?>
      <div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary"><?= $d ? 'Save' : icon('plus', 'sm').' Create folder' ?></button></div>
    </form>
  </dialog>
  <?php return (string) ob_get_clean(); };
?>
<section class="card">
  <div class="card-head fl-head">
    <?php if ($folder): ?><div class="fl-title"><nav class="fl-crumb" aria-label="Folder"><a href="<?= e(url($base.'?tab=files')) ?>">Files</a><?= icon('chevron-right', 'sm') ?></nav><h3><?= e($folder['name']) ?></h3><?= $eye($folder) ?></div>
    <?php else: ?><div class="sec-head mb0"><span class="sec-ic"><?= icon('folder-open') ?></span><h3>Files</h3></div><?php endif ?>
    <div class="fl-tools">
      <form class="fl-find" method="get" action="<?= e(url($base)) ?>" role="search"><input type="hidden" name="tab" value="files"><?php if ($folder): ?><input type="hidden" name="folder" value="<?= (int) $folder['id'] ?>"><?php endif ?>
        <input type="search" name="q" value="<?= e($fq) ?>" placeholder="Search files" aria-label="Search files" maxlength="100">
        <select name="type" aria-label="Kind of file" data-autosubmit><option value="">All kinds</option><option value="media"<?= selected($fkind, 'media') ?>>Photos and videos</option><option value="files"<?= selected($fkind, 'files') ?>>Other files</option></select>
      </form>
      <?php if ($canUpload && !$folder): ?><button type="button" class="btn sm soft" data-modal="fd-new"><?= icon('folder', 'sm') ?> New folder</button><?php endif ?>
      <?php if ($folder && $folderManage): ?><button type="button" class="btn sm ghost" data-modal="fd-<?= (int) $folder['id'] ?>"><?= icon('edit', 'sm') ?> Edit folder</button><form method="post" action="<?= e(url($base.'/folders/'.$folder['id'].'/delete')) ?>" data-confirm="Delete the folder “<?= e($folder['name']) ?>”? Its files are kept and move to Files."><?= csrf_field() ?><button class="btn icon sm ghost" aria-label="Delete folder" title="Delete folder"><?= icon('trash', 'sm') ?></button></form><?php endif ?>
    </div>
  </div>
  <?php if ($folders && !$folder && !$search): ?>
  <div class="fl-folders"><?php foreach ($folders as $d): ?>
    <a class="fl-folder" href="<?= e(url($base.'?tab=files&folder='.$d['id'])) ?>"><span class="fl-fic<?= $d['is_inbox'] ? ' in' : '' ?>"><?= icon($d['is_inbox'] ? 'download' : 'folder') ?></span><span class="grow"><b class="truncate"><?= e($d['name']) ?></b><span class="xs muted"><?= e(plural((int) $d['n'], 'file')) ?><?= $d['n'] ? ' · '.e($size((int) $d['size'])) : '' ?></span></span><?php if ($d['client_visible'] && $clientPage): ?><span class="fl-eye" title="Client can see this folder"><?= icon('eye', 'sm') ?><span class="sr-only">Client can see this folder</span></span><?php endif ?></a>
  <?php endforeach ?></div>
  <?php endif ?>
  <?php if (!$items): ?>
  <?= $search ? '<div class="empty"><h3>Nothing found</h3><p class="muted">No file matches your search.</p><a class="btn soft mt" href="'.e(url($base.'?tab=files'.($folder ? '&folder='.$folder['id'] : ''))).'">Show all files</a></div>'
    : ($folder ? empty_state('This folder is empty', 'Upload files here, or select files in another place and move them.', 'empty-box', $uploadBtn) : ($folders ? '<p class="muted small mb0">All files are in folders.</p>' : empty_state('No files yet', 'Photos, videos, briefs and designs for the whole team live here.', 'empty-box', $uploadBtn))) ?>
  <?php else: ?>
  <?php if ($media): ?>
  <div class="fl-grid"><?php foreach ($media as $f): $vid = Storage::kind((string) $f['mime']) === 'video'; ?>
    <figure class="fl-tile"><?= $pick($f) ?>
      <a class="fl-thumb<?= $vid ? ' vid' : '' ?>" href="<?= e(url('/files/'.$f['id'].'/view')) ?>" target="_blank" rel="noopener" data-view="<?= $vid ? 'video' : 'image' ?>" data-name="<?= e($f['original_name']) ?>" data-get="<?= e(url('/files/'.$f['id'])) ?>" aria-label="Open <?= e($f['original_name']) ?>"><?= $vid ? '<span class="fl-play">'.icon('play').'</span>' : '<img src="'.e(url('/files/'.$f['id'].'/view')).'" alt="" loading="lazy" decoding="async">' ?></a>
      <figcaption><span class="grow"><b class="truncate" title="<?= e($f['original_name']) ?>"><?= e($f['original_name']) ?></b><span class="xs muted truncate"><?= e($search && $f['folder'] ? $f['folder'].' · '.$size((int) $f['size']) : $size((int) $f['size']).' · '.$from($f)) ?></span></span><?= $del($f) ?></figcaption>
    </figure>
  <?php endforeach ?></div>
  <?php endif ?>
  <?php if ($other): ?><div class="file-list<?= $media ? ' mt' : '' ?>"><?php foreach ($other as $f): ?><?= $row($f, (isset($cats[$f['category']]) ? '<span class="pill pill-gray">'.$cats[$f['category']].'</span> ' : '').($search && $f['folder'] ? e($f['folder']).' · ' : '').e($from($f)), $pick($f), $del($f)) ?><?php endforeach ?></div><?php endif ?>
  <?= $fp['pages'] > 1 ? '<div class="mt">'.pager($fp).'</div>' : '' ?>
  <?php if ($canPick): ?>
  <form class="fl-bar" id="fl-move" method="post" action="<?= e(url($base.'/files/move')) ?>" data-pick-bar><?= csrf_field() ?>
    <span class="small"><b data-check-count="fl-move">0</b> selected</span>
    <label class="flex small">Move to <select name="folder_id"><?php if ($folder || $search): ?><option value="0">Files (no folder)</option><?php endif ?><?php foreach ($folders as $d): if ($folder && (int) $folder['id'] === (int) $d['id']) { continue; } ?><option value="<?= (int) $d['id'] ?>"><?= e($d['name'].($d['client_visible'] && $clientPage ? ' (client can see)' : '')) ?></option><?php endforeach ?></select></label>
    <button class="btn sm primary" data-check-need="fl-move">Move</button>
  </form>
  <?php endif ?>
  <?php endif ?>
</section>
<?php if ($taskFiles): ?>
<section class="card mt">
  <div class="card-head"><div class="sec-head mb0"><span class="sec-ic"><?= icon('paperclip') ?></span><h3>Attached to tasks</h3></div><span class="pill pill-gray"><?= count($taskFiles) ?></span></div>
  <div class="file-list"><?php foreach ($taskFiles as $f): ?><?= $row($f, 'on <a href="'.e(url('/tasks/'.$f['task_id'])).'">'.e(str_limit($f['task_title'], 50)).'</a> · '.e(ago($f['created_at'])), '', '') ?><?php endforeach ?></div>
</section>
<?php endif ?>
<?php if ($canUpload): $max = Storage::mediaMax(); ?>
<dialog class="modal" id="file-new" aria-labelledby="file-new-title">
  <div class="modal-head"><h3 id="file-new-title">Upload files</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
  <form class="modal-body form" method="post" action="<?= e(url($base.'/files')) ?>" enctype="multipart/form-data" data-uploads data-max="<?= $max ?>" data-ext="<?= e(implode(',', Storage::PROJECT)) ?>"><?= csrf_field() ?>
    <label class="dropzone"><?= icon('upload', 'lg') ?><span class="b">Choose files or drop them here</span><span class="xs muted">Photos, videos, PDF, Office, ZIP · up to <?= e($size($max)) ?> each</span><input type="file" name="files[]" multiple required></label>
    <div class="up-list" data-up-list hidden></div>
    <?php if ($folders): ?><div class="field"><label for="file-folder">Folder</label><select id="file-folder" name="folder_id"><option value="0">Files (no folder)</option><?php foreach ($folders as $d): ?><option value="<?= (int) $d['id'] ?>"<?= selected($d['id'], $folder['id'] ?? 0) ?>><?= e($d['name'].($d['client_visible'] && $clientPage ? ' (client can see)' : '')) ?></option><?php endforeach ?></select></div><?php endif ?>
    <div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary"><?= icon('upload', 'sm') ?> Upload</button></div>
  </form>
</dialog>
<?= !$folder ? $folderForm(null) : ($folderManage ? $folderForm($folder) : '') ?>
<?php endif ?>
