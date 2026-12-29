<?php
use Modules\Meetings\Services\{Filter, Inbox, MeetingAccess, MeetingService, Recap, Schedule, Ui};
$tabs = ['upcoming' => ['Upcoming', 'calendar', $counts['upcoming']], 'all' => ['Meetings', 'message', $counts['sort'] + $counts['review']], 'connections' => ['Connections', 'link', null]];
$keep = $f->query(); $to = static fn (string $t, array $q = []) => url('/meetings?'.http_build_query(['tab' => $t] + $q + $keep));
$canLog = can('crm.clients.manage');
$me = Core\Auth::user();
$delete = static fn (array $r, string $c) => '<form method="post" action="'.e(url('/meetings/'.(int) $r['id'].'/delete')).'" data-confirm="'.e('Delete "'.str_limit($r['title'], 60).'"? Its notes, transcript and summary are deleted for everyone.'.($r['activity_id'] ? ' The entry in the log stays.' : '')).'">'.csrf_field().'<button class="'.$c.'" title="Delete meeting" aria-label="'.e('Delete '.$r['title']).'">'.icon('trash', 'sm').'</button></form>';
$when = static fn (array $r) => $r['meeting_at'] ? fdatetime($r['meeting_at']) : 'Added '.ago($r['created_at']);
$short = static fn (array $r) => $r['meeting_at'] && substr((string) $r['meeting_at'], 0, 4) === date('Y') ? fdate($r['meeting_at'], 'd M').', '.ftime($r['meeting_at']) : $when($r);
$src = static fn (array $r) => Recap::label($r['tool'], $r['source']);
$actions = ($canPlan ? '<button type="button" class="btn ghost" data-modal="mt-upload">'.icon('upload', 'sm').' Upload transcript</button>'.Ui::newButton() : '<button type="button" class="btn primary" data-modal="mt-upload">'.icon('upload', 'sm').' Upload transcript</button>').\Modules\Admin\Services\SettingsSchema::settingsLink('meetings');
$connectBtn = static fn (string $class, string $label = 'Connect note taker') => '<button type="button" class="'.$class.'" data-modal="mt-connect">'.icon('link', 'sm').' '.$label.'</button>';
if (!$conns && $tab !== 'connections') { $actions = $connectBtn('btn ghost').$actions; }
?>
<div class="mt">
<?= partial('partials/page_head', ['title' => 'Meetings', 'subtitle' => 'Transcripts and notes from any meeting platform become client logs, summarised by Goraiya. Niyanta never records audio.', 'actions' => $actions]) ?>
<div class="grid g4 mb">
  <a class="tile bg-sky" href="<?= e($to('upcoming')) ?>"><span class="tile-ic"><?= icon('calendar') ?></span><div><div class="num"><?= (int) $counts['upcoming'] ?></div><div class="lbl">Upcoming meetings</div></div></a>
  <a class="tile bg-lemon" href="<?= e($to('all').'#to-sort') ?>"><span class="tile-ic"><?= icon('flag') ?></span><div><div class="num"><?= (int) $counts['sort'] ?></div><div class="lbl">Notes to sort</div></div></a>
  <a class="tile bg-lav" href="<?= e($to('all', ['state' => 'new'])) ?>"><span class="tile-ic"><?= icon('goraiya') ?></span><div><div class="num"><?= (int) $counts['review'] ?></div><div class="lbl">Summaries to review</div></div></a>
  <a class="tile bg-mint" href="<?= e($to('all')) ?>"><span class="tile-ic"><?= icon('message') ?></span><div><div class="num"><?= (int) $counts['total'] ?></div><div class="lbl">Meetings with notes</div></div></a>
</div>
<?php if (!$ai): ?><div class="alert info"><?= icon('info') ?><div>AI summaries are off or no AI model is set up, so transcripts are stored and attached to logs without a summary.<?= \Core\Auth::isSuperAdmin() ? ' <a href="'.e(url('/ai/settings')).'">Set up the AI assistant</a>.' : '' ?></div></div><?php endif ?>
<nav class="tabs mb" aria-label="Meetings sections"><?php foreach ($tabs as $k => [$l, $ic, $n]): ?><a href="<?= e($to($k)) ?>" class="<?= $tab === $k ? 'active' : '' ?>"<?= $tab === $k ? ' aria-current="page"' : '' ?>><?= icon($ic, 'sm') ?> <?= e($l) ?><?php if ($n): ?> <span class="pill pill-lemon"><?= (int) $n ?></span><?php endif ?></a><?php endforeach ?></nav>

<?php if ($tab !== 'connections') { echo partial('meetings::partials/filters', ['f' => $f, 'options' => $options, 'action' => '/meetings', 'hidden' => ['tab' => $tab] + ($tab === 'all' && $f->state ? ['state' => $f->state] : []), 'sources' => $tab === 'all']); } ?>
<?php if ($tab === 'upcoming'): ?>
<div class="grid mt-cols up<?= max(count($upcoming), count($needsNotes)) > 3 ? ' long' : '' ?>">
  <section class="card">
    <div class="card-head"><div><h3>Upcoming meetings</h3><p class="xs muted mb0">Planned meetings of your clients, projects and team, and the ones you are invited to.</p></div><?= $canPlan ? Ui::newButton([], 'btn sm soft') : '' ?></div>
    <?= partial('meetings::partials/upcoming', ['rows' => $upcoming, 'plan' => $canPlan, 'compact' => false, 'merged' => !$f->google(), 'filtered' => $f->active()]) ?>
  </section>
  <section class="card">
    <div class="card-head"><div><h3>Waiting for notes</h3><p class="xs muted mb0">Held in the last 30 days without a transcript or notes.</p></div><span class="crm-count"><?= count($needsNotes) ?></span></div>
    <?php if (!$needsNotes): ?><div class="mt-none"><?= icon('check-circle') ?><b><?= $keep ? 'Nothing here' : 'All caught up' ?></b><p class="small muted mb0"><?= $keep ? 'No meeting that fits these filters is waiting for notes.' : 'Every recent meeting has its notes.' ?></p></div><?php else: ?>
    <div class="list"><?php foreach ($needsNotes as $r): ?><div class="list-item"><span class="mt-ic"><?= icon('file-text', 'sm') ?></span><div class="grow"><a class="b small" href="<?= e(url('/meetings/event/'.(int) $r['id'])) ?>"><?= e($r['title']) ?></a><div class="meta"><?= e(fdate($r['occurred_at'], 'D d M')) ?>, <?= e(ftime($r['occurred_at'])) ?> · <?= e(Schedule::where($r)) ?></div></div><a class="btn sm soft" href="<?= e(url('/meetings/event/'.(int) $r['id'].'#notes')) ?>"><?= icon('plus', 'sm') ?> Add notes</a></div><?php endforeach ?></div>
    <?php endif ?>
  </section>
</div>

<?php elseif ($tab === 'all'): $n = ['' => $counts['total'], 'new' => $counts['review'], 'done' => $counts['done'], 'dismissed' => $counts['dismissed']]; ?>
<div class="<?= $toSort ? 'grid mt-cols'.(max(count($p['items']), count($toSort)) > 3 ? ' long' : '') : 'mt-one' ?>">
  <section class="card" id="review">
    <div class="card-head mt-head"><h3>Meetings</h3><nav class="mt-seg" aria-label="Reviewed or not"><?php foreach (Filter::STATES as $k => $l): if ($k !== 'dismissed' || $n[$k] || $f->state === $k): ?><a href="<?= e($to('all', array_filter(['state' => $k, 'source' => $f->source]))) ?>"<?= $f->state === $k ? ' class="on" aria-current="true"' : '' ?>><?= e($l) ?> <b><?= (int) $n[$k] ?></b></a><?php endif; endforeach ?></nav></div>
    <?php if (!$p['items']): ?><?= $f->active() ? empty_state('No meetings found', 'No meeting fits these filters.', 'calendar-person') : ($f->state === 'new' ? empty_state('Nothing to review', 'New summaries by Goraiya appear here as soon as they are ready.', 'mail-envelope') : empty_state('No meetings yet', 'Upload a transcript, forward a recap to the notes address or connect your note taker.', 'calendar-person', '<button type="button" class="btn primary" data-modal="mt-upload">'.icon('upload', 'sm').' Upload transcript</button>')) ?><?php else: ?>
    <div class="mt-grid"><?php foreach ($p['items'] as $r): $s = json_decode((string) $r['summary'], true) ?: []; $acts = count($s['action_items'] ?? []); $made = count(json_decode((string) $r['actions'], true) ?: []); $bad = $r['summary_status'] === 'failed'; $off = $r['status'] === 'dismissed'; $new = !$off && !$r['reviewed_at'] && in_array($r['summary_status'], ['done', 'failed'], true); $with = Filter::with($who[(int) $r['id']]); $where = $r['project_name'] && $r['client_name'] && mb_stripos($r['project_name'], $r['client_name']) !== false ? $r['project_name'] : implode(' › ', array_filter([$r['client_name'], $r['project_name']])); ?>
      <div class="mt-rev-w"><a class="mt-rev<?= $new ? ' new' : '' ?><?= ($del = MeetingAccess::canDelete($me, $r)) ? ' del' : '' ?>" href="<?= e(url('/meetings/'.$r['id'])) ?>"><span class="mt-ic<?= $bad ? ' bad' : '' ?>"><?= icon($bad ? 'alert' : ($new ? 'goraiya' : 'message'), 'sm') ?></span>
        <span class="grow"><b><?= e($r['title']) ?></b><?php if ($where !== ''): ?><span class="xs muted"><?= e($where) ?></span><?php endif ?><span class="xs muted"><?= e(implode(' · ', array_filter([$short($r), $r['duration_min'] ? (int) $r['duration_min'].' min' : '', $src($r)]))) ?></span><?php if ($with): ?><span class="xs muted mt-who"><?= icon('users', 'sm') ?><?= e($with) ?></span><?php endif ?>
          <?php $tags = ($new ? '<span class="pill pill-lav">Not reviewed yet</span>' : '').($off ? '<span class="pill pill-gray">Dismissed'.($r['dismissed_at'] ? ' · deleted on '.e(fdate(date('Y-m-d', strtotime($r['dismissed_at'].' +'.MeetingService::DISMISSED_DAYS.' days')), 'd M')) : '').'</span>' : '').($bad || in_array($r['summary_status'], ['new', 'summarising'], true) ? Ui::summaryBadge($r['summary_status']) : '').($acts && !$bad && !$off ? '<span class="pill pill-gray">'.icon('check-square', 'sm').' '.plural($acts, 'action').'</span>' : '').($made ? '<span class="pill pill-mint">'.$made.' created</span>' : ''); if ($tags): ?><span class="mt-rev-tags"><?= $tags ?></span><?php endif ?></span></a><?php if ($del): ?><?= $delete($r, 'btn icon sm ghost mt-del') ?><?php endif ?></div><?php endforeach ?></div><?= pager($p) ?>
    <?php endif ?>
  </section>
  <?php if ($toSort): ?><section class="card mt-sort" id="to-sort">
    <div class="card-head"><div><h3>To sort</h3><p class="xs muted mb0">Notes without a certain client or project.</p></div><span class="crm-count"><?= (int) $counts['sort'] ?></span></div>
    <div class="mt-list">
      <?php foreach ($toSort as $i => $r): $why = json_decode((string) $r['reasons'], true) ?: []; $plans = $planned[(int) $r['id']] ?? []; $sugg = implode(' › ', array_filter([$r['client_name'], $r['project_name']])); $act = url('/meetings/'.$r['id'].'/assign'); ?>
      <article class="mt-item">
        <div><a class="b" href="<?= e(url('/meetings/'.$r['id'])) ?>"><?= e($r['title']) ?></a><div class="xs muted"><?= e(implode(' · ', array_filter([$when($r), $src($r), $r['duration_min'] ? (int) $r['duration_min'].' min' : '', Filter::with($who[(int) $r['id']])]))) ?></div></div>
        <?php if ($sugg || $why): ?><div class="mt-suggest"><?= icon('target', 'sm') ?><div class="grow"><?= $sugg ? '<b>'.e($sugg).'</b> ' : '' ?><?= Ui::confidence($r['confidence']) ?><?= $why ? '<div class="xs muted">'.e(implode('; ', $why)).'</div>' : '' ?></div></div><?php endif ?>
        <?php if ($canLog): ?>
        <?php if ($plans || $sugg): ?><div class="mt-quick" role="group" aria-label="Quick assign">
          <?php foreach ($plans as $pl): ?><form method="post" action="<?= e($act) ?>"><?= csrf_field() ?><input type="hidden" name="return" value="list"><input type="hidden" name="activity_id" value="<?= (int) $pl['id'] ?>"><button class="btn sm primary" title="Attach to the planned meeting <?= e($pl['title']) ?>"><?= icon('calendar', 'sm') ?><span class="truncate"><?= e($pl['title']) ?> · <?= e(fdate($pl['occurred_at'], 'd M')) ?> <?= e(ftime($pl['occurred_at'])) ?></span></button></form><?php endforeach ?>
          <?php if ($sugg): ?><form method="post" action="<?= e($act) ?>"><?= csrf_field() ?><input type="hidden" name="return" value="list"><input type="hidden" name="client_id" value="<?= (int) $r['client_id'] ?: '' ?>"><input type="hidden" name="project_id" value="<?= (int) $r['project_id'] ?: '' ?>"><button class="btn sm <?= $plans ? 'soft' : 'primary' ?>" title="Log on <?= e($sugg) ?>"><?= icon('check', 'sm') ?><span class="truncate">Log on <?= e($r['project_name'] ?: $r['client_name']) ?></span></button></form><?php endif ?>
        </div><?php endif ?>
        <details class="mt-other"<?= $plans || $sugg || $i ? '' : ' open' ?>><summary><?= icon('chevron-right', 'sm') ?> <?= $plans || $sugg ? 'Somewhere else' : 'Pick client and project' ?></summary>
          <form method="post" action="<?= e($act) ?>" class="mt-assign form" data-mt-assign><?= csrf_field() ?><input type="hidden" name="return" value="list">
            <?= partial('meetings::partials/assign', ['clientOptions' => $clientOptions, 'projectRows' => $projectRows, 'selClient' => $r['client_id'], 'selProject' => $r['project_id'], 'prefix' => 'mt'.$r['id']]) ?>
            <button class="btn sm soft"><?= icon('check', 'sm') ?> Save log</button>
          </form></details>
        <?php endif ?>
        <div class="mt-item-f"><a class="btn sm ghost" href="<?= e(url('/meetings/'.$r['id'])) ?>"><?= icon('eye', 'sm') ?> Open</a><?php if ($canLog): ?><form method="post" action="<?= e(url('/meetings/'.$r['id'].'/dismiss')) ?>"><?= csrf_field() ?><button class="btn sm ghost" title="Not a client meeting"><?= icon('x', 'sm') ?> Dismiss</button></form><?php endif ?><?= MeetingAccess::canDelete($me, $r) ? $delete($r, 'btn icon sm ghost') : '' ?></div>
      </article>
      <?php endforeach ?>
    </div>
  </section><?php endif ?>
</div>

<?php else: ?>
<div class="grid g2 masonry">
  <?= $google ?>
  <section class="card" id="note-takers">
    <div class="card-head"><div class="flex"><span class="mt-ic<?= $conns ? ' ok' : '' ?>"><?= icon('link', 'sm') ?></span><h3>Note takers</h3></div><?= $conns ? $connectBtn('btn sm soft', 'Connect another') : '' ?></div>
    <?php if ($conns): ?><?= partial('meetings::partials/notetaker_list', ['conns' => $conns, 'providers' => $providers]) ?>
    <?php else: ?><p class="small muted">Connect <?= e(implode(', ', array_slice($names = array_column($providers, 'label'), 0, -1)).' or '.end($names)) ?> with your API key. Your meetings then arrive by themselves, matched to clients and projects.</p><?= $connectBtn('btn primary') ?><?php endif ?>
    <?php if ($team): ?><p class="xs muted mt mb0"><?= icon('users', 'sm') ?> In the team: <?php foreach (array_values(array_intersect_key($providers, $team)) as $i => $m): $x = $team[$m['key']]; ?><?= $i ? ', ' : '' ?><?= e($m['label']) ?> <?= (int) $x['people'] ?> <?= (int) $x['people'] === 1 ? 'person' : 'people' ?><?= (int) $x['failing'] ? ' ('.(int) $x['failing'].' failing)' : '' ?><?php endforeach ?></p><?php endif ?>
  </section>
  <section class="card">
    <div class="card-head"><div class="flex"><span class="mt-ic"><?= icon('mail', 'sm') ?></span><h3>Notes inbox</h3></div><?= $inboxOn ? '<span class="pill pill-mint">On</span>' : '<span class="pill pill-gray">Not set up</span>' ?></div>
    <?php if ($inbox): ?>
      <p class="small muted">Invite Niyanta: add the address as a guest in the meeting invite, or forward / auto-share notes and recaps to it. Use a project or client address to log straight onto it.</p>
      <div class="mt-addr"><code class="mono grow"><?= e($inbox) ?></code><button type="button" class="btn icon sm ghost" data-copy="<?= e($inbox) ?>" title="Copy address" aria-label="Copy address"><?= icon('copy', 'sm') ?></button></div>
      <p class="xs muted">Every project page shows its own address (like <code><?= e((string) Inbox::plusAddress('p', 12)) ?></code>) and every client page one like <code><?= e((string) Inbox::plusAddress('c', 5)) ?></code>.</p>
    <?php else: ?><p class="small muted">A Super Admin sets up the notes mailbox under Settings › Meeting notes. Until then, upload or paste transcripts.</p><?php endif ?>
    <?php if ($manager): ?>
      <?php if ($inboxState): ?><div class="alert <?= !empty($inboxState['ok']) ? 'ok' : 'warn' ?>"><?= icon(!empty($inboxState['ok']) ? 'check-circle' : 'alert') ?><div>Last check <?= e(ago($inboxState['at'] ?? null)) ?>: <?= e($inboxState['status'] ?? '') ?></div></div><?php endif ?>
      <div class="chips mb"><?php foreach (['accepted' => 'mint', 'duplicate' => 'sky', 'dropped' => 'red', 'ignored' => 'gray'] as $o => $c): ?><span class="pill pill-<?= $c ?>"><?= (int) ($stats[$o] ?? 0) ?> <?= e($o) ?></span><?php endforeach ?><span class="xs muted">last 7 days</span></div>
      <?php if ($inboxOn): ?><form method="post" action="<?= e(url('/meetings/inbox/check')) ?>"><?= csrf_field() ?><button class="btn sm soft"><?= icon('refresh', 'sm') ?> Check now</button></form><?php endif ?>
      <?php if ($dropped): ?><details class="mt-drop-log mt"><summary class="small">Recently dropped senders (<?= count($dropped) ?>)</summary><ul class="xs"><?php foreach ($dropped as $d): ?><li><b><?= e($d['from_email'] ?: 'unknown') ?></b> · <?= e(str_limit((string) $d['subject'], 50)) ?> · <?= e($d['reason']) ?> · <?= e(ago($d['created_at'])) ?></li><?php endforeach ?></ul></details><?php endif ?>
    <?php endif ?>
  </section>
  <section class="card">
    <div class="card-head"><div class="flex"><span class="mt-ic"><?= icon('send', 'sm') ?></span><h3>Other meeting tools</h3></div></div>
    <ul class="mt-tools small">
      <li><b>Google Meet + Gemini notes:</b> turn on "Take notes for me"; Gemini e-mails the notes to the organiser. Forward them (or a filter rule) to the notes address, or upload the Doc as .docx.</li>
      <li><b>Zoom AI Companion:</b> share the meeting summary e-mail with the notes address, or upload the .vtt transcript.</li>
      <li><b>Microsoft Teams:</b> download the transcript (.vtt or .docx) and upload it, or forward the recap.</li>
      <li><b>Otter, Tactiq, Read.ai:</b> no public API to read meetings, so share or forward their recap e-mails to the notes address (their senders are allowed by default), or upload an export.</li>
      <li><b>Fireflies, Fathom, tl;dv:</b> connect your account with <b>Connect note taker</b>, or invite the notes address so their recap e-mails arrive too (duplicates are merged).</li>
    </ul>
  </section>
  <section class="card">
    <div class="card-head"><div class="flex"><span class="mt-ic"><?= icon('shield', 'sm') ?></span><h3>Privacy</h3></div></div>
    <p class="small mb0"><?= e(Ui::PRIVACY) ?> Only clients and projects you can see are suggested, and only people who can see a client see its meetings.</p>
  </section>
</div>
<?php endif ?>

<dialog class="modal" id="mt-upload" aria-labelledby="mt-upload-title">
  <form method="post" action="<?= e(url('/meetings/upload')) ?>" enctype="multipart/form-data" class="crm"><?= csrf_field() ?>
    <div class="modal-head"><h3 id="mt-upload-title">Upload transcript</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
    <div class="modal-body form">
      <?= Ui::attachSection(['standalone' => true]) ?>
      <div class="field"><label for="mt-u-title">Title</label><input id="mt-u-title" type="text" name="title" maxlength="190" placeholder="Detected from the notes"></div>
      <div class="form-grid">
        <div class="field full"><label for="mt-u-when">When</label><input id="mt-u-when" type="datetime-local" name="occurred_at"><div class="hint">Detected from the notes when possible.</div></div>
        <?php if ($canLog): ?><?= partial('meetings::partials/assign', ['clientOptions' => $clientOptions, 'projectRows' => $projectRows, 'prefix' => 'mt-u']) ?><?php endif ?>
      </div>
      <p class="xs muted"><?= $canLog ? 'With a client or project the meeting is logged right away; without one it waits in To sort.' : 'The meeting waits in To sort until someone who manages the client logs it.' ?></p>
      <div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary"><?= icon('check', 'sm') ?> Save meeting</button></div>
    </div>
  </form>
</dialog>
<?= partial('meetings::partials/notetakers', ['providers' => $providers]) ?>
<?= $newDialog ?>
</div>
