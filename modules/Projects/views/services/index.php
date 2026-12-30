<?php
use Modules\Projects\Services\ProjectService as PS;
$arch = $tab === 'archived';
$actions = '<button type="button" class="btn primary" data-modal="svc-new">'.icon('plus', 'sm').' Add service</button>';
$form = static function (?array $s): string {
  $sid = $s['id'] ?? null; $p = 'sv'.($sid ?? 'n').'-'; $color = $s['color'] ?? PS::COLORS[0];
  ob_start(); ?>
  <form class="modal-body form" method="post" action="<?= e(url($sid ? '/services/'.$sid : '/services')) ?>"><?= csrf_field() ?>
    <div class="field"><label for="<?= $p ?>name">Service name *</label><input id="<?= $p ?>name" type="text" name="name" required maxlength="120" value="<?= e($s['name'] ?? '') ?>" placeholder="e.g. SEO, Website development"></div>
    <div class="field"><label for="<?= $p ?>desc">Description</label><textarea id="<?= $p ?>desc" name="description" rows="3" maxlength="5000" placeholder="What the service includes" data-write="service description"><?= e($s['description'] ?? '') ?></textarea><div class="hint">Copied into new projects of this service as their description.</div></div>
    <div class="field"><label for="<?= $p ?>price">Default price</label><input id="<?= $p ?>price" type="number" name="price" min="0" max="9999999999" step="0.01" inputmode="decimal" value="<?= e((string) ($s['price'] ?? '')) ?>" placeholder="Optional"><div class="hint">For reference only, it is not copied into quotations or invoices.</div></div>
    <div class="field"><label class="lbl">Colour</label><div class="swatches"><?php foreach (PS::SWATCHES as $c => $cn): ?><label class="swatch ac-<?= e($c) ?>" title="<?= e($cn) ?>"><input type="radio" name="color" value="<?= e($c) ?>"<?= checked(PS::swatch($color) === $c) ?> aria-label="<?= e($cn) ?>"><span><?= icon('check', 'sm') ?></span></label><?php endforeach ?></div></div>
    <div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary"><?= icon('check', 'sm') ?> <?= $sid ? 'Save service' : 'Add service' ?></button></div>
  </form>
  <?php return (string) ob_get_clean(); };
?>
<div class="pj">
<?= partial('partials/page_head', ['title' => 'Services', 'subtitle' => 'What your company sells. Pick a service and a client to create a project.', 'crumbs' => [['Work'], ['Projects', '/projects'], ['Services']], 'actions' => $actions]) ?>
<nav class="tabs mb" aria-label="Service status"><?php foreach (['active' => ['Active', 'zap'], 'archived' => ['Archived', 'package']] as $t => [$l, $ic]): ?><a href="<?= e(url('/services'.($t === 'active' ? '' : '?tab='.$t))) ?>" class="<?= $tab === $t ? 'active' : '' ?>"<?= $tab === $t ? ' aria-current="page"' : '' ?>><?= icon($ic, 'sm') ?> <?= $l ?> <span class="tab-n"><?= (int) $tabCounts[$t] ?></span></a><?php endforeach ?></nav>
<?php if (!$services): ?>
  <div class="card"><?= $arch ? empty_state('No archived services', 'Archived services are hidden from pickers; their projects keep them.', 'empty-box') : empty_state('No services yet', 'Add the services you sell, like SEO or Website development, then create a project per client and service in one step.', 'rocket', '<button type="button" class="btn primary mt" data-modal="svc-new">'.icon('plus', 'sm').' Add service</button>') ?></div>
<?php else: ?>
<div class="card">
  <div class="table-wrap"><table class="table svc-table">
    <thead><tr><th>Service</th><th class="num-r">Default price</th><th>Ready tasks</th><th class="num-r">Projects</th><th><span class="sr">Actions</span></th></tr></thead>
    <tbody><?php foreach ($services as $s): $c = $n[$s['id']] ?? ['total' => 0, 'open' => 0, 'clients' => 0]; $sid = (int) $s['id']; ?>
      <tr>
        <td class="wrap"><div class="svc-name"><i class="svc-dot c-<?= e($s['color']) ?>"></i><div><b><?= e($s['name']) ?></b><?php if ($s['description']): ?><span class="t-sub"><?= e(str_limit($s['description'], 120)) ?></span><?php endif ?></div></div></td>
        <td class="num-r"><?= $s['price'] !== null ? e(money($s['price'])) : '<span class="muted">-</span>' ?></td>
        <td class="nowrap"><?php if ($rt = $np['ready'][$sid] ?? null): ?><a class="b" href="<?= e(url('/services/'.$sid.'/tasks')) ?>"><?= e(plural($rt[0], 'task')) ?></a><span class="t-sub">about <?= e(plural($rt[1], 'working day')) ?></span><?php else: ?><a class="btn sm ghost" href="<?= e(url('/services/'.$sid.'/tasks')) ?>"><?= icon('plus', 'sm') ?> Add list</a><?php endif ?></td>
        <td class="num-r nowrap"><a class="b" href="<?= e(url('/projects?service='.$sid)) ?>"><?= (int) $c['open'] ?> open</a><span class="t-sub"><span title="Including completed and inactive"><?= (int) $c['total'] ?> in total</span><?php if ($crm): ?> · <?= (int) $c['clients'] ?> client<?= (int) $c['clients'] === 1 ? '' : 's' ?><?php endif ?></span></td>
        <td class="num-r"><details class="dd"><summary class="btn icon sm ghost" aria-label="Service actions" title="Actions"><?= icon('more') ?></summary><div class="dd-menu">
          <?php if (!$arch): ?><button type="button" data-modal="pj-new" data-service="<?= $sid ?>"><?= icon('plus', 'sm') ?> New project</button><?php endif ?>
          <button type="button" data-modal="sv-<?= $sid ?>"><?= icon('edit', 'sm') ?> Edit service</button>
          <a href="<?= e(url('/services/'.$sid.'/tasks')) ?>"><?= icon('check-square', 'sm') ?> Ready tasks</a>
          <form method="post" action="<?= e(url('/services/'.$sid.'/status')) ?>"><?= csrf_field() ?><input type="hidden" name="status" value="<?= $arch ? 'active' : 'archived' ?>"><button><?= icon($arch ? 'refresh' : 'package', 'sm') ?> <?= $arch ? 'Restore' : 'Archive' ?></button></form>
          <?php if (!(int) $c['total']): ?><div class="sep"></div><form method="post" action="<?= e(url('/services/'.$sid.'/delete')) ?>" data-confirm="Delete this service? This cannot be undone."><?= csrf_field() ?><button class="danger-text"><?= icon('trash', 'sm') ?> Delete</button></form><?php endif ?>
        </div></details>
        <dialog class="modal" id="sv-<?= $sid ?>" aria-label="Edit service"><div class="modal-head"><h3>Edit service</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div><?= $form($s) ?></dialog></td>
      </tr>
    <?php endforeach ?></tbody>
  </table></div>
</div>
<?php endif ?>
<dialog class="modal" id="svc-new" aria-label="Add service"><div class="modal-head"><h3>Add service</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div><?= $form(null) ?></dialog>
<?= partial('projects::projects/new_dialog', ['np' => $np]) ?>
</div>
