<?php use Modules\Hr\Services\{LeaveChanges as LC, LeaveService as LS};
$ohId = (int) ($paidType['id'] ?? $optional['id'] ?? 0);
$defaultType = old('leave_type_id', $_GET['type'] ?? ($ohId ?: ''));
$statuses = ['' => 'All', 'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'];
$cur = $_GET['status'] ?? '';
$extra = '<div class="tile bg-lemon"><span class="tile-ic">'.icon('clock').'</span><div><div class="num">'.(int) ($stats['pending'] ?? 0).'</div><div class="lbl">Pending requests</div><div class="hr-tsub">'.($manager ? 'Approver: '.e($manager) : 'Reviewed by HR').'</div></div></div>'
  .'<div class="tile bg-mint"><span class="tile-ic">'.icon('plane').'</span><div><div class="num">'.e(LS::num($stats['taken'] ?? 0)).'</div><div class="lbl">Days off booked in '.(int) $year.'</div><div class="hr-tsub">'.($nextLeave ? 'Next: '.e(fdate($nextLeave['start_date'], 'd M')).' · '.e($nextLeave['type_name']) : 'No upcoming leave booked').'</div></div></div>';
?>
<?= partial('partials/page_head', ['title' => 'Leave', 'subtitle' => 'Plan time off, track your balance and follow approvals.', 'crumbs' => [['My HR'], ['Leave']], 'actions' => '<a class="btn ghost" href="'.e(url('/hr/leave/ledger')).'">'.icon('list', 'sm').' My ledger</a><button type="button" class="btn primary" data-modal="leave-req">'.icon('plus', 'sm').' Request leave</button>']) ?>
<?= partial('hr::leave/_tabs', ['tab' => $tab, 'pendingCount' => $pendingCount]) ?>
<?= partial('hr::leave/_balances', ['balances' => $balances, 'year' => $year, 'extra' => $extra]) ?>
<div class="grid g-side hr-top">
  <div class="card">
    <div class="card-head"><h3>My requests</h3><span class="small muted"><?= (int) $p['total'] ?> total</span></div>
    <div class="hr-toolbar"><div class="chips" role="tablist" aria-label="Filter by status"><?php foreach ($statuses as $k => $l): ?><a class="chip<?= $cur === $k ? ' on' : '' ?>" href="<?= e(url('/hr/leave').query_merge(['status' => $k, 'page' => 1])) ?>"><?= e($l) ?></a><?php endforeach ?></div></div>
    <?php if (!$p['items']): ?><?= empty_state($cur ? 'No '.$cur.' requests' : 'No leave requests yet', $cur ? 'Try another status filter.' : 'Plan a break, use optional days for festivals, personal errands or a sick day.', 'leave-beach', $cur ? '' : '<button type="button" class="btn primary" data-modal="leave-req">'.icon('plus', 'sm').' Request leave</button>') ?><?php else: ?>
    <ul class="lv-list lv-mine" aria-label="My leave requests">
      <?php foreach ($p['items'] as $r): $id = (int) $r['id']; $cxl = $r['status'] === 'approved' && $r['cancel_requested_at']; $ed = array_values(array_filter($history[$id] ?? [], static fn ($h) => $h['action'] === 'edit')); $le = $ed ? end($ed) : null; $detail = url(LC::url($id)); ?>
      <li class="lv-item">
        <div class="lv-what">
          <div class="lv-line"><span class="pill pill-<?= e($r['color']) ?>"><?= e($r['type_name']) ?></span> <a class="b" href="<?= e($detail) ?>"><?= e(LC::range($r['start_date'], $r['end_date'])) ?></a><?= $r['half_day'] ? ' <span class="pill pill-gray">Half day</span>' : '' ?> <span class="lv-days"><?= e(LS::num($r['days'])) ?> day<?= (float) $r['days'] == 1 ? '' : 's' ?></span></div>
          <?php if ($r['reason']): ?><p class="lv-reason"><?= icon('message', 'sm') ?> <span><?= e(str_limit($r['reason'], 120)) ?></span></p><?php endif ?>
          <?php if ($r['status'] === 'pending'): ?><p class="lv-decision"><?= icon('clock', 'sm') ?> Waiting for <?= e($manager ?? 'HR') ?> · applied <?= e(ago($r['created_at'])) ?></p>
          <?php elseif ($r['status'] === 'cancelled'): ?><p class="lv-decision lv-d-cancelled">Cancelled<?= $r['updated_at'] ? ' '.e(fdate($r['updated_at'], 'd M')) : '' ?></p>
          <?php else: ?><p class="lv-decision lv-d-<?= e($r['status']) ?>"><?= e(ucfirst($r['status'])) ?><?= $r['reviewer'] ? ' by '.e($r['reviewer']) : '' ?><?= $r['reviewed_at'] ? ' on '.e(fdate($r['reviewed_at'], 'd M')) : '' ?><?php if ($r['review_note']): ?>: <q><?= e(str_limit($r['review_note'], 160)) ?></q><?php endif ?></p><?php endif ?>
          <?php if ($cxl): ?><p class="lv-decision lv-d-cancelled"><?= icon('clock', 'sm') ?> Cancellation requested, waiting for <?= e($manager ?? 'HR') ?></p><?php endif ?>
          <?php if ($le): ?><div class="xs lv-edited"><?= icon('edit', 'sm') ?> Edited by <?= e($le['actor'] ?? 'HR') ?> on <?= e(fdate($le['created_at'], 'd M')) ?></div><?php endif ?>
        </div>
        <div class="lv-side">
          <div><?= badge($r['status']) ?><?= $cxl ? ' <span class="pill pill-peach">Cancel requested</span>' : '' ?></div>
          <div class="lv-acts">
            <?php if ($r['status'] === 'pending' || ($r['status'] === 'approved' && !(int) $r['needs_approval'] && $r['start_date'] > $today)): ?><form method="post" action="<?= e(url('/hr/leave/'.$id.'/cancel')) ?>" data-confirm="<?= $r['status'] === 'pending' ? 'Withdraw this leave request?' : ((int) $r['flex'] ? 'Cancel this leave?' : 'Cancel this leave? The days go back to your balance.') ?>"><?= csrf_field() ?><button class="btn sm ghost"><?= icon('x', 'sm') ?> <?= $r['status'] === 'pending' ? 'Withdraw' : 'Cancel' ?></button></form>
            <?php elseif ($r['status'] === 'approved' && $r['start_date'] > $today && !$cxl): ?><button type="button" class="btn sm ghost" data-modal="lv-askcxl" data-lv-act="<?= e(url('/hr/leave/'.$id.'/cancel-request')) ?>" data-lv="<?= e(LC::dialogData($r + ['name' => ''])) ?>"><?= icon('x', 'sm') ?> Request cancellation</button><?php endif ?>
            <a class="btn sm ghost" href="<?= e($detail) ?>"><?= icon('history', 'sm') ?> Details</a>
          </div>
        </div>
      </li>
      <?php endforeach ?>
    </ul>
    <?= pager($p) ?>
    <?php endif ?>
  </div>
  <div class="stack">
    <?php if ($paidType): ?>
    <div class="card">
      <div class="hr-side-head"><span class="hr-ic mint"><?= icon('umbrella') ?></span><div><h4 class="mb0">How <?= e($paidType['name']) ?> works</h4><div class="xs muted"><?= $paidType['allowance'] === 'monthly' ? 'Builds up every month' : 'Yearly allowance' ?></div></div></div>
      <p class="small mb0">Fixed holidays are off for everyone. You also get <b><?= e(LS::days($paidType['monthly_accrual'] ?: $paidType['annual_quota'])) ?> of <?= e($paidType['name']) ?></b> <?= $paidType['allowance'] === 'monthly' ? 'every month' : 'a year' ?> for any festival (Eid, Christmas, New Year...), personal work or a medical emergency.<?= LS::flexible() ? ' Your hours are flexible: you can ask for leave on any day, and the hours expected in a month stay the same. Hours made up on other days, Sundays included, cost no leave. After the month, hours still missing are taken from this balance, whether or not you asked for leave. If you work on a leave day, that leave is removed and your hours count.'.(LS::extraOn() ? ' Extra hours are added to it.' : '') : ($shortageOn ? ' If you work fewer hours than expected in a month, the shortage is taken from this balance first so your pay is not cut.' : '') ?></p>
      <div class="flex wrap mt"><a class="btn sm soft" href="<?= e(url('/hr/leave/ledger')) ?>"><?= icon('list', 'sm') ?> See my ledger</a></div>
    </div>
    <?php endif ?>
    <?php if ($optional): ?>
    <div class="card">
      <div class="hr-side-head"><span class="hr-ic sky"><?= icon('gift') ?></span><div><h4 class="mb0">How optional days work</h4><div class="xs muted">A pool for festival days</div></div></div>
      <p class="small mb0">On top of fixed holidays you get <b><?= e(LS::num($optional['annual_quota'] ?? 0)) ?> optional days</b> a year, use them for festivals, personal errands or medical emergencies.</p>
      <div class="flex wrap mt"><a class="btn sm soft" href="<?= e(url('/hr/holidays')) ?>"><?= icon('calendar', 'sm') ?> See festival days</a></div>
    </div>
    <?php endif ?>
    <div class="card">
      <div class="hr-side-head"><span class="hr-ic mint"><?= icon('clock') ?></span><div><h4 class="mb0">My work week</h4><div class="xs muted"><?= e(LS::num($schedule['hours_per_day'])) ?> h per day<?= $schedule['custom_hours'] || $schedule['custom_days'] ? ' · personal schedule' : ' · company default' ?></div></div></div>
      <div class="hr-days ro"><?php foreach (LS::DAY_NAMES as $n => $dn): $off = in_array($n, $schedule['off_days'], true); ?><span class="<?= $off ? 'on' : 'wk' ?>" title="<?= $off ? 'Weekly off' : 'Working day' ?>"><?= e($dn) ?></span><?php endforeach ?></div>
      <p class="xs muted mb0 mt"><?= LS::flexible() ? 'These days set the hours expected in a month. You can work them on any day.' : 'Weekly off days and fixed holidays are never deducted from your balance.' ?></p>
    </div>
    <?php if ($upcoming): ?>
    <div class="card">
      <div class="card-head"><h4>Upcoming holidays</h4><a class="xs muted" href="<?= e(url('/hr/holidays')) ?>">View all <?= icon('arrow-right', 'sm') ?></a></div>
      <div class="list"><?php foreach ($upcoming as $h): ?><div class="list-item"><span class="hr-date<?= $h['optional'] ? ' opt' : '' ?>"><b><?= date('d', strtotime($h['holiday_date'])) ?></b><small><?= date('M', strtotime($h['holiday_date'])) ?></small></span><div class="grow"><b class="small"><?= e($h['name']) ?></b><div class="meta"><?= date('l', strtotime($h['holiday_date'])) ?></div></div><?= $h['optional'] ? '<span class="pill pill-sky">Optional</span>' : '<span class="pill pill-peach">Fixed</span>' ?></div><?php endforeach ?></div>
    </div>
    <?php endif ?>
  </div>
</div>
<dialog class="modal" id="leave-req"<?= errors() ? ' data-open' : '' ?> aria-labelledby="leave-req-t">
  <div class="modal-head"><h3 id="leave-req-t">Request leave</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
  <form class="modal-body form" method="post" action="<?= e(url('/hr/leave')) ?>" data-leave-form data-preview="hr/leave/preview"><?= csrf_field() ?>
    <div class="hr-optbox"><?= icon('info') ?><p>Use <b><?= e($paidType['name'] ?? 'optional days') ?></b> for festivals, personal errands or medical emergencies. Your approver: <b><?= e($manager ?? 'HR team') ?></b>.</p></div>
    <div class="field"><label for="lr-type">Leave type *</label><select id="lr-type" name="leave_type_id" required><option value="">Choose…</option><?php foreach ($balances as $b): ?><option value="<?= (int) $b['id'] ?>"<?= selected($b['id'], $defaultType) ?>><?= e($b['name']) ?><?= (int) $b['paid'] ? ', '.($b['allocated_row'] ? e(LS::num(max(0, (float) $b['available']))).' days left' : 'no balance yet') : ', unpaid' ?><?= (int) $b['allow_half_day'] ? '' : ', full days only' ?></option><?php endforeach ?></select><?= error_for('leave_type_id') ?></div>
    <div class="form-grid">
      <div class="field"><label for="lr-from">From *</label><input id="lr-from" type="date" name="start_date" value="<?= e(old('start_date', $_GET['date'] ?? '')) ?>" required><?= error_for('start_date') ?></div>
      <div class="field"><label for="lr-to">To</label><input id="lr-to" type="date" name="end_date" value="<?= e(old('end_date', $_GET['date'] ?? '')) ?>"><div class="hint">Leave empty for a single day.</div><?= error_for('end_date') ?></div>
    </div>
    <label class="check"><input type="checkbox" name="half_day" value="1"<?= checked(old('half_day')) ?>> Half day (single date)</label><?= error_for('half_day') ?>
    <div class="hr-preview" data-leave-preview hidden aria-live="polite"></div>
    <div class="field"><label for="lr-reason">Reason</label><textarea id="lr-reason" name="reason" data-write="leave request reason" rows="3" maxlength="1000" placeholder="Optional note for your approver, e.g. Ganesh Chaturthi with family"><?= e(old('reason')) ?></textarea><?= error_for('reason') ?></div>
    <div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary"><?= icon('send', 'sm') ?> Submit request</button></div>
  </form>
</dialog>
<?= partial('hr::leave/_dialogs', ['mine' => true, 'manager' => $manager]) ?>
