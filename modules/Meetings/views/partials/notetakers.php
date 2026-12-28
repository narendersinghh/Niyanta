<?php
/* The one "Connect note taker" dialog: pick the note taker, paste its API key; the help below the key follows the choice (js/meetings.js). $providers from Notetakers::all() */
$err = errors()['api_key'] ?? null; $sel = $err && isset($providers[(string) old('provider')]) ? (string) old('provider') : (string) array_key_first($providers);
?>
<dialog class="modal mt-connect" id="mt-connect" aria-labelledby="mt-connect-t"<?= $err ? ' data-open' : '' ?>><form method="post" action="<?= e(url('/meetings/connections')) ?>"><?= csrf_field() ?><input type="hidden" name="replace" value="<?= $err ? (int) old('replace') : 0 ?>" data-mt-nt-replace>
  <div class="modal-head"><h3 id="mt-connect-t">Connect note taker</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
  <div class="modal-body form">
    <div class="field"><label id="mt-nt-l">Your note taker</label><div class="mt-nt-pick" role="radiogroup" aria-labelledby="mt-nt-l"><?php foreach ($providers as $k => $m): ?><label class="mt-nt"><input type="radio" name="provider" value="<?= e($k) ?>" data-mt-nt required<?= $k === $sel ? ' checked' : '' ?>><span class="mt-ic"><?= icon($m['icon'], 'sm') ?></span><b><?= e($m['label']) ?></b></label><?php endforeach ?></div></div>
    <div class="field"><label for="mt-nt-key">API key</label><input id="mt-nt-key" type="password" name="api_key" autocomplete="new-password" placeholder="Paste the key here" maxlength="300" required><?= error_for('api_key') ?>
      <?php foreach ($providers as $k => $m): ?><div class="mt-nt-help<?= $k === $sel ? '' : ' hide' ?>" data-mt-nt-help="<?= e($k) ?>"><?= icon('key', 'sm') ?><span><?= e($m['hint']) ?> <a href="<?= e($m['docs']) ?>" target="_blank" rel="noopener noreferrer">Help</a></span></div><?php endforeach ?></div>
    <p class="small muted mb0">New meetings then arrive by themselves. The key is stored encrypted and only used to read your meetings.</p>
    <div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary"><?= icon('link', 'sm') ?> Connect</button></div>
  </div>
</form></dialog>
