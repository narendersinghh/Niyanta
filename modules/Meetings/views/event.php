<?php
use Modules\Meetings\Services\{Google, GoogleCalendar, Schedule, Ui, Upcoming};
$id = (int) $a['id'];
$cancelled = $a['meeting_status'] === 'cancelled';
$future = strtotime($a['occurred_at']) > time(); $over = Upcoming::ends($a) <= time(); $now = !$future && !$over;
$join = $cancelled || !($part || $canEdit) ? '' : Upcoming::join($a, 'btn primary');
$count = array_count_values(array_filter(array_column($people, 'response')));
$dur = $a['ends_at'] && $a['ends_at'] > $a['occurred_at'] ? (int) round((strtotime($a['ends_at']) - strtotime($a['occurred_at'])) / 60) : null;
$state = $cancelled ? '<span class="pill pill-red">Cancelled</span>' : ($a['transcript_id'] ? '<span class="pill pill-mint">Notes added</span>' : ($future ? '<span class="pill pill-sky">Upcoming</span>' : ($now ? '<span class="pill pill-mint">Now</span>' : '<span class="pill pill-lemon">Waiting for notes</span>')));
$head = $join;
if ($canEdit) { $head .= '<button type="button" class="btn ghost" data-modal="mt-edit">'.icon('edit', 'sm').' '.'Edit'.'</button><button type="button" class="btn ghost" data-modal="mt-cancel">'.icon($cancelled ? 'refresh' : 'x', 'sm').' '.($cancelled ? 'Restore' : 'Cancel meeting').'</button>'; if (!$a['transcript_id']) { $head .= '<form method="post" action="'.e(url('/meetings/event/'.$id.'/delete')).'" data-confirm="'.($future && !$cancelled ? 'Delete this meeting? Everyone invited is told that it is cancelled.' : 'Delete this meeting? This cannot be undone.').'">'.csrf_field().'<button class="btn icon ghost" title="Delete meeting" aria-label="Delete meeting">'.icon('trash', 'sm').'</button></form>'; } }
if ($seeNotes) { $head .= '<a class="btn '.($join ? 'ghost' : 'primary').'" href="'.e(url('/meetings/'.(int) $a['transcript_id'])).'">'.icon('file-text', 'sm').' Notes &amp; summary</a>'; }
elseif ($canEdit && !$cancelled && !$a['transcript_id'] && !$future) { $head .= '<a class="btn '.($join ? 'ghost' : 'primary').'" href="#notes">'.icon('file-text', 'sm').' Add notes / transcript</a>'; }
?>
<?= Upcoming::assets() ?>
<div class="mt">
<?= partial('partials/page_head', ['title' => $a['title'], 'subtitle' => Schedule::when($a).' · '.Schedule::where($a), 'crumbs' => [can('meetings.use') ? ['Meetings', '/meetings?tab=upcoming'] : ['My meetings', '/meetings/my'], [str_limit($a['title'], 40), null]], 'actions' => $head]) ?>
<div class="grid g-main">
  <div class="stack">
    <?php if ($me && !$isOrg && !$cancelled && !$over): ?>
    <section class="card mp-invite"><span class="mp-ic"><?= icon('mail', 'sm') ?></span><div class="grow"><b><?= $a['owner_name'] ? e($a['owner_name']).' invited you' : 'You are invited' ?></b><div class="xs muted"><?= $me['response'] ? 'You can change your answer until the meeting ends.' : 'Will you join? '.e($a['owner_name'] ?: 'The organiser').' sees your answer.' ?></div></div><?= Upcoming::answer($id, $me['response'], false) ?></section>
    <?php endif ?>
    <section class="card">
      <div class="card-head"><div class="flex"><span class="mt-ic"><?= icon('calendar', 'sm') ?></span><h3>Meeting</h3></div><?= $state ?></div>
      <dl class="kv mt-kv">
        <dt>When</dt><dd><?= e(fdatetime($a['occurred_at'])) ?><?= $dur ? ' · '.str_replace(' ', '&nbsp;', e(Schedule::DURATIONS[$dur] ?? $dur.' min')) : '' ?></dd>
        <?php if ($a['client_id']): ?><dt>Client</dt><dd><?= $seeClient ? '<a href="'.e(url('/clients/'.(int) $a['client_id'])).'">'.e($a['client_name']).'</a>' : e($a['client_name']) ?></dd><?php endif ?>
        <?php if ($a['project_id']): ?><dt>Project</dt><dd><?= $seeProject ? '<a href="'.e(url('/projects/'.(int) $a['project_id'].'?tab=log')).'">'.e($a['project_name']).'</a>' : e($a['project_name']) ?></dd><?php endif ?>
        <?php if (!$a['client_id'] && !$a['project_id']): ?><dt>Type</dt><dd>Internal meeting <span class="muted">(not in any client or project log)</span></dd><?php endif ?>
        <dt>Organiser</dt><dd><?= e($a['owner_name'] ?: 'Unknown') ?></dd>
        <?php if ($a['join_url'] && ($part || $canEdit) && !$cancelled): ?><dt>Link</dt><dd class="mp-url"><a href="<?= e($a['join_url']) ?>" target="_blank" rel="noopener noreferrer"><?= e(GoogleCalendar::service($a['join_url'])) ?></a> <button type="button" class="btn icon sm ghost" data-copy="<?= e($a['join_url']) ?>" title="Copy link" aria-label="Copy meeting link"><?= icon('copy', 'sm') ?></button></dd><?php endif ?>
        <?php if ($a['follow_up_at']): ?><dt>Follow-up</dt><dd><?= e(fdatetime($a['follow_up_at'])) ?><?= $a['follow_up_done'] ? ' · done' : '' ?></dd><?php endif ?>
      </dl>
      <?php if ($a['body'] && $a['body'] !== \Modules\Meetings\Services\MeetingService::PENDING): ?><h4 class="mt-sub">Agenda / notes</h4><p class="small mt-body"><?= nl2br(e($a['body'])) ?></p><?php endif ?>
      <?php if ($a['client_id'] ? $seeClient : $seeProject): ?><p class="xs muted mb0"><?= icon('activity', 'sm') ?> Saved in the <a href="<?= e(url($logUrl)) ?>"><?= $a['client_id'] ? 'client' : 'project' ?> log</a>.</p><?php endif ?>
    </section>
    <?php if (!$a['transcript_id'] && $canEdit && !$cancelled): ?>
    <section class="card" id="notes">
      <div class="card-head"><div><h3>Add notes / transcript</h3><p class="xs muted mb0"><?= $future ? 'After the meeting, add' : 'Add' ?> the transcript or your notes<?= $ai ? '. Goraiya summarises them into this log and lists the action items' : '' ?>.</p></div></div>
      <form method="post" action="<?= e(url('/meetings/event/'.$id.'/notes')) ?>" enctype="multipart/form-data" class="form"><?= csrf_field() ?>
        <?= Ui::attachSection(['client_id' => $a['client_id'], 'project_id' => $a['project_id'], 'project_name' => $a['project_name'], 'standalone' => true, 'bare' => true]) ?><?= error_for('mt_text') ?><?= error_for('mt_file') ?>
        <div class="form-actions"><button class="btn primary"><?= icon('check', 'sm') ?> Save notes</button></div>
      </form>
    </section>
    <?php endif ?>
  </div>
  <div class="stack">
    <section class="card">
      <div class="card-head"><h3>Attendees</h3><span class="crm-count"><?= count($people) ?></span></div>
      <?php if (!$people): ?><p class="small muted mb0">No attendees added.<?= $canEdit ? ' Edit the meeting to invite team members and client contacts.' : '' ?></p><?php else: ?>
      <?php if ($count && !$cancelled): ?><p class="xs muted mp-sum"><?= e(implode(' · ', array_filter([($count['yes'] ?? 0) ? $count['yes'].' going' : '', ($count['maybe'] ?? 0) ? $count['maybe'].' maybe' : '', ($count['no'] ?? 0) ? $count['no']." can't join" : '']))) ?></p><?php endif ?>
      <div class="list"><?php foreach ($people as $p): ?><div class="list-item"><?= avatar($p['name'], $p['avatar']) ?><div class="grow"><b class="small"><?= e($p['name']) ?></b><div class="meta"><?= $p['kind'] === 'user' ? ((int) $p['id'] === (int) $a['user_id'] ? 'Organiser' : 'Team') : 'Client contact' ?><?= $p['email'] ? '<br>'.e($p['email']) : '' ?></div></div><?= $cancelled || ($p['kind'] === 'user' && (int) $p['id'] === (int) $a['user_id']) || (!$p['response'] && ($over || $p['kind'] === 'contact')) ? '' : Upcoming::answerPill($p['response']) ?></div><?php endforeach ?></div>
      <?php endif ?>
    </section>
    <?php $gst = $a['google_state']; $again = '<form method="post" action="'.e(url('/meetings/event/'.$id.'/google')).'">'.csrf_field().'<button class="btn sm soft">'.icon('refresh', 'sm').' '; ?>
    <?php if (($isOrg || $canEdit) && !$over && ($gst || ($isOrg && $gReady && !$cancelled && (($google['state'] ?? '') === 'ok' || Google::personal())))): ?>
    <section class="card mp-gcard"><h4>Google Calendar</h4>
      <?php if ($gst === 'error'): ?><div class="mp-gbar bad"><span class="mp-ic"><?= icon('alert', 'sm') ?></span><div class="grow"><b class="small">Not in Google Calendar yet</b><div class="xs muted"><?= e($a['google_error']) ?><?= $a['google_next_at'] ? ' It is tried again automatically.' : '' ?></div></div></div><div class="mp-gbar-a"><?= $isOrg && $gReady && Google::personal() && ($google['state'] ?? '') !== 'ok' ? '<a class="btn sm primary" href="'.e(url('/meetings/google/connect?to='.rawurlencode('/meetings/event/'.$id))).'">'.icon('calendar', 'sm').' Connect again</a>' : '' ?><?php if ($canEdit): ?><?= $again ?> Try again</button></form><?php endif ?></div>
      <?php elseif ($gst): ?><div class="mp-gbar on"><span class="mp-ic"><?= icon($gst === 'ok' ? 'check' : 'clock', 'sm') ?></span><div class="grow"><b class="small"><?= $gst === 'ok' ? ($isOrg ? 'In your calendar' : 'In the organiser\'s calendar') : ($gst === 'wait' ? 'Meet link on its way' : 'Being sent to Google') ?></b><div class="xs muted"><?= $a['google_guests'] ? 'Google invitations sent to '.count(explode(',', $a['google_guests'])).' '.(count(explode(',', $a['google_guests'])) === 1 ? 'person' : 'people').'.' : 'No Google invitations sent.' ?></div></div></div><?php if ($isOrg && $a['google_link']): ?><div class="mp-gbar-a"><a class="btn sm ghost" href="<?= e($a['google_link']) ?>" target="_blank" rel="noopener noreferrer"><?= icon('external', 'sm') ?> Open in Google</a></div><?php endif ?>
      <?php elseif (($google['state'] ?? '') === 'ok'): ?><p class="small muted">Add it to your calendar<?= $a['join_url'] ? '' : ' and get a Google Meet link' ?>.</p><div class="mp-gbar-a"><form method="post" action="<?= e(url('/meetings/event/'.$id.'/google')) ?>"><?= csrf_field() ?><button class="btn sm soft"><?= icon('calendar', 'sm') ?> Add to my Google Calendar</button></form></div>
      <?php else: ?><p class="small muted"><?= $google ? 'Your connection has ended.' : 'Connect your calendar to add this meeting and get a Meet link.' ?></p><div class="mp-gbar-a"><a class="btn sm soft" href="<?= e(url('/meetings/google/connect?to='.rawurlencode('/meetings/event/'.$id))) ?>"><?= icon('calendar', 'sm') ?> <?= $google ? 'Reconnect' : 'Connect Google Calendar' ?></a></div><?php endif ?>
    </section>
    <?php endif ?>
  </div>
</div>
<?php if ($canEdit): ?>
<?= partial('meetings::partials/new_meeting', ['ctx' => ['return' => 'event'], 'form' => $form, 'm' => $a, 'people' => $people]) ?>
<dialog class="modal" id="mt-cancel" aria-labelledby="mt-cancel-t">
  <div class="modal-head"><h3 id="mt-cancel-t"><?= $cancelled ? 'Restore meeting' : 'Cancel meeting' ?></h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
  <form class="modal-body form" method="post" action="<?= e(url('/meetings/event/'.$id.'/cancel')) ?>"><?= csrf_field() ?><input type="hidden" name="do" value="<?= $cancelled ? 'restore' : 'cancel' ?>">
    <p class="small muted mb0"><?= $cancelled ? 'The meeting is planned again and attendees are told.' : 'The meeting stays here marked as cancelled. Team attendees are told'.($a['google_event_id'] ? ' and it is removed from Google Calendar' : '').'.' ?></p>
    <div class="field"><label for="mt-cancel-note">Note to attendees</label><input id="mt-cancel-note" type="text" name="note" maxlength="500" placeholder="Optional, e.g. Client asked to move it to next week"></div>
    <div class="form-actions"><button type="button" class="btn ghost" data-close>Back</button><button class="btn <?= $cancelled ? 'primary' : 'danger' ?>"><?= icon($cancelled ? 'refresh' : 'x', 'sm') ?> <?= $cancelled ? 'Restore meeting' : 'Cancel meeting' ?></button></div>
  </form>
</dialog>
<?php endif ?>
</div>
