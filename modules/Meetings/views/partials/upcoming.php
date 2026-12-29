<?php
/* Upcoming meetings list. $rows (Schedule::upcoming), $plan (may create: shows the New meeting button), $compact (card on client / project pages), $where all (client › project) | project (client page) | none (project page).
   The full list also shows the member's Google Calendar bar and their own Google events ($merged: already in $rows). */
use Core\Auth;
use Modules\Meetings\Services\{Schedule, Upcoming};
$compact ??= false; $where ??= 'all'; $u = Auth::user(); $uid = (int) $u['id'];
if (!$compact && empty($merged)) { $rows = Upcoming::withGoogle($rows, $uid); }
$today = date('Y-m-d'); $tomorrow = date('Y-m-d', strtotime('+1 day'));
$day = static fn (string $at) => ($d = date('Y-m-d', strtotime($at))) === $today ? 'Today' : ($d === $tomorrow ? 'Tomorrow' : fdate($at, 'D d M'));
$list = static function () use ($rows, $day, $where, $uid, $compact): string {
  $h = '<div class="mt-up">';
  foreach ($rows as $r) {
    $g = !empty($r['google']); $live = Upcoming::live($r); $org = !$g && (int) $r['user_id'] === $uid; $inv = !$g && !$org && $r['invited'];
    $tag = $g ? '<span class="mp-from">'.icon('calendar', 'sm').' Your Google Calendar, only you see it</span>' : ($inv ? '<span class="mp-from inv">'.icon('mail', 'sm').' '.($r['my_response'] ? 'Invited' : 'You are invited').($r['owner_name'] ? ' by '.e($r['owner_name']) : '').'</span>' : ($org ? '<span class="mp-from">'.icon('user', 'sm').' You organise</span>' : ($r['owner_name'] ? '<span class="mp-from">'.icon('user', 'sm').' '.e($r['owner_name']).'</span>' : '')));
    $to = $g ? ($r['link'] ? ' href="'.e($r['link']).'" target="_blank" rel="noopener noreferrer"' : '') : ' href="'.e(url('/meetings/event/'.(int) $r['id'])).'"';
    $h .= '<div class="mt-up-item mp-row'.($live ? ' live' : '').'"><span class="mt-up-date"><b>'.e(date('d', strtotime($r['occurred_at']))).'</b><small>'.e(date('M', strtotime($r['occurred_at']))).'</small></span><span class="grow"><a class="small mp-t"'.$to.'>'.e($r['title']).'</a>'
      .'<span class="meta">'.e($day($r['occurred_at'])).' · '.e(ftime($r['occurred_at'])).($r['ends_at'] && $r['ends_at'] > $r['occurred_at'] ? ' - '.e(ftime($r['ends_at'])) : '').($g ? '' : ($where === 'all' ? ' · '.e(Schedule::where($r)) : ($where === 'project' && $r['project_name'] ? ' · '.e($r['project_name']) : ''))).'</span>'.$tag.'</span>'
      .(!$g && (int) $r['people'] ? '<span class="mt-up-n" title="Attendees">'.icon('users', 'sm').(int) $r['people'].'</span>' : '')
      .(strtotime($r['occurred_at']) <= time() ? '<span class="pill pill-mint">Now</span>' : ($live ? '<span class="pill pill-mint">Starting</span>' : ''))
      .($inv && !$compact ? Upcoming::answer((int) $r['id'], $r['my_response']) : ($inv && $r['my_response'] ? Upcoming::answerPill($r['my_response']) : '')).Upcoming::join($r).'</div>'; }
  return $h.'</div>'; };
?>
<?= Upcoming::assets() ?>
<?php if ($compact): ?>
<div class="card mt-up-card">
  <div class="card-head"><h3>Upcoming meetings</h3><?php if ($plan): ?><button type="button" class="btn sm soft" data-modal="mt-new" data-mt-new><?= icon('plus', 'sm') ?> New</button><?php endif ?></div>
  <?php if (!$rows): ?><div class="list-item"><span class="mt-ic"><?= icon('calendar', 'sm') ?></span><p class="small muted mb0">Nothing planned. Use New meeting to schedule one and invite the team.</p></div><?php else: ?><?= $list() ?><?php endif ?>
</div>
<?php else: ?>
<?php if (!can('meetings.use')): /* everyone else connects under Meetings > Connections */ ?><?= Upcoming::googleCard($u, true) ?><?php endif ?>
<?php if (!$rows): ?><?= !empty($filtered) ? empty_state('No upcoming meetings here', 'No planned meeting fits these filters.', 'calendar-person') : empty_state('No upcoming meetings', $plan ? 'Plan one with New meeting: invite the team, pick a client or project if it belongs to one, add the agenda.' : 'When someone invites you, the meeting shows here with a Join button.', 'calendar-person', $plan ? '<button type="button" class="btn primary" data-modal="mt-new" data-mt-new>'.icon('calendar', 'sm').' New meeting</button>' : '') ?><?php else: ?><?= $list() ?><?php endif ?>
<?php endif ?>
