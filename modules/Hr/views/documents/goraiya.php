<?php
/* Create with Goraiya (super admins). $topics, $facts [heading => sentences], $have [lower title => id], $ai [ready, reason], $state (queue) */
$ready = $ai[0]; $sel = (array) old('topics', []);
?>
<?= partial('partials/page_head', ['title' => 'Create with Goraiya', 'subtitle' => 'Choose documents. Goraiya writes drafts from your Niyanta settings.', 'crumbs' => [['Company documents', '/hr/documents'], ['Create with Goraiya']], 'actions' => '<a class="btn ghost" href="'.e(url('/hr/documents?show=draft')).'">'.icon('file-text', 'sm').' Drafts</a>']) ?>
<div class="cd-legal"><?= icon('shield', 'sm') ?><div><b>Review before publishing.</b> Goraiya writes finished drafts from what is set up in Niyanta and leaves out what it does not know. You can edit them at any time. The text is not legal advice.</div></div>
<section class="card cd-jobs" id="progress" data-cd-jobs='<?= e(json_encode($state, JSON_UNESCAPED_UNICODE)) ?>'<?= $state['jobs'] ? '' : ' hidden' ?>><div class="card-head"><h3><?= icon('sparkles', 'sm') ?> Your drafts</h3><span class="small muted" data-cd-jobs-sum></span></div><div data-cd-jobs-list></div></section>
<?php if (!$ready): ?><div class="card"><?= empty_state('Goraiya cannot write right now', (string) $ai[1], 'ai-robot', '<div class="flex wrap" style="justify-content:center"><a class="btn primary" href="'.e(url('/admin/settings')).'">'.icon('settings', 'sm').' Open settings</a><a class="btn ghost" href="'.e(url('/hr/documents/write')).'">'.icon('edit', 'sm').' Write it yourself</a></div>') ?></div>
<?php else: ?>
<form method="post" action="<?= e(url('/hr/documents/goraiya')) ?>" class="form" data-cd-topics><?= csrf_field() ?>
  <?php if (errors()): ?><div class="alert error mb0"><?= icon('alert', 'sm') ?> <?= e(implode(' ', errors())) ?></div><?php endif ?>
  <div class="cd-topics"><?php $cols = ['lav', 'mint', 'sky', 'peach', 'lemon', 'pink']; $i = 0; foreach ($topics as $k => $t): $c = $cols[$i++ % 6]; $has = $have[mb_strtolower($t[0])] ?? null; ?>
    <label class="cd-topic"><input type="checkbox" name="topics[]" value="<?= e($k) ?>"<?= in_array($k, $sel, true) ? ' checked' : '' ?>><span class="cd-topic-ic bg-<?= $c ?>"><?= icon($t[2]) ?></span><span class="grow"><b><?= e($t[0]) ?></b><span class="small muted"><?= e($t[3]) ?></span><?php if ($has): ?><span class="xs cd-has"><?= icon('info', 'sm') ?> A document with this title exists</span><?php endif ?></span><span class="cd-tick" aria-hidden="true"><?= icon('check', 'sm') ?></span></label><?php endforeach ?></div>
  <div class="card cd-own"><div class="form-grid">
    <div class="field"><label for="cd-own">Your own topic</label><input id="cd-own" type="text" name="own" maxlength="150" value="<?= e(old('own')) ?>" placeholder="e.g. Social media policy"></div>
    <div class="field"><label for="cd-extra">Extra wishes</label><textarea id="cd-extra" name="extra" rows="3" maxlength="3000" placeholder="e.g. Notice period is 30 days. Keep it short and friendly."><?= e(old('extra')) ?></textarea><div class="hint">Used for every document you choose now. Do not add personal data.</div></div></div>
    <div class="cd-go"><details class="cd-facts"><summary><?= icon('eye', 'sm') ?> What Goraiya knows about your company</summary><div class="cd-facts-body"><p class="xs muted">Only these facts from your settings are sent, never salaries, personal data or keys.</p><?php foreach ($facts as $h => $l): ?><h4><?= e($h) ?></h4><ul><?php foreach ($l as $s): ?><li><?= e($s) ?></li><?php endforeach ?></ul><?php endforeach ?></div></details><button class="btn primary" data-cd-go><?= icon('sparkles', 'sm') ?> <span>Write drafts</span></button></div></div>
</form>
<?php endif ?>
