<?php use Modules\Hr\Services\LeaveService as LS;
$leaveOn = isset($quotas); $edit = can('hr.employees.manage') ? static fn (string $s): string => '<a class="btn sm ghost" href="'.e(url('/hr/employees/'.$emp['id'].'/edit#'.$s)).'">'.icon('edit', 'sm').' Edit</a>' : static fn (string $s): string => ''; ?>
<div class="card mb">
  <div class="card-head"><h3><?= icon('clock') ?> Working hours</h3><span class="flex"><?= $schedule['custom_hours'] || $schedule['custom_days'] ? '<span class="pill pill-lav">Personal schedule</span>' : '<span class="pill pill-gray">Company default</span>' ?><?= $edit('work') ?></span></div>
  <div class="hr-eff">
    <div><span class="xs">Hours per day</span><b><?= e(LS::num($schedule['hours_per_day'])) ?> h</b><span class="hr-src"><?= $schedule['custom_hours'] ? 'Company default: '.e(LS::num($companyHours)).' h' : 'Company default' ?></span></div>
    <div><span class="xs">Working days · <?= e(date('F')) ?></span><b><?= e(LS::num($monthDays)) ?> days</b><span class="hr-src"><?= $monthDays != $companyMonthDays ? 'Company calendar: '.e(LS::num($companyMonthDays)).' days' : 'Same as company calendar' ?><?= $leaveOn ? ' · without fixed holidays' : '' ?></span></div>
    <div><span class="xs">Days off</span><div class="hr-days ro"><?php foreach (LS::DAY_NAMES as $n => $dn): $off = in_array($n, $schedule['off_days'], true); ?><span class="<?= $off ? 'on' : 'wk' ?>" title="<?= $off ? 'Day off' : 'Working day' ?>"><?= e($dn) ?></span><?php endforeach ?></div></div>
  </div>
</div>
<?php if ($leaveOn): ?>
<div class="card mb">
  <div class="card-head"><h3><?= icon('umbrella') ?> Leave <?= (int) $year ?></h3><?= $edit('leave') ?></div>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Leave type</th><th class="num">Yearly quota</th><th class="num">Balance</th><th class="num">Used</th><th class="num">Left</th></tr></thead>
    <tbody><?php foreach ($quotas as $q): $b = $bal[(int) $q['id']] ?? null; $has = $b && $b['allocated_row'] && (int) $q['paid']; ?><tr>
      <td><span class="pill pill-<?= e($q['color']) ?>"><?= e($q['name']) ?></span><?= (int) $q['paid'] ? '' : ' <span class="xs muted">unpaid</span>' ?><?= $q['override'] !== null ? ' <span class="xs muted">personal quota</span>' : '' ?></td>
      <td class="num"><?= (int) $q['paid'] ? e(LS::num($q['effective'])) : '-' ?></td>
      <td class="num"><?= $has ? e(LS::num($b['allocated'])) : '<span class="muted">-</span>' ?></td>
      <td class="num"><?= e(LS::num($b['used'] ?? 0)) ?></td>
      <td class="num"><?= $has ? '<b>'.e(LS::num(max(0, (float) $b['available']))).'</b>'.((float) $b['pending'] ? '<span class="t-sub">'.e(LS::num($b['pending'])).' waiting</span>' : '') : '<span class="muted">-</span>' ?></td>
    </tr><?php endforeach ?></tbody>
  </table></div>
</div>
<div class="card">
  <div class="card-head"><h3>Leave history</h3><?php if ($self && can('hr.leave.request')): ?><a class="btn sm primary" href="<?= e(url('/hr/leave')) ?>"><?= icon('plus', 'sm') ?> Request leave</a><?php endif ?></div>
  <?php if (!$history['items']): ?><?= empty_state('No leave taken yet', 'Requests will show up here once submitted.', 'leave-beach') ?><?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Leave</th><th>Reason</th><th>Status</th></tr></thead>
    <tbody><?php foreach ($history['items'] as $r): ?><tr>
      <td class="nowrap small"><b><?= fdate($r['start_date']) ?><?= $r['end_date'] !== $r['start_date'] ? ' – '.fdate($r['end_date']) : '' ?></b><?= $r['half_day'] ? ' <span class="pill pill-gray">½ day</span>' : '' ?><span class="t-sub"><span class="pill pill-<?= e($r['color']) ?>"><?= e($r['type_name']) ?></span> · <b><?= e(LS::num($r['days'])) ?></b> day<?= (float) $r['days'] === 1.0 ? '' : 's' ?></span></td>
      <td class="small hr-reason"><?= e(str_limit($r['reason'], 60)) ?></td>
      <td><?= badge($r['status']) ?><?php if (!empty($r['reviewer'])): ?><span class="t-sub">by <?= e($r['reviewer']) ?></span><?php endif ?><?php if ($r['review_note']): ?><span class="t-sub"><?= e(str_limit($r['review_note'], 60)) ?></span><?php endif ?></td>
    </tr><?php endforeach ?></tbody>
  </table></div>
  <?= pager($history) ?>
  <?php endif ?>
</div>
<?php endif ?>
