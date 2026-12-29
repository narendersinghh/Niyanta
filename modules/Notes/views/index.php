<?php /* Notes: list on the left, the open note on the right (phones: list, then the note full screen). All behaviour in assets/js/notes.js. $rows, $more, $f (view, folder), $open (payload or null), $folders, $loose, $unread, $uid, $canTask, $canLink */
use Modules\Notes\Services\Notes;
$j = static fn ($v) => e(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$max = (int) setting('storage.max_upload_mb', 10) * 1048576; ?>
<div class="nt<?= $open ? ' open' : '' ?>" data-notes data-uid="<?= $uid ?>" data-now="<?= date('Y-m-d\TH:i:s') ?>" data-view="<?= e($f['view']) ?>" data-open="<?= $open ? $j($open) : '' ?>" data-folder="<?= $f['folder'] ?>" data-folders="<?= $j($folders) ?>" data-loose="<?= $loose ?>">
  <header class="nt-top"><h1>Notes</h1>
    <div class="tabs nt-tabs" role="group" aria-label="Show"><?php foreach (Notes::VIEWS as $k => [$label, $ic]): ?><button type="button" data-nt-view="<?= $k ?>" class="<?= $f['view'] === $k && !$f['folder'] ? 'active' : '' ?>" aria-pressed="<?= $f['view'] === $k && !$f['folder'] ? 'true' : 'false' ?>"><?= Notes::icon($ic) ?><span><?= e($label) ?></span><?php if ($k === 'with_me'): ?><b class="nt-n" data-nt-unread<?= $unread ? '' : ' hidden' ?>><?= $unread ?></b><?php endif ?></button><?php endforeach ?></div>
    <button type="button" class="btn primary nt-new" data-nt-new title="New note (Alt+N)"><?= icon('plus', 'sm') ?> New note</button></header>
  <section class="nt-folders" aria-label="Folders"><div class="nt-fl" data-nt-fl></div><div class="nt-fside"><button type="button" class="nt-fc new" data-nt-newfolder><span class="nt-fi"><?= icon('plus', 'sm') ?></span><b>New folder</b></button><button type="button" class="btn sm ghost" data-nt-allfolders aria-expanded="false" hidden></button></div></section>
  <div class="card pad0 nt-box">
    <aside class="nt-side" aria-label="Your notes">
      <label class="nt-find"><?= icon('search', 'sm') ?><input type="search" data-nt-q placeholder="Search your notes" aria-label="Search your notes" autocomplete="off"></label>
      <div class="nt-fhead" data-nt-fhead hidden></div>
      <div class="nt-list" data-nt-list><?php foreach ($rows as $n): ?><?= partial('notes::partials/row', ['n' => $n]) ?><?php endforeach ?></div>
      <div class="nt-empty" data-nt-empty<?= $rows ? ' hidden' : '' ?>></div>
      <button type="button" class="btn sm ghost nt-more" data-nt-more<?= $more ? '' : ' hidden' ?>>Show more</button>
      <button type="button" class="btn sm ghost danger nt-more" data-nt-empty-trash hidden><?= icon('trash', 'sm') ?> Empty trash</button>
    </aside>
    <section class="nt-pane" aria-label="Note">
      <div class="nt-none" data-nt-none<?= $open ? ' hidden' : '' ?>><?= illus('company-docs', 'nt-illus') ?><h3>Write it down, find it later</h3><p class="muted">Ideas, call notes, checklists. Notes save themselves and only you can see them, until you share one.</p><button type="button" class="btn primary" data-nt-new><?= icon('plus', 'sm') ?> New note</button><p class="xs muted nt-keys"><span class="kbd">Alt</span> + <span class="kbd">N</span> new note &nbsp;·&nbsp; type <span class="kbd">[]</span> and a space for a checklist</p></div>
      <form class="nt-note" data-rte data-write="note" data-rte-host data-upload="" data-max="<?= $max ?>" hidden>
        <div class="nt-head"><button type="button" class="btn icon sm ghost nt-back" data-nt-back aria-label="Back to the list"><?= icon('arrow-left', 'sm') ?></button><button type="button" class="rte-status nt-status" data-nt-status aria-live="polite"></button><span class="grow"></span>
          <details class="dd nt-fmenu"><summary class="btn sm soft" title="Choose a folder for this note"><?= icon('folder', 'sm') ?> <span class="truncate" data-nt-fname>Folder</span></summary><div class="dd-menu" data-nt-fpick></div></details>
          <button type="button" class="btn sm soft nt-own" data-nt-act="share"><?= icon('users', 'sm') ?> <span data-nt-share-label>Share</span></button>
          <button type="button" class="btn icon sm ghost" data-nt-act="pin" aria-pressed="false" title="Pin to the top" aria-label="Pin to the top"><?= Notes::icon('pin') ?></button>
          <details class="dd nt-menu"><summary class="btn icon sm ghost" aria-label="More" title="More"><?= icon('more', 'sm') ?></summary><div class="dd-menu">
            <div class="nt-colors nt-own" role="group" aria-label="Colour"><?php foreach (Notes::COLORS as $c => $l): ?><button type="button" class="nt-sw c-<?= $c ?: 'none' ?>" data-nt-color="<?= $c ?>" title="<?= $l ?>" aria-label="<?= $l ?>" aria-pressed="false"></button><?php endforeach ?></div>
            <button type="button" data-nt-act="remind" class="nt-own"><?= icon('clock', 'sm') ?> Remind me</button>
            <?php if ($canLink): ?><button type="button" data-nt-act="link" class="nt-own"><?= icon('link', 'sm') ?> Link a project or client</button><?php endif ?>
            <?php if ($canTask): ?><button type="button" data-nt-act="task"><?= icon('check-square', 'sm') ?> Make a task</button><?php endif ?>
            <hr><button type="button" data-nt-act="duplicate"><?= icon('copy', 'sm') ?> <span data-nt-dup>Duplicate</span></button>
            <button type="button" data-nt-act="history" class="nt-own"><?= icon('history', 'sm') ?> Version history</button>
            <button type="button" data-nt-act="copy"><?= icon('clipboard', 'sm') ?> Copy as text</button>
            <button type="button" data-nt-act="txt"><?= icon('download', 'sm') ?> Download as .txt</button>
            <button type="button" data-nt-act="print"><?= icon('printer', 'sm') ?> Print or save as PDF</button>
            <hr class="nt-own"><button type="button" data-nt-act="archive" class="nt-own"><?= icon('package', 'sm') ?> <span data-nt-arch>Archive</span></button>
            <button type="button" data-nt-act="trash" class="nt-own danger"><?= icon('trash', 'sm') ?> Move to trash</button>
            <button type="button" data-nt-act="leave" class="nt-guest danger"><?= icon('x', 'sm') ?> Remove from my notes</button></div></details></div>
        <div class="nt-bar-trash" data-nt-trashed hidden><?= icon('trash', 'sm') ?><span class="grow" data-nt-left></span><button type="button" class="btn sm soft" data-nt-act="restore">Restore</button><button type="button" class="btn sm danger" data-nt-act="purge">Delete now</button></div>
        <?= partial('notes::partials/toolbar', ['canTask' => $canTask]) ?>
        <div class="nt-scroll" data-nt-scroll><div class="nt-sheet">
          <textarea class="nt-title" data-nt-title rows="1" maxlength="190" placeholder="Title" aria-label="Title"></textarea>
          <div class="nt-chips" data-nt-chips></div>
          <div id="nt-area" class="rte-doc rte-area" contenteditable="true" role="textbox" aria-multiline="true" aria-label="Note" spellcheck="true" data-rte-area data-placeholder="Start writing…"></div></div></div>
        <input type="file" data-rte-file hidden multiple accept="image/png,image/jpeg,image/webp,image/gif">
      </form>
    </section>
  </div>
  <?= partial('notes::partials/dialogs', ['canTask' => $canTask, 'canLink' => $canLink]) ?>
</div>
