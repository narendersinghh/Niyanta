<?php
use Modules\Admin\Services\SettingsSchema;
$pages = \Modules\Admin\Controllers\SettingsController::PAGES;
$byGroup = []; $at = array_flip(array_keys($tabs));
foreach ($tabs as $k => $t) { $byGroup[$t[5]][$k] = $t; }
/* the two long groups lead the two columns, the short ones fill up below */
$order = array_intersect_key(array_merge(array_flip(['workspace', 'system', 'people', 'clients', 'work']), SettingsSchema::groups()), $byGroup);
?>
<div class="set-shell">
<?= partial('admin::settings/_nav', ['tabs' => $tabs, 'tab' => 'home']) ?>
<div class="set-main">
<?= partial('partials/page_head', ['title' => 'Settings', 'subtitle' => 'Pick what you want to change.', 'crumbs' => [['System'], ['Settings']]]) ?>
<div class="grid g2 masonry">
<?php foreach ($order as $gk => [$gl, , $gi, $gc]): ?>
<section class="card sl"><h3><?= e($gl) ?></h3>
  <?php foreach ($byGroup[$gk] as $k => [$label, $ic, $desc, , , , $bundle]): [$st, $tone] = $status[$k] ?? ['', '']; $off = $bundle && !\Core\Features::bundleEnabled($bundle); ?>
  <a href="<?= e(url($pages[$k] ?? '/admin/settings/'.$k)) ?>"><span class="ic-chip" style="--c:<?= menu_color($at[$k]) ?>"><?= icon($ic, 'sm') ?></span><span class="sl-t"><b><?= e($label) ?></b><small><?= e($desc) ?></small></span><?php if ($off): ?><span class="pill pill-gray">Off</span><?php elseif ($tone === 'warn'): ?><span class="pill pill-lemon"><?= e($st) ?></span><?php endif ?><?= icon('chevron-right', 'sm') ?></a>
  <?php endforeach ?>
</section>
<?php endforeach ?>
</div>
</div>
</div>
