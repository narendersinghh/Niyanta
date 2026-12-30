<?php
/* The one way to start a project (projects, services and client pages): client + service, the name "<Client> – <Service>" fills in by itself (js/projects.js).
   $np from ServiceCatalog::newProject(); optional $np['client'] / $np['service'] preselect, $np['fixed'] = [id, name, label] locks the client. "More options" opens the full form with the same values. */
$f = $np['fixed'] ?? null; $mine = (string) old('quick') === '1';
$val = static fn (string $k, $d) => $mine ? old($k, $d) : $d;
$err = static fn (string $k) => $mine ? error_for($k) : '';
$svId = $mine ? (int) (((array) old('service_ids', []))[0] ?? 0) : (int) ($np['service'] ?? 0);
?>
<dialog class="modal" id="pj-new" aria-label="New project"<?= $mine && errors() ? ' data-open' : '' ?>><div class="modal-head"><h3>New project</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
<form class="modal-body form" method="post" action="<?= e(url('/projects')) ?>" data-pj-form="quick" data-ready="<?= e(json_encode((object) $np['ready'])) ?>" data-pairs="<?= e(json_encode($np['pairs'])) ?>"><?= csrf_field() ?><input type="hidden" name="quick" value="1">
  <?php if ($f): ?><input type="hidden" name="client_id" id="p-client" value="<?= (int) $f['id'] ?>" data-name="<?= e($f['name']) ?>"><div class="field"><label>Client</label><div class="b"><?= e($f['label']) ?></div><?= $err('client_id') ?></div>
  <?php elseif ($np['crm']): ?><div class="field"><label for="p-client">Client</label><select id="p-client" name="client_id"><option value="">Internal / no client</option><?php foreach ($np['clients'] as $cid => $c): ?><option value="<?= (int) $cid ?>" data-name="<?= e($c['name']) ?>"<?= selected($cid, $val('client_id', $np['client'] ?? '')) ?>><?= e($c['label']) ?></option><?php endforeach ?></select><?= $err('client_id') ?></div><?php endif ?>
  <div class="field"><label for="p-service">Service</label><?php if ($np['services']): ?><select id="p-service" name="service_ids[]"><option value="">No service</option><?php foreach ($np['services'] as $s): ?><option value="<?= (int) $s['id'] ?>" data-name="<?= e($s['name']) ?>"<?= selected($s['id'], $svId) ?>><?= e($s['name']) ?></option><?php endforeach ?></select><p class="hint pj-dup hide" data-pj-dup role="status">This client already has an open project for this service. You can still create another one.</p><?= $err('service_ids') ?><?php else: ?><p class="hint mb0"><a href="<?= e(url('/services')) ?>">Add your services</a> (SEO, Website development…) to pick one here.</p><?php endif ?></div>
  <input type="hidden" name="ready_tasks" value="0"><label class="check rt-new hide" data-pj-ready><input type="checkbox" name="ready_tasks" value="1"<?= checked($val('ready_tasks', '1') !== '0') ?>><span data-pj-ready-text></span></label>
  <div class="field"><label for="p-name">Project name *</label><input id="p-name" type="text" name="name" value="<?= e($val('name', '')) ?>" required maxlength="190" placeholder="<?= $np['services'] ? 'Fills in from the client and service' : 'e.g. Website redesign' ?>"><?= $err('name') ?></div>
  <p class="small muted mb0">Starts today as Active, with you as the project manager. Team, dates and budget can be added any time.</p>
  <div class="form-actions"><a class="btn ghost" href="<?= e(url('/projects/create')) ?>" data-pj-more>More options</a><button class="btn primary"><?= icon('check', 'sm') ?> Create project</button></div>
</form></dialog>
