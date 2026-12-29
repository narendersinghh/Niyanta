<?php
/* The signed-in member's own Google Calendar connection. $c (Google::status) or null, $ready (company set up), $slim (one line bar), $page (card on Meetings > Connections), $own (false while a Super Admin is logged in as $member: nothing about the connection), $admin (Super Admin: link to the setup) */
use Modules\Meetings\Services\Upcoming;
if (!$own) { $c = null; $ready = $admin = false; }
$to = $page ? '/meetings?tab=connections' : ($slim ? '/meetings/my' : '/account');
$on = $c && $c['state'] === 'ok'; $lost = $c && !$on;
$btn = $ready ? '<a class="btn sm '.($on ? 'ghost' : 'primary').'" href="'.e(url('/meetings/google/connect?to='.rawurlencode($to))).'">'.icon($lost ? 'refresh' : 'calendar', 'sm').' '.($lost ? 'Reconnect' : 'Connect Google Calendar').'</a>' : ($admin ? '<a class="btn sm soft" href="'.e(url('/admin/settings/meetings#google-setup')).'">'.icon('settings', 'sm').' Set it up</a>' : '');
$off = $c ? '<form method="post" action="'.e(url('/meetings/google/disconnect')).'" data-confirm="Disconnect Google Calendar? Your calendar copy is deleted here. Meetings already in Google stay there.">'.csrf_field().'<button class="btn sm ghost">Disconnect</button></form>' : '';
$fresh = $on ? '<form method="post" action="'.e(url('/meetings/google/refresh')).'">'.csrf_field().'<button class="btn icon sm ghost" title="Refresh now" aria-label="Refresh calendar now">'.icon('refresh', 'sm').'</button></form>' : '';
$title = $on ? 'Google Calendar connected' : ($lost ? 'Google Calendar needs to be connected again' : (!$own ? 'Google Calendar is private' : ($ready || $admin ? 'Connect your Google Calendar' : 'Google Calendar is coming')));
$text = $on ? ($c['email'] ?: 'Your account').($c['last_error'] ? ' · '.$c['last_error'] : ($c['last_sync_at'] ? ' · updated '.ago($c['last_sync_at']) : ''))
  : ($lost ? 'Google ended the connection'.($c['email'] ? ' for '.$c['email'] : '').'. Your meetings in '.app_name().' are safe.'
  : ($ready ? (can('meetings.use') ? 'Meetings you schedule here get a Google Meet link and go to your calendar. ' : '').'Your own Google events show here next to your meetings, only to you.'
  : ($admin ? 'A one-time setup for the company. After that everyone can connect their own calendar.' : ($own ? 'Your company has not switched it on yet. Scheduling, invitations and Join links work without it.' : 'Only '.$member.' can connect it and see their own events.'))));
?>
<?= Upcoming::assets() ?>
<?php if ($slim): ?>
<div class="mp-gbar<?= $lost ? ' bad' : ($on ? ' on' : '') ?>"><span class="mp-ic"><?= icon($lost ? 'alert' : 'calendar', 'sm') ?></span><div class="grow"><b class="small"><?= e($title) ?></b><div class="xs muted"><?= e($text) ?></div></div><div class="mp-gbar-a"><?= $fresh ?><?= $on ? $off : $btn ?></div></div>
<?php else: ?>
<div class="card mp-gcard" id="google-calendar"><?php if ($page): ?><div class="card-head"><div class="flex"><span class="mt-ic<?= $on ? ' ok' : '' ?>"><?= icon('calendar', 'sm') ?></span><h3>Google Calendar</h3></div><?= $on ? '<span class="pill pill-mint">On</span>' : '' ?></div><?php else: ?><h4>Google Calendar</h4><?php endif ?>
  <div class="mp-gbar<?= $lost ? ' bad' : ($on ? ' on' : '') ?>"><span class="mp-ic"><?= icon($lost ? 'alert' : ($on ? 'check' : 'calendar'), 'sm') ?></span><div class="grow"><b class="small"><?= e($on ? 'Connected' : $title) ?></b><div class="xs muted"><?= e($text) ?></div></div></div>
  <div class="mp-gbar-a"><?= $on ? '' : $btn ?><?= $fresh ?><?= $off ?></div>
  <?php if ($ready): ?><p class="xs muted mb0"><?= icon('lock', 'sm') ?> Only calendar events are read, never your Gmail messages. Nobody else can see your events.</p><?php endif ?>
</div>
<?php endif ?>
