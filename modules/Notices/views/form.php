<?php use Modules\Notices\Services\Notices as N;
$id = (int) ($n['id'] ?? 0); $k0 = old('kind', $n['kind'] ?? $kind); $single = !$n && count($sel) === 1; $a0 = old('audience', $n['audience'] ?? ($single ? 'people' : array_key_first($audiences))); if (!isset($audiences[$a0])) { $a0 = 'people'; }
$sel = array_map('intval', (array) old('people', $sel)); $body = ($b = old('body', null)) !== null ? \Core\Html::clean((string) $b, static fn () => false) : ($n['body_html'] ?? ''); $err = errors(); $maxMb = (int) setting('storage.max_upload_mb', 10); ?>
<?= partial('partials/page_head', ['title' => $id ? 'Edit “'.$n['title'].'”' : 'Add a notice or guide', 'subtitle' => 'People find it under Notices & guides whenever they need it.', 'crumbs' => [['Notices & guides', '/notices'], ...($id ? [[$n['title'], '/notices/'.$id], ['Edit']] : [['New']])]]) ?>
<form class="rte nc-form" method="post" enctype="multipart/form-data" action="<?= e(url('/notices'.($id ? '/'.$id : ''))) ?>" data-rte data-rte-host data-nc-form data-noupload="Add pictures as files below the text."><?= csrf_field() ?><input type="hidden" name="body" value="">
  <section class="card form">
    <div class="field"><span class="lbl">What is it?</span><div class="nc-kinds"><?php foreach (N::KINDS as $k => [$l, , $ic, $col, $what]): ?><label><input type="radio" name="kind" value="<?= $k ?>"<?= checked($k0 === $k) ?>><span><span class="nc-ic bg-<?= $col ?>"><?= icon($ic) ?></span><span><b><?= e($l) ?></b><small><?= e($what) ?></small></span></span></label><?php endforeach ?></div><?= error_for('kind') ?></div>
    <div class="field<?= isset($err['title']) ? ' has-error' : '' ?>"><label for="nc-title">Title *</label><input id="nc-title" type="text" name="title" maxlength="190" required value="<?= e(old('title', $n['title'] ?? '')) ?>" placeholder="e.g. How we hand over a finished website"><?= error_for('title') ?></div>
    <div class="field<?= isset($err['body']) ? ' has-error' : '' ?>"><span class="lbl">Text</span><div class="nc-ed"><?= partial('hr::documents/_bar', ['skip' => ['image', 'break']]) ?>
      <div id="rte-area" class="rte-doc rte-area" contenteditable="true" role="textbox" aria-multiline="true" aria-label="Text" spellcheck="true" data-rte-area data-placeholder="Write it here, or paste from Word or Google Docs."><?= $body ?></div><input type="file" data-rte-file hidden></div><?= error_for('body') ?></div>
    <div class="field<?= isset($err['files']) ? ' has-error' : '' ?>"><label for="nc-files">Files</label><input id="nc-files" class="nc-up" type="file" name="files[]" multiple><div class="hint">PDF, Word, Excel, pictures and more, up to <?= $maxMb ?> MB each.</div><?= error_for('files') ?>
      <?php if ($files): ?><div class="nc-files"><?php foreach ($files as $f): ?><label class="nc-file"><?= icon('paperclip', 'sm') ?><span class="grow truncate"><?= e($f['original_name']) ?></span><span class="xs muted">Remove</span><input type="checkbox" name="drop[]" value="<?= (int) $f['id'] ?>" aria-label="Remove <?= e($f['original_name']) ?>"></label><?php endforeach ?></div><?php endif ?></div>
  </section>
  <aside class="stack">
    <section class="card form">
      <div class="field"><span class="lbl">Who is it for?</span><div class="nc-aud"><?php foreach ($audiences as $k => $l): ?><label class="check"><input type="radio" name="audience" value="<?= $k ?>" data-nc-aud<?= checked($a0 === $k) ?>> <span><?= e($l) ?></span></label><?php endforeach ?></div><?= error_for('audience') ?></div>
      <div class="field<?= isset($err['people']) ? ' has-error' : '' ?>" data-nc-people<?= $a0 === 'people' ? '' : ' hidden' ?>><input type="search" placeholder="Search people" data-filter-list="#nc-pick" aria-label="Search people">
        <div class="nc-pick" id="nc-pick"><?php foreach ($people as $pid => $pn): ?><label class="mp-item" data-name="<?= e(mb_strtolower($pn)) ?>"><input type="checkbox" name="people[]" value="<?= (int) $pid ?>"<?= checked(in_array((int) $pid, $sel, true)) ?>><?= avatar($pn, null, 'sm') ?><span class="truncate"><?= e($pn) ?></span></label><?php endforeach ?></div><?= error_for('people') ?></div>
      <label class="check"><input type="checkbox" name="pinned" value="1"<?= checked(old('pinned', $n['pinned'] ?? 0)) ?>> <span>Keep at the top of the list</span></label>
      <label class="check"><input type="checkbox" name="notify" value="1"<?= checked(!$n) ?>> <span><?= $n ? 'Tell people about this change' : 'Tell them in Niyanta' ?></span></label>
      <div class="form-actions"><a class="btn ghost" href="<?= e(url('/notices'.($id ? '/'.$id : ''))) ?>">Cancel</a><button class="btn primary"><?= icon('check', 'sm') ?> <?= $id ? 'Save' : 'Add' ?></button></div>
    </section>
  </aside>
</form>
