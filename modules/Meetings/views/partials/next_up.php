<?php
/* Dashboard: the member's next meeting in focus, then the following ones. $next, $rows (Upcoming::mine rows), $people (attendees of $next), $uid, $listUrl, $offer (Connect / Reconnect Google Calendar or null) */
use Modules\Meetings\Services\{Schedule, Upcoming};
$day = static fn (string $at) => match (date('Y-m-d', strtotime($at))) { date('Y-m-d') => 'Today', date('Y-m-d', strtotime('+1 day')) => 'Tomorrow', default => fdate($at, 'D d M') };
$time = static fn (array $r) => ftime($r['occurred_at']).($r['ends_at'] && $r['ends_at'] > $r['occurred_at'] ? ' - '.ftime($r['ends_at']) : '');
$href = static fn (array $r) => empty($r['google']) ? ' href="'.e(url('/meetings/event/'.(int) $r['id'])).'"' : ($r['link'] ? ' href="'.e($r['link']).'" target="_blank" rel="noopener noreferrer"' : '');
$connect = $offer ? '<a class="btn sm soft" href="'.e(url('/meetings/google/connect?to=/')).'">'.icon('calendar', 'sm').' '.e($offer).'</a>' : '';
?>
<?= Upcoming::assets() ?>
<?php if (!$next && !$rows): ?>
<section class="card mp-quiet" aria-label="Upcoming meetings"><span class="mp-ic"><?= icon('calendar', 'sm') ?></span><div class="grow"><b class="small">No meetings coming up</b><div class="xs muted">Meetings you are invited to show here with a Join button.</div></div><?= $connect ?: '<a class="btn sm ghost" href="'.e(url($listUrl)).'">Meetings</a>' ?></section>
<?php else: ?>
<section class="card mp-w" aria-labelledby="mp-w-t">
  <div class="card-head"><div class="flex"><span class="mp-ic"><?= icon('calendar', 'sm') ?></span><h3 id="mp-w-t">Upcoming meetings</h3></div><div class="flex"><?= $connect ?><a class="btn icon sm ghost" href="<?= e(url($listUrl)) ?>" title="All upcoming meetings" aria-label="All upcoming meetings"><?= icon('arrow-right', 'sm') ?></a></div></div>
  <div class="mp-w-grid<?= $next && $rows ? '' : ' one' ?>">
  <?php if ($next): $mineOrg = (int) ($next['user_id'] ?? 0) === $uid; $live = Upcoming::live($next); $team = array_slice($people, 0, 5); ?>
    <div class="mp-hero spotlight<?= $live ? ' live' : '' ?>">
      <div class="mp-hero-top"><span class="mp-rel" data-mp-rel<?= Upcoming::clock($next) ?>><?= e(Upcoming::rel($next)) ?></span><span class="mp-tag"><?= !empty($next['google']) ? 'From your Google Calendar' : ($mineOrg ? 'You are the organiser' : 'You are invited'.($next['owner_name'] ? ' by '.e($next['owner_name']) : '')) ?></span></div>
      <h4 class="mp-hero-t"><a<?= $href($next) ?>><?= e($next['title']) ?></a></h4>
      <p class="mp-hero-m"><span><?= icon('clock', 'sm') ?> <?= e($day($next['occurred_at'])) ?>, <?= e($time($next)) ?></span><?php if (empty($next['google'])): ?><span><?= icon($next['client_id'] ? 'briefcase' : 'users', 'sm') ?> <?= e(Schedule::where($next)) ?></span><?php elseif ($next['owner_name'] !== ''): ?><span><?= icon('user', 'sm') ?> <?= e($next['owner_name']) ?></span><?php endif ?></p>
      <?php if ($team): ?><div class="mp-faces"><?php foreach ($team as $p): ?><span title="<?= e($p['name']) ?>"><?= avatar($p['name'], $p['avatar'], 'sm') ?></span><?php endforeach ?><?php if (count($people) > 5): ?><small>+<?= count($people) - 5 ?></small><?php endif ?></div><?php endif ?>
      <div class="mp-hero-a"><?= Upcoming::join($next, 'btn primary') ?><?php if (!empty($next['invited']) && !$mineOrg): ?><?= Upcoming::answer((int) $next['id'], $next['my_response']) ?><?php elseif (empty($next['join_url'])): ?><a class="btn ghost"<?= $href($next) ?>>Open meeting</a><?php endif ?></div>
    </div>
  <?php endif ?>
  <?php if ($rows): ?>
    <ul class="mp-list"><?php foreach ($rows as $r): ?>
      <li><span class="mp-when"><b><?= e($day($r['occurred_at'])) ?></b><small><?= e(ftime($r['occurred_at'])) ?></small></span><span class="grow"><a class="mp-t"<?= $href($r) ?>><?= e($r['title']) ?></a><small class="muted"><?php if (!empty($r['google'])): ?>Google Calendar<?php elseif ((int) $r['user_id'] === $uid): ?>You organise<?php elseif ($r['my_response']): ?><?= ['yes' => 'Going', 'maybe' => 'Maybe', 'no' => "Can't join"][$r['my_response']] ?? '' ?><?php else: ?>Invited<?= $r['owner_name'] ? ' by '.e($r['owner_name']) : '' ?><?php endif ?></small></span><?= Upcoming::join($r, 'btn sm soft') ?></li>
    <?php endforeach ?></ul>
  <?php endif ?>
  </div>
</section>
<?php endif ?>
