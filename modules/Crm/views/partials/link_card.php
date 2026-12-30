<?php
/* "Private client link" on the client page, for people who edit the client: $c (client), $link (ClientLink::get). */
$cid = (int) $c['id']; $off = !$link['enabled']; $closed = $c['status'] === 'inactive'; $u = $link['url'];
$text = 'Hi '.$c['name'].', this is your private page with us. Send us requests, photos and files here, and see what we share with you: '.$u;
$wa = $c['whatsapp'] ?: $c['phone'];
$post = static fn (string $path, string $label, string $icon, string $confirm = '', string $extra = '') => '<form method="post" action="'.e(url('/clients/'.$cid.$path)).'"'.($confirm ? ' data-confirm="'.e($confirm).'"' : '').'>'.csrf_field().$extra.'<button class="btn sm ghost">'.icon($icon, 'sm').' '.$label.'</button></form>';
?>
<section class="card" id="link">
  <div class="card-head"><h3>Private client link</h3><span class="pill pill-<?= $off || $closed || !$u ? 'gray' : 'mint' ?>"><?= $off || $closed || !$u ? 'Off' : 'On' ?></span></div>
  <?php if ($closed): ?><p class="small muted mb0">The link is closed while the client is inactive.</p>
  <?php elseif (!$u): ?><p class="small muted"><?= $link['created_at'] ? 'The saved link cannot be read any more. Make a new one.' : 'The link cannot be stored safely: the PHP extension "sodium" is switched off on the server.' ?></p><?php if ($link['created_at']): ?><div class="lk-acts"><?= $post('/link', 'New link', 'refresh') ?></div><?php endif ?>
  <?php elseif ($off): ?><p class="small muted">The client cannot open the page now.</p><div class="lk-acts"><?= $post('/link/switch', 'Switch on', 'check', '', '<input type="hidden" name="on" value="1">') ?></div>
  <?php else: ?>
  <p class="small muted">Here the client sends requests and files, and sees the folders you share. No login: whoever has the link can use it. <button type="button" class="lk-more" data-modal="lk-help">More</button></p>
  <div class="lk-url"><input type="text" readonly value="<?= e($u) ?>" aria-label="Private link"><button type="button" class="btn sm primary" data-copy="<?= e($u) ?>"><?= icon('copy', 'sm') ?> Copy</button></div>
  <div class="lk-acts"><a class="btn sm ghost" href="<?= e($u) ?>" target="_blank" rel="noopener noreferrer"><?= icon('external', 'sm') ?> Open</a>
    <?php if ($wa): ?><a class="btn sm ghost" href="<?= e(wa_link($wa, $text)) ?>" target="_blank" rel="noopener noreferrer"><?= icon('whatsapp', 'sm') ?> WhatsApp</a><?php endif ?>
    <?php if ($c['email']): ?><a class="btn sm ghost" href="mailto:<?= e($c['email']) ?>?subject=<?= rawurlencode('Your private page at '.company_name()) ?>&amp;body=<?= rawurlencode($text) ?>"><?= icon('mail', 'sm') ?> Email</a><?php endif ?>
    <?= $post('/link', 'New link', 'refresh', 'Make a new link? The old one stops working at once, also for the client.') ?><?= $post('/link/switch', 'Switch off', 'eye-off', '', '<input type="hidden" name="on" value="0">') ?></div>
  <dialog class="modal" id="lk-help" aria-labelledby="lk-help-t"><div class="modal-head"><h3 id="lk-help-t">Private client link</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
    <div class="modal-body"><p><b>The client can</b> send text, photos, videos and files, see if a request is received, in progress or done, and open the folders marked “Client can see this folder” in the Files tab of their projects.</p><p><b>The client never sees</b> tasks, comments, hours, prices, invoices, other files or other clients.</p><p><b>Sent to the wrong person?</b> Press “New link”. The old address stops working at once.</p><p class="mb0"><b>New requests</b> are in the menu under “Client requests”. Make a task with one click; the client sees when it is done.</p></div></dialog>
  <?php endif ?>
</section>
