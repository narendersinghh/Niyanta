<?php use Modules\Reports\Services\{Charts, Health, Reports, Tiles, Ui};
$extra = $tab === 'projects' && $show !== 'open' ? ['show' => $show] : []; $q = '?'.http_build_query($p->query() + $extra); $t = $totals['tasks'] ?? null; $h = $totals['hours'] ?? null; $tabs = Reports::tabs();
echo partial('partials/page_head', ['title' => 'Company Reports', 'subtitle' => $p->label().', compared with '.$p->against(),
  'actions' => '<a class="btn ghost" href="'.e(url('/reports/'.$tab.'/csv'.$q)).'">'.icon('download', 'sm').' CSV</a><a class="btn primary" href="'.e(url('/reports/'.$tab.'/pdf'.$q)).'">'.icon('download', 'sm').' PDF report</a>']); ?>
<nav class="tabs rp-tabs" aria-label="Report"><?php foreach ($tabs as $k => [$l, $ic]): ?><a href="<?= e(Ui::url($k, $p)) ?>"<?= $k === $tab ? ' class="active" aria-current="page"' : '' ?>><?= icon($ic, 'sm') ?> <?= e($l) ?></a><?php endforeach ?></nav>
<?= partial('reports::partials/period', ['p' => $p, 'path' => $tab, 'extra' => $extra]) ?>
<?php if (!$rows): ?><div class="card"><?= empty_state($tab === 'projects' ? 'No projects here' : ($tab === 'clients' ? 'No active clients yet' : 'Nobody to report on yet'), $tab === 'managers' ? 'People appear here once they manage a project or a client.' : 'There is nothing to show for this list.', 'reports-chart') ?></div>
<?php if ($tab === 'projects' && $show !== 'all'): ?><p class="center mt"><a class="btn ghost sm" href="<?= e(Ui::url('projects', $p, ['show' => 'all'])) ?>">Show all projects</a></p><?php endif ?><?php return; endif;
$hl = $totals['health']; $people = $tab === 'managers' || $tab === 'members'; $noun = Tiles::NOUN[$tab];
echo partial('reports::partials/kpi', ['tiles' => Tiles::tab($tab, $totals)]);
$parts = Health::parts($hl); ?>
<div class="rp-top">
  <?= partial('reports::partials/trend', ['trend' => $trend, 'p' => $p, 'what' => $tab === 'managers' ? 'Work on managed projects' : ($tab === 'members' ? 'Work of the whole team' : 'Project work')]) ?>
  <div class="card rp-stat"><div class="card-head"><h3>Status now</h3></div><?= Charts::donut($parts, (string) $totals['n'], $totals['n'] === 1 ? $noun[0] : $noun[1]) ?><?= Charts::legend(array_map(static fn ($x) => [$x[0], $x[2], $x[1]], $parts)) ?></div>
</div>
<?php /* two rankings: what was due, and where the hours went */
$top = 10; $who = static fn ($r) => Ui::url($tab.'/'.(int) $r['id'], $p); $cards = [];
if ($t) {
  $l = array_filter($rows, static fn ($r) => $r['tasks']['ontime'] + $r['tasks']['late'] + $r['tasks']['missed'] > 0); usort($l, static fn ($a, $b) => $b['tasks']['judged'] <=> $a['tasks']['judged']);
  if ($l) { $cards[] = ['Tasks due in this period', Charts::rows(array_map(static fn ($r) => [$r['name'], $who($r), array_map(static fn ($k, $d) => [$d[0], $r['tasks'][$k], $d[1]], array_keys(Charts::DUE), Charts::DUE), $r['tasks']['rate'].'%'], array_slice($l, 0, $top)), 'Tasks due by outcome'), Charts::legend(array_values(Charts::DUE)), count($l), 'The number at the end is the share finished on time.']; } }
if ($h) {
  $sec = static fn ($r) => $tab === 'managers' ? ($r['team_hours']['cur'] ?? $r['hours']['cur']) : (is_array($r['hours']) ? $r['hours']['cur'] : $r['hours']); $l = array_filter($rows, static fn ($r) => $sec($r) > 0); usort($l, static fn ($a, $b) => $sec($b) <=> $sec($a)); $exp = $tab === 'members' && array_filter($l, static fn ($r) => !empty($r['expected']));
  if ($l) { $cards[] = [$tab === 'managers' && isset(reset($l)['team_hours']) ? 'Hours on their projects' : 'Hours tracked', Charts::rows(array_map(static fn ($r) => [$r['name'], $who($r), [['Hours', round($sec($r) / 3600, 1), 'sky']], Ui::h($sec($r)), $exp ? ($r['expected'] ?? 0) / 3600 : null], array_slice($l, 0, $top)), 'Hours tracked'), '', count($l), $exp ? 'The thin line marks the scheduled hours.' : '']; } }
if ($cards): ?><div class="grid <?= count($cards) > 1 ? 'g2' : '' ?> rp-ranks"><?php foreach ($cards as [$ti, $body, $leg, $n, $hint]): ?><div class="card"><div class="card-head"><h3><?= e($ti) ?></h3><?php if ($n > $top): ?><span class="muted small">Top <?= $top ?> of <?= $n ?></span><?php endif ?></div><?= $leg.$body ?><?php if ($hint): ?><p class="muted xs mb0 rp-hint"><?= e($hint) ?></p><?php endif ?></div><?php endforeach ?></div><?php endif ?>

<section class="<?= $tab === 'managers' ? 'rp-sec' : 'card rp-sec' ?>" data-rp-list>
  <div class="rp-bar"><h2><?= e($tabs[$tab][0]) ?></h2>
    <?php if ($tab === 'projects'): ?><nav class="tabs" aria-label="Which projects"><?php foreach (['open' => 'Open', 'completed' => 'Completed', 'all' => 'All'] as $k => $l): ?><a href="<?= e(Ui::url('projects', $p, $k === 'open' ? [] : ['show' => $k])) ?>"<?= $k === $show ? ' class="active"' : '' ?>><?= e($l) ?></a><?php endforeach ?></nav><?php endif ?>
    <?php if (count($parts) > 1): ?><div class="rp-chips" role="group" aria-label="Status"><?php foreach (['risk', 'warn', 'ok', 'hold', 'done'] as $k): if (empty($hl[$k])) { continue; } ?><button type="button" class="rp-chip" data-rp-h="<?= $k ?>" aria-pressed="false"><i class="s-<?= Health::COLOURS[$k] ?>"></i><?= e(Health::LABELS[$k]) ?> <b><?= (int) $hl[$k] ?></b></button><?php endforeach ?></div><?php endif ?>
    <?php if (count($rows) > 5): ?><input type="search" class="input rp-q" data-rp-q placeholder="Search by name" aria-label="Search by name"><?php endif ?></div>
<?php if ($tab === 'managers'): ?><div class="rp-cards"><?php foreach ($rows as $r) { echo partial('reports::partials/manager', ['r' => $r, 'p' => $p, 'unread' => $notes[(int) $r['id']] ?? 0]); } ?></div>
<?php elseif ($tab === 'members'): echo partial('reports::partials/members', ['rows' => $rows, 'p' => $p, 'notes' => $notes]);
elseif ($tab === 'projects'): echo partial('reports::partials/projects', ['rows' => $rows, 'p' => $p, 'sortable' => true]);
else: echo partial('reports::partials/clients', ['rows' => $rows, 'p' => $p, 'sortable' => true]); endif ?>
  <p class="muted center hide" data-rp-none>Nothing matches. Clear the search or the status filter.</p>
</section>
<?= partial('reports::partials/rules', ['tab' => $tab]) ?>
<?php if ($people) { echo partial('reports::partials/note_dialog', ['projectOptions' => $projectOptions, 'return' => '/reports/'.$tab.$q]); } ?>
