<?php
/* The user's note taker connections, one compact line each. $conns from Notetakers::forUser(), $providers from Notetakers::all() */
$act = static fn (int $id, string $do, string $ic, string $label, string $attr = '') => '<form method="post" action="'.e(url('/meetings/connection/'.$id.'/'.$do)).'"'.$attr.'>'.csrf_field().'<button class="btn sm ghost">'.icon($ic, 'sm').' '.e($label).'</button></form>';
?>
<div class="mt-nt-list"><?php foreach ($conns as $c): $m = $providers[$c['provider']] ?? null; if (!$m) { continue; }
  $bad = in_array($c['state'], ['auth', 'error', 'server', 'network'], true); $wait = $c['backoff_until'] && strtotime($c['backoff_until']) > time();
  $pill = $c['state'] === 'auth' ? ['red', 'Key rejected'] : ($bad ? ['red', 'Error'] : ($wait ? ['lemon', 'Waiting'] : ($c['state'] === 'ok' ? ['mint', 'Connected'] : ['sky', 'New']))); ?>
  <div class="mt-nt-row"><span class="mt-ic<?= $bad ? ' bad' : ' ok' ?>"><?= icon($m['icon'], 'sm') ?></span>
    <div class="grow"><div class="mt-nt-name"><b><?= e($m['label']) ?></b><?= $c['label'] ? '<span class="muted">'.e($c['label']).'</span>' : '' ?><span class="pill pill-<?= $pill[0] ?>"><?= e($pill[1]) ?></span></div>
      <div class="xs muted"><?= $c['last_sync_at'] ? 'Last sync '.e(ago($c['last_sync_at'])) : 'First sync within 5 minutes' ?><?= $c['last_status'] ? ' · '.e($c['last_status']) : '' ?><?= $wait ? ' · Tries again '.e(fdatetime($c['backoff_until'])) : '' ?></div></div>
    <div class="mt-nt-acts"><?= $c['state'] === 'auth' ? '<button type="button" class="btn sm soft" data-modal="mt-connect" data-mt-nt-set="'.e($c['provider']).'" data-mt-nt-id="'.(int) $c['id'].'">'.icon('key', 'sm').' New key</button>' : $act((int) $c['id'], 'fetch', 'refresh', 'Fetch now') ?><?= $act((int) $c['id'], 'test', 'check', 'Test') ?><?= $act((int) $c['id'], 'delete', 'x', 'Disconnect', ' data-confirm="Disconnect '.e($m['label']).'? Meetings already imported stay."') ?></div></div>
<?php endforeach ?></div>
