<?php
/* Write or edit a company document. $d (row|null = new), $w (working copy), $cats, $pdf (DocPdf::check), $byGoraiya, $audience, $acks, $confirm */
$id = $d ? (int) $d['id'] : 0; $live = $d && $d['status'] === 'published'; $v = (int) ($d['version'] ?? 0); $base = '/hr/documents/'.$id; $maxMb = (int) setting('storage.max_upload_mb', 10);
$open = substr_count(mb_strtolower($w['html']), $confirm); $changes = $live && $d['draft_at'];
[$stLabel, $stCol] = $changes ? ['Unpublished changes', 'lemon'] : ($live ? ['Published', 'mint'] : ['Draft', 'gray']);
?>
<?= partial('partials/page_head', ['title' => $d ? 'Edit document' : 'Write a document', 'subtitle' => 'Write it here. Niyanta makes the page and the PDF for your team.', 'crumbs' => [['Company documents', '/hr/documents'], [$d && $w['title'] !== '' ? $w['title'] : 'New document', $d ? $base : null], ...($d ? [['Edit']] : [])]]) ?>
<?php if ($byGoraiya): ?><div class="alert info"><?= icon('sparkles', 'sm') ?><div><b>Goraiya wrote this draft.</b> Review it before publishing: check every rule and number, and replace the parts marked <b><?= e($confirm) ?></b>. This is a starting point, not legal advice.</div></div><?php endif ?>
<div class="cd-edit" data-cd-edit data-id="<?= $id ?>" data-confirm-mark="<?= e($confirm) ?>">
  <form class="rte cd-rte" method="post" action="<?= e(url($d ? $base.'/draft' : '/hr/documents/write')) ?>" data-rte data-autosave="2500" data-conflict="Keep your text and replace theirs?" data-save="<?= e($d ? 'hr/documents/'.$id.'/draft' : 'hr/documents/write') ?>" data-upload="<?= $d ? e('hr/documents/'.$id.'/images') : '' ?>" data-key="ny-doc-<?= $id ?: 'new' ?>" data-version="<?= (int) ($d['draft_rev'] ?? 0) ?>" data-max="<?= $maxMb * 1048576 ?>"<?= $d ? '' : ' data-new' ?>><?= csrf_field() ?>
    <div class="rte-draft" data-rte-draft hidden><?= icon('info', 'sm') ?><span class="grow">Unsaved changes from <b data-rte-draft-time></b> are kept in this browser.</span><button type="button" class="btn sm soft" data-rte-draft-use>Restore them</button><button type="button" class="btn sm ghost" data-rte-draft-drop>Discard</button></div>
    <label class="cd-title"><span class="sr">Title</span><input type="text" maxlength="190" value="<?= e($w['title']) ?>" placeholder="Title of the document" autocomplete="off" data-cd="title"></label>
    <?= partial('hr::documents/_bar') ?>
    <div id="rte-area" class="rte-doc rte-area" contenteditable="true" role="textbox" aria-multiline="true" aria-label="Document text" spellcheck="true" data-rte-area data-placeholder="Start writing, or paste from Word or Google Docs. Use headings: they become the table of contents."><?= $w['html'] ?></div>
    <input type="file" data-rte-file hidden multiple accept="image/png,image/jpeg,image/webp,image/gif">
    <div class="rte-foot"><span class="rte-status" data-rte-status role="status" aria-live="polite"><?= $d ? 'Saved' : 'Not saved yet' ?></span><span class="grow"></span><span class="xs muted rte-hint">Saves by itself while you write</span><a class="btn ghost" href="<?= e(url($d ? $base : '/hr/documents')) ?>" data-rte-close>Close</a><button class="btn soft"><?= icon('check', 'sm') ?> Save</button></div>
  </form>
  <aside class="cd-side">
    <section class="card cd-pub">
      <div class="card-head"><h3>Publish</h3><span class="pill pill-<?= $stCol ?>" data-cd-state><?= e($stLabel) ?></span></div>
      <p class="small muted" data-cd-hint><?= $live ? 'The team reads version '.$v.'. Your changes here stay private until you publish.' : ($v ? 'This document is offline. Publish it to show it to the team again.' : 'Only people who manage documents see this draft.') ?></p>
      <button type="button" class="btn primary block" data-cd-publish><?= icon('send', 'sm') ?> <?= $live ? 'Publish changes' : 'Publish' ?></button>
      <div class="cd-links">
        <a class="btn sm ghost" href="<?= e(url($base.'?draft=1')) ?>" data-cd-link="?draft=1"<?= $d ? '' : ' hidden' ?>><?= icon('eye', 'sm') ?> Preview</a>
        <a class="btn sm ghost" href="<?= e(url($base.'/pdf?draft=1')) ?>" target="_blank" rel="noopener" data-cd-link="/pdf?draft=1" data-cd-pdf<?= $d && $pdf['ok'] ? '' : ' hidden' ?>><?= icon('file-text', 'sm') ?> PDF</a>
        <?php if ($v): ?><a class="btn sm ghost" href="<?= e(url($base.'/versions')) ?>"><?= icon('history', 'sm') ?> History</a><?php endif ?>
      </div>
    </section>
    <section class="card cd-open" data-cd-open<?= $open ? '' : ' hidden' ?>><b><span data-cd-open-n><?= $open ?></span> to confirm</b><p class="small muted">Places marked <?= e($confirm) ?> need a real detail from you.</p><button type="button" class="btn sm soft" data-cd-next><?= icon('search', 'sm') ?> Show the next one</button></section>
    <section class="card form">
      <div class="field"><label for="cd-cat">Category</label><select id="cd-cat" data-cd="category"><?php foreach ($cats as $k => [$l]): ?><option value="<?= e($k) ?>"<?= selected($k, $w['category']) ?>><?= e($l) ?></option><?php endforeach ?></select></div>
      <div class="field"><label for="cd-desc">Short description</label><textarea id="cd-desc" rows="3" maxlength="2000" placeholder="What is it and who should read it?" data-cd="description"><?= e($w['description']) ?></textarea></div>
    </section>
    <div class="alert warn cd-lang" data-cd-lang<?= $pdf['ok'] ? ' hidden' : '' ?>><?= icon('alert', 'sm') ?><div><b>No automatic PDF for <span data-cd-langname><?= e($pdf['language'] ?? 'this script') ?></span> text.</b> The page in Niyanta shows it correctly. For a PDF, people use Print and choose “Save as PDF”.</div></div>
    <p class="xs muted cd-emoji" data-cd-emoji<?= $pdf['ok'] && $pdf['dropped'] ? '' : ' hidden' ?>>Left out of the PDF: <span data-cd-dropped><?= e(implode(' ', $pdf['dropped'])) ?></span></p>
  </aside>
</div>
<dialog class="modal" id="cd-publish" aria-labelledby="cd-publish-t"><div class="modal-head"><h3 id="cd-publish-t"><?= $v ? 'Publish the new version' : 'Publish this document' ?></h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
  <form class="modal-body form" method="post" action="<?= e(url($base.'/publish')) ?>" data-cd-pubform><?= csrf_field() ?><input type="hidden" name="rev" value="<?= (int) ($d['draft_rev'] ?? 0) ?>">
    <p class="small muted mb0"><?= $audience === 1 ? 'One person' : (int) $audience.' people' ?> will be able to read it in Niyanta and as a PDF.</p>
    <div class="cd-open-warn alert warn mb0" data-cd-open<?= $open ? '' : ' hidden' ?>><?= icon('alert', 'sm') ?><div><b><span data-cd-open-n><?= $open ?></span> marked <?= e($confirm) ?>.</b> Better fill these in first.</div></div>
    <?php if ($v): ?><div class="field"><label for="cd-note">What changed?</label><input id="cd-note" type="text" name="note" maxlength="255" placeholder="e.g. New rule for half days"><div class="hint">Shown with the document and in the history.</div></div><?php endif ?>
    <label class="check"><input type="checkbox" name="requires_ack" value="1"<?= checked($d['requires_ack'] ?? 0) ?> data-cd-ack> <span>Everyone confirms “I have read this”</span></label>
    <?php if ($v): ?><label class="check cd-sub" data-cd-reset<?= ($d['requires_ack'] ?? 0) ? '' : ' hidden' ?>><input type="checkbox" name="reset_acks" value="1"> <span>Ask everyone to read it again<?= $acks ? ' ('.(int) $acks.' already confirmed)' : '' ?></span></label><?php endif ?>
    <label class="check"><input type="checkbox" name="requires_signature" value="1"<?= checked($d['requires_signature'] ?? 0) ?>> <span>Everyone signs it and uploads the signed copy</span></label>
    <label class="check"><input type="checkbox" name="notify" value="1" checked> <span>Tell the team in Niyanta</span></label>
    <div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary"><?= icon('send', 'sm') ?> Publish</button></div>
  </form></dialog>
