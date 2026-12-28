<?php
/* Reading page of a written document. $d row, $w (title, category, description), $html (with heading ids), $toc, $draft, $pdf (check), $ack, $manage, $cats, $pageUrl, $note, $contacts */
$id = (int) $d['id']; [$catLabel, $catIc, $catCol] = $cats[$w['category']] ?? $cats['other']; $q = $draft ? '?draft=1' : ''; $by = \Core\Auth::impersonator();
$needAck = !$draft && (int) $d['requires_ack'] && !$ack; $ask = !$draft && !$by && $contacts;
$pdfUrl = url($pageUrl.'/pdf'.$q); $dlUrl = url($pageUrl.'/pdf'.($q ? $q.'&' : '?').'download=1'); $long = count($toc) > 2; $who = explode(' ', user()['name'])[0];
ob_start(); ?>
<?php if ($pdf['ok']): ?><a class="btn primary" href="<?= e($dlUrl) ?>"><?= icon('download', 'sm') ?> Download PDF</a><a class="btn ghost" href="<?= e($pdfUrl) ?>" target="_blank" rel="noopener"><?= icon('external', 'sm') ?> Open PDF</a><?php endif ?>
<button type="button" class="btn <?= $pdf['ok'] ? 'ghost icon' : 'primary' ?>" data-print title="Print" aria-label="Print"><?= icon('printer', 'sm') ?><?= $pdf['ok'] ? '' : ' Print or save as PDF' ?></button>
<?php if ($manage): ?><a class="btn soft" href="<?= e(url($pageUrl.'/edit')) ?>"><?= icon('edit', 'sm') ?> Edit</a><details class="dd"><summary class="btn icon ghost" aria-label="More actions"><?= icon('more-v', 'sm') ?></summary><div class="dd-menu">
  <?php if ((int) $d['version']): ?><a href="<?= e(url($pageUrl.'/versions')) ?>"><?= icon('history', 'sm') ?> History</a><?php endif ?>
  <?php if ($d['status'] === 'published'): ?><form method="post" action="<?= e(url($pageUrl.'/unpublish')) ?>" data-confirm="Take “<?= e($d['title']) ?>” offline? It becomes a draft and the team can no longer open it."><?= csrf_field() ?><button><?= icon('eye-off', 'sm') ?> Take offline</button></form><?php endif ?>
  <form method="post" action="<?= e(url($pageUrl.'/delete')) ?>" data-confirm="Delete “<?= e($w['title']) ?>” with all its versions? This cannot be undone."><?= csrf_field() ?><button class="danger"><?= icon('trash', 'sm') ?> Delete</button></form></div></details><?php endif ?>
<?php $actions = (string) ob_get_clean(); ?>
<div class="cd-top no-print"><a class="btn sm ghost" href="<?= e(url('/hr/documents')) ?>"><?= icon('arrow-left', 'sm') ?> All documents</a><div class="cd-acts"><?= $actions ?></div></div>
<div class="no-print">
<?php if ($draft): ?><div class="alert warn"><?= icon('eye-off', 'sm') ?><div class="grow"><b><?= $d['status'] === 'draft' ? 'This is a draft.' : 'You are looking at unpublished changes.' ?></b> <?= $d['status'] === 'draft' ? 'The team cannot see it yet.' : 'The team still reads version '.(int) $d['version'].'.' ?></div><?php if ($d['status'] === 'published'): ?><a class="btn sm ghost" href="<?= e(url($pageUrl)) ?>">Published version</a><?php endif ?></div>
<?php elseif ($manage && $d['draft_at']): ?><div class="alert info"><?= icon('edit', 'sm') ?><div class="grow"><b>There are unpublished changes</b><?= $d['draft_name'] ? ' by '.e($d['draft_name']) : '' ?>, <?= e(ago($d['draft_at'])) ?>.</div><a class="btn sm ghost" href="<?= e(url($pageUrl.'?draft=1')) ?>">Preview</a><form method="post" action="<?= e(url($pageUrl.'/discard')) ?>" data-confirm="Throw away the unpublished changes? The published version stays as it is."><?= csrf_field() ?><button class="btn sm ghost">Discard</button></form></div><?php endif ?>
<?php if (!$pdf['ok']): ?><div class="alert info"><?= icon('printer', 'sm') ?><div>This document contains <?= e($pdf['language'] ?? 'special') ?> text, so there is no automatic PDF. Use <b>Print or save as PDF</b> and choose “Save as PDF” in the print window.</div></div><?php endif ?>
<?php if ($needAck): ?><div class="alert warn"><?= icon('check-circle', 'sm') ?><div class="grow"><b>Please read this document and confirm it.</b></div><a class="btn sm ghost" href="#confirm">Go to the end</a></div><?php endif ?>
</div>
<div class="cd-read<?= $long ? ' has-toc' : '' ?>">
  <?php if ($long): ?><aside class="cd-tocbox no-print"><details class="card" data-cd-toc open><summary><?= icon('list', 'sm') ?> On this page<?= icon('chevron-down', 'sm') ?></summary><nav aria-label="Table of contents"><?php foreach ($toc as [$lvl, $hid, $t]): ?><a class="l<?= $lvl ?>" href="#<?= e($hid) ?>"><?= e($t) ?></a><?php endforeach ?></nav></details></aside><?php endif ?>
  <div class="cd-main">
    <article class="card cd-paper">
      <header class="cd-lh"><?php if ($logo = company_logo_url()): ?><img src="<?= e($logo) ?>" alt=""><?php else: ?><span class="cd-lh-ini" aria-hidden="true"><?= e(mb_strtoupper(mb_substr(company_name(), 0, 1))) ?></span><?php endif ?><b><?= e(company_name()) ?></b><span class="pill pill-<?= e($catCol) ?>"><?= icon($catIc, 'sm') ?> <?= e($catLabel) ?></span></header>
      <h1><?= e($w['title']) ?></h1>
      <p class="cd-meta"><?php if ($draft): ?>Draft<?php if ($d['draft_at']): ?> · Saved <?= e(ago($d['draft_at'])) ?><?php endif ?><?php else: ?>Version <?= (int) $d['version'] ?> · Published <?= e(fdate($d['published_at'])) ?><?php endif ?></p>
      <?php if (trim($w['description']) !== ''): ?><p class="cd-about"><?= nl2br(e($w['description'])) ?></p><?php endif ?>
      <?php if ($note): ?><p class="cd-note no-print"><?= icon('history', 'sm') ?> <span><b>What changed:</b> <?= e($note) ?></span></p><?php endif ?>
      <div class="rte-doc cd-body"><?= $html !== '' ? $html : '<p class="muted">Nothing written yet.</p>' ?></div>
    </article>
    <?php if (!$draft && (int) $d['requires_ack'] || $ask): ?><section class="card cd-confirm no-print" id="confirm">
      <?php if ((int) $d['requires_ack']): ?><div class="cd-step"><span class="cd-step-ic <?= $ack ? 'ok' : '' ?>"><?= icon($ack ? 'check' : 'book', 'sm') ?></span><div class="grow"><b><?= $ack ? 'You confirmed this document' : 'Have you read it?' ?></b><div class="small muted"><?= $ack ? e(fdatetime($ack)) : 'Your confirmation is saved with date and time.' ?></div></div>
        <?php if (!$ack && !$by): ?><form method="post" action="<?= e(url($pageUrl.'/ack')) ?>"><?= csrf_field() ?><button class="btn primary"><?= icon('check', 'sm') ?> I have read this</button></form><?php endif ?></div><?php endif ?>
      <?php if ($ask): ?><div class="cd-step"><span class="cd-step-ic ask"><?= icon('message', 'sm') ?></span><div class="grow"><b>Do you disagree with something?</b><div class="small muted">Tell your manager or an admin what you do not agree with.</div></div><button type="button" class="btn ghost" data-cd-contact="<?= $id ?>" data-title="<?= e($d['title']) ?>"><?= icon('message', 'sm') ?> Contact manager or admin</button></div><?php endif ?>
      <?php if ($by && $needAck): ?><p class="small muted mb0"><?= icon('lock', 'sm') ?> Only <?= e($who) ?> can confirm this. You are logged in to their account.</p><?php endif ?>
    </section><?php endif ?>
  </div>
</div>
<?= $ask ? partial('hr::documents/_contact', ['contacts' => $contacts]) : '' ?>
<?php if (!empty($_GET['print'])): ?><span data-print-now hidden></span><?php endif ?>
