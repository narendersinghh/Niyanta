<?php
use Modules\Admin\Services\SettingsSchema;
$pages = \Modules\Admin\Controllers\SettingsController::PAGES;
$byGroup = []; $at = array_flip(array_keys($tabs));
foreach ($tabs as $k => $t) { $byGroup[$t[5]][$k] = $t; } ?>
<div class="set-shell">
<?= partial('admin::settings/_nav', ['tabs' => $tabs, 'tab' => 'home']) ?>
<div class="set-main">
<?= partial('partials/page_head', ['title' => 'Settings', 'subtitle' => 'Search for an option or pick a page.', 'crumbs' => [['System'], ['Settings']]]) ?>
<label class="set-find"><span class="sr">Search settings</span><?= icon('search') ?><input type="search" data-set-find placeholder="Search all settings, e.g. grace period, logo" autocomplete="off"></label>
<div class="card sl set-hits" data-set-hits hidden aria-live="polite">
<?php foreach (SettingsSchema::searchIndex() as [$l, $w, $u, $x]): ?><a href="<?= e(url($u)) ?>" data-k="<?= e(mb_strtolower($l.' '.$w.' '.$x)) ?>" hidden><span class="sl-t"><b><?= e($l) ?></b><small><?= e($w) ?></small></span><?= icon('chevron-right', 'sm') ?></a><?php endforeach ?>
<p class="muted small mb0" data-set-none hidden>No setting found. Try another word.</p></div>
<div class="grid g2 masonry" data-set-all>
<?php foreach (array_intersect_key(SettingsSchema::GROUPS, $byGroup) as $gk => [$gl]): ?>
<section class="card sl"><h3><?= e($gl) ?></h3>
  <?php foreach ($byGroup[$gk] as $k => [$label, $ic, $desc, , , , $bundle]): [$st, $tone] = $status[$k] ?? ['', '']; $off = $bundle && !\Core\Features::bundleEnabled($bundle); ?>
  <a href="<?= e(url($pages[$k] ?? '/admin/settings/'.$k)) ?>"><span class="ic-chip" style="--c:<?= menu_color($at[$k]) ?>"><?= icon($ic, 'sm') ?></span><span class="sl-t"><b><?= e($label) ?></b><small><?= e($desc) ?></small></span><?php if ($off): ?><span class="pill pill-gray">Off</span><?php elseif ($tone === 'warn'): ?><span class="pill pill-lemon"><?= e($st) ?></span><?php endif ?><?= icon('chevron-right', 'sm') ?></a>
  <?php endforeach ?>
</section>
<?php endforeach ?>
</div>
</div>
</div>
