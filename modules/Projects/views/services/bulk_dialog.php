<?php
/* Create projects from services: one project per service × client, named "<Client> – <Service>". Pairs that already have an open
   project are skipped by the server; on a client page ($fixedClient) the services with an open project are shown as done. */
$fixed = $fixedClient ?? null; $open = array_flip(array_map('intval', $openServices ?? []));
?>
<dialog class="modal svc-dlg" id="svc-bulk" aria-label="Create projects from services"><div class="modal-head"><h3>Create projects from services</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
<form class="modal-body form" method="post" action="<?= e(url('/projects/bulk')) ?>"><?= csrf_field() ?><input type="hidden" name="return" value="<?= e($return ?? '/projects') ?>">
  <?php if ($fixed): ?><input type="hidden" name="client_ids[]" value="<?= (int) $fixed['id'] ?>"><?php endif ?>
  <div class="field"><label class="lbl">Services</label><div class="svc-grid"><?php foreach ($services as $s): $done = isset($open[(int) $s['id']]); ?>
    <label class="svc-opt<?= $done ? ' is-off' : '' ?>"<?= $done ? ' title="'.e($fixed['name']).' already has an open '.e($s['name']).' project"' : '' ?>><input type="checkbox" name="service_ids[]" value="<?= (int) $s['id'] ?>"<?= $done ? ' disabled' : '' ?>><i class="svc-dot c-<?= e($s['color']) ?>"></i><span class="truncate"><?= e($s['name']) ?></span><?= $done ? icon('check', 'sm') : '' ?></label>
  <?php endforeach ?></div></div>
  <?php if (!$fixed): ?>
  <div class="field"><div class="flex between wrap"><label class="lbl">Clients</label><?php if (count($clients) > 8): ?><input type="search" class="member-search" placeholder="Filter clients…" data-filter-list="#svc-bulk-clients" aria-label="Filter clients"><?php endif ?></div>
    <div class="svc-grid" id="svc-bulk-clients"><?php foreach ($clients as $cid => $c): ?><label class="svc-opt" data-name="<?= e(mb_strtolower($c['label'])) ?>"><input type="checkbox" name="client_ids[]" value="<?= (int) $cid ?>"><span class="truncate"><?= e($c['label']) ?></span></label><?php endforeach ?></div>
    <?php if (!$clients): ?><p class="small muted mb0">No active clients yet.</p><?php endif ?></div>
  <?php endif ?>
  <p class="hint">One project per <?= $fixed ? 'service for <b>'.e($fixed['name']).'</b>' : 'service and client' ?>, named “Client – Service”. It starts Active today with you as manager and the service description; a pair that already has an active or on-hold project is skipped.</p>
  <div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary"><?= icon('check', 'sm') ?> Create projects</button></div>
</form></dialog>
