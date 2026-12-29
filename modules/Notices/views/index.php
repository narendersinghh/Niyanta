<?php use Modules\Notices\Services\Notices as N;
$all = array_sum($counts); $to = static fn (string $k) => e(url('/notices'.(($x = array_filter(['kind' => $k, 'q' => $q, 'by' => $mine ? 'me' : ''])) ? '?'.http_build_query($x) : ''))); $add = $writes ? '<a class="btn primary" href="'.e(url('/notices/create'.($kind ? '?kind='.$kind : ''))).'">'.icon('plus', 'sm').' Add</a>' : ''; ?>
<?= partial('partials/page_head', ['title' => 'Notices & guides', 'subtitle' => 'Notices, work SOPs and guidelines for your reference.', 'crumbs' => [['Notices & guides']], 'actions' => $add]) ?>
<div class="nc-bar">
  <nav class="tabs" aria-label="Kind"><?php foreach (['' => ['', 'All', 'layers']] + N::KINDS as $k => [, $l, $ic]): ?><a class="<?= $kind === (string) $k ? 'active' : '' ?>" href="<?= $to((string) $k) ?>"<?= $kind === (string) $k ? ' aria-current="page"' : '' ?>><?= icon($ic, 'sm') ?> <?= e($l) ?> <span class="muted"><?= $k === '' ? $all : ($counts[$k] ?? 0) ?></span></a><?php endforeach ?></nav>
  <form class="nc-find" method="get" action="<?= e(url('/notices')) ?>"><?php if ($kind): ?><input type="hidden" name="kind" value="<?= e($kind) ?>"><?php endif ?>
    <?php if ($writes): ?><select name="by" data-autosubmit aria-label="Written by"><option value="">By anyone</option><option value="me"<?= selected('me', $mine ? 'me' : '') ?>>Written by me</option></select><?php endif ?>
    <label class="nc-q"><span class="sr">Search</span><?= icon('search', 'sm') ?><input type="search" name="q" value="<?= e($q) ?>" placeholder="Search title and text"></label></form>
</div>
<?php if (!$list['items']): ?><div class="card"><?= $q !== '' || $kind || $mine ? empty_state('Nothing found', 'Try another word or kind.', 'empty-box', '<a class="btn ghost" href="'.e(url('/notices')).'">Show all</a>') : empty_state('Nothing here yet', $writes ? 'Add a notice, the steps of a piece of work, or a guideline. People find it here whenever they need it.' : 'Notices, SOPs and guidelines for you appear here.', 'company-docs', $add) ?></div>
<?php else: ?><?= partial('notices::partials/cards', ['rows' => $list['items'], 'me' => (int) user()['id']]) ?><?= pager($list) ?><?php endif ?>
