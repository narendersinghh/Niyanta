<?php
$isToday = $date === date('Y-m-d');
$leaveOn = feature_on('leave'); /* leave & holidays switched off: no leave/holiday labels, such days show as "Day off" */
$notIn = max(0, (int) $stats['total'] - (int) $stats['working'] - (int) $stats['on_break'] - (int) $stats['done'] - $leaveCount);
$actions = '<button class="btn ghost" data-modal="export-dialog">'.icon('download', 'sm').' Export CSV</button>'.(can('attendance.manage') ? '<button class="btn primary" data-att-new data-modal="att-dialog">'.icon('plus', 'sm').' Add record</button>' : '');
?>
<?= partial('attendance::partials/hub', ['tab' => 'team-attendance', 'title' => 'Time & Attendance', 'subtitle' => $isToday ? 'Who is working right now, who is on a break and who is not in yet.' : 'Team attendance for '.fdate($date, 'l, d M Y').'.', 'actions' => $actions,
  'mode' => 'date', 'date' => $date, 'base' => '/attendance/team', 'hidden' => ['q' => $q]]) ?>
<?php $offDay = $weekend || ($holiday && $leaveOn); ?>
<section class="ta-stats" aria-label="Team status <?= $isToday ? 'now' : 'on '.e(fdate($date)) ?>">
  <div class="ta-stat c-mint<?= $stats['working'] ? ' is-good' : ' is-zero' ?>"><span class="k"><i></i><?= $isToday ? 'Working now' : 'Not clocked out' ?></span><span class="v"><?= (int) $stats['working'] ?></span><span class="s"><?= $isToday ? 'tracking or clocked in' : 'open days' ?></span></div>
  <div class="ta-stat c-lemon<?= $stats['on_break'] ? '' : ' is-zero' ?>"><span class="k"><i></i>On a break</span><span class="v"><?= (int) $stats['on_break'] ?></span><span class="s">paused</span></div>
  <div class="ta-stat c-lav<?= $stats['done'] ? '' : ' is-zero' ?>"><span class="k"><i></i>Clocked out</span><span class="v"><?= (int) $stats['done'] ?></span><span class="s">day ended</span></div>
  <?php if ($leaveOn): ?><div class="ta-stat c-sky<?= $leaveCount ? '' : ' is-zero' ?>"><span class="k"><i></i>On leave</span><span class="v"><?= (int) $leaveCount ?></span><span class="s">approved leave</span></div><?php endif ?>
  <div class="ta-stat c-red<?= $offDay || !($notIn + ($leaveOn ? 0 : (int) $leaveCount)) ? ' is-zero' : ' is-alert' ?>"><span class="k"><i></i><?= $offDay ? 'Off today' : ($isToday ? 'Not in yet' : 'No record') ?></span><span class="v"><?= $notIn + ($leaveOn ? 0 : (int) $leaveCount) ?></span><span class="s"><?= $offDay ? ($weekend ? 'weekend' : e($holiday)) : ($isToday ? 'no clock-in so far' : 'absent or missing') ?></span></div>
</section>
<section class="card">
  <div class="card-head"><h3>Team <?= $isToday ? 'today' : 'on '.e(fdate($date, 'd M')) ?></h3><span class="muted small"><?= (int) $stats['total'] ?> people</span></div>
  <form class="filters" method="get" role="search">
    <?php if (!$isToday): ?><input type="hidden" name="date" value="<?= e($date) ?>"><?php endif ?>
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search people" aria-label="Search people">
    <button class="btn ghost sm"><?= icon('search', 'sm') ?> Search</button><?php if ($q !== ''): ?><a class="btn ghost sm" href="<?= e(url('/attendance/team'.($isToday ? '' : '?date='.$date))) ?>"><?= icon('x', 'sm') ?> Clear</a><?php endif ?>
    <?php if ($holiday && $leaveOn): ?><span class="pill pill-peach"><?= icon('gift', 'sm') ?> <?= e($holiday) ?></span><?php elseif ($weekend): ?><span class="pill pill-gray">Weekend</span><?php endif ?>
  </form>
  <?php if (!$p['items']): ?><?= empty_state('No team members found', 'People who report to you'.(feature_on('projects') ? ' or work on your projects' : '').' appear here.', 'team') ?><?php else: ?>
  <div class="table-wrap"><table class="table ta-rtable team-table">
    <thead><tr><th>Person</th><th>Worked</th><th>Status</th><th><span class="sr">Actions</span></th></tr></thead>
  <?php /* who matters first: working, on a break, clocked out, then leave, not in or absent, then days off; the order within each group is kept */
    $rank = ['dot-in pulse' => 0, 'dot-break pulse' => 1, 'dot-done' => 2, 'dot-leave' => 3, 'dot-absent' => 4, 'dot-out' => 5]; $rows = [];
    foreach ($p['items'] as $i => $r):
      $lv = $pageLeave[(int) $r['id']][$date] ?? null;
      if ($r['clock_in'] && !$r['clock_out']) { [$st, $dot] = $r['break_start'] ? ['On break', 'dot-break pulse'] : ['Working', 'dot-in pulse']; }
      elseif ($r['clock_out']) { [$st, $dot] = ['Clocked out', 'dot-done']; }
      elseif ($r['att_id'] && !$leaveOn && in_array($r['status'], ['leave', 'holiday'], true)) { [$st, $dot] = ['Day off', 'dot-out']; }
      elseif ($r['att_id']) { [$st, $dot] = [ucwords(str_replace('_', ' ', $r['status'])), $r['status'] === 'leave' ? 'dot-leave' : 'dot-absent']; }
      elseif ($lv && $leaveOn) { [$st, $dot] = [$lv === 0.5 ? 'Half-day leave' : 'On leave', 'dot-leave']; }
      elseif ($lv || $holiday || isset($off[(int) $r['id']])) { [$st, $dot] = [!$holiday && !$lv ? 'Weekend' : ($leaveOn ? 'Holiday' : 'Day off'), 'dot-out']; }
      else { [$st, $dot] = [$isToday ? 'Not in yet' : 'Absent', $isToday ? 'dot-out' : 'dot-absent']; }
      $worked = $r['clock_in'] && !$r['clock_out'] ? (isset($tracked[$r['id']]) ? (int) $tracked[$r['id']] + (int) $r['added_seconds'] : max(0, time() - strtotime($r['clock_in']) - (int) $r['break_seconds'] - ($r['break_start'] ? time() - strtotime($r['break_start']) : 0))) : (int) $r['worked_seconds'];
      [$tStart, $tProj] = $r['timer'] ? explode('|', $r['timer'], 2) : [null, null];
      $json = ['user_id' => (int) $r['id'], 'name' => $r['name'], 'work_date' => $date, 'clock_in' => $r['clock_in'] ? substr($r['clock_in'], 11, 5) : '', 'clock_out' => $r['clock_out'] ? substr($r['clock_out'], 11, 5) : '', 'break_minutes' => (int) round($r['break_seconds'] / 60), 'status' => $r['status'] ?: 'present', 'note' => $r['note'] ?? ''];
      $rows[] = [$st === 'Not in yet' ? 4 : ($rank[$dot] ?? 6), $i, $r, $st, $dot, $worked, $tStart, $tProj, $json];
    endforeach; usort($rows, static fn ($x, $y) => [$x[0], $x[1]] <=> [$y[0], $y[1]]); ?>
    <tbody><?php foreach ($rows as [, , $r, $st, $dot, $worked, $tStart, $tProj, $json]):
    ?><tr class="<?= $r['clock_in'] ? '' : 'rt-empty' ?>">
      <td class="rt-main"><div class="flex"><?= avatar($r['name'], $r['avatar'], 'sm') ?><div><b><?= e($r['name']) ?></b><?php if ($r['designation'] ?: ($r['department'] ?? '')): ?><span class="t-sub"><?= e($r['designation'] ?: ($r['department'] ?? '')) ?></span><?php endif ?><?php if ($tStart): ?><span class="t-sub"><span class="pill pill-mint"><?= icon('timer', 'sm') ?> <?= e(str_limit($tProj ?: 'Tracking', 18)) ?> · <?= e(hours(time() - strtotime($tStart))) ?></span></span><?php endif ?></div></div></td>
      <td class="rt-wide" data-l="Worked"><b><?= $r['clock_in'] ? e(hours($worked)) : '-' ?></b><?php if ($r['clock_in']): ?><span class="t-sub">In <b><?= e(ftime($r['clock_in'])) ?></b> · Out <b><?= e($r['clock_out'] ? ftime($r['clock_out']) : '-') ?></b><?php if ($r['att_id']): ?> · <?= e(hours($r['break_seconds'])) ?> breaks<?php endif ?></span><?php elseif ($r['att_id'] && (int) $r['break_seconds']): ?><span class="t-sub"><?= e(hours($r['break_seconds'])) ?> breaks</span><?php endif ?></td>
      <td class="rt-st"><span class="flex small b"><span class="dotc <?= e($dot) ?>"></span><?= e($st) ?></span><?php if ($r['note']): ?><span class="t-sub"><?= e(str_limit($r['note'], 40)) ?></span><?php endif ?></td>
      <td class="actions"><?php if (can('attendance.manage')): ?><button class="btn icon sm ghost" data-modal="att-dialog" data-att-edit="<?= e(json_encode($json)) ?>" aria-label="Edit <?= e($r['name']) ?>'s record" title="Edit record"><?= icon('edit', 'sm') ?></button><?php endif ?>
        <?php if (can('attendance.screenshots.view') && setting('attendance.screenshots_enabled')): ?><a class="btn icon sm ghost" href="<?= e(url('/time/screenshots?user='.$r['id'].'&date='.$date)) ?>" aria-label="<?= e($r['name']) ?>'s screenshots" title="Screenshots"><?= icon('image', 'sm') ?></a><?php endif ?></td>
    </tr><?php endforeach ?></tbody>
  </table></div>
  <?= pager($p) ?>
  <?php endif ?>
</section>
<dialog class="modal" id="export-dialog"><form method="get" action="<?= e(url('/attendance/export')) ?>" data-no-lock>
  <div class="modal-head"><h3>Export attendance</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
  <div class="modal-body form"><p class="muted small mb0">Downloads a CSV of everyone you can see for the chosen range (up to 93 days).</p>
    <div class="form-grid"><div class="field"><label>From</label><input type="date" name="from" value="<?= e(date('Y-m-01', strtotime($date))) ?>" required></div><div class="field"><label>To</label><input type="date" name="to" value="<?= e($date) ?>" required></div></div>
    <div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary" ><?= icon('download', 'sm') ?> Download CSV</button></div></div>
</form></dialog>
<?php if (can('attendance.manage')): ?>
<dialog class="modal" id="att-dialog"><form method="post" action="<?= e(url('/attendance/records')) ?>" data-att-form><?= csrf_field() ?>
  <div class="modal-head"><h3 data-att-title>Attendance record</h3><button type="button" class="btn icon sm ghost" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
  <div class="modal-body form">
    <div class="form-grid">
      <div class="field full"><label>Employee *</label><select name="user_id" required><option value="">Select…</option><?php foreach ($people as $id => $n): ?><option value="<?= (int) $id ?>"><?= e($n) ?></option><?php endforeach ?></select></div>
      <div class="field"><label>Date *</label><input type="date" name="work_date" value="<?= e($date) ?>" max="<?= e(date('Y-m-d')) ?>" required></div>
      <div class="field"><label>Status *</label><select name="status"><?php foreach (['present' => 'Present', 'half_day' => 'Half day', 'absent' => 'Absent'] + ($leaveOn ? ['leave' => 'Leave', 'holiday' => 'Holiday'] : []) + ['weekend' => 'Weekend'] as $k => $l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach ?></select></div>
      <div class="field"><label>Clock in</label><input type="time" name="clock_in"></div>
      <div class="field"><label>Clock out</label><input type="time" name="clock_out"><div class="hint">Earlier than clock-in means the next day.</div></div>
      <div class="field"><label>Break minutes</label><input type="number" name="break_minutes" min="0" max="1440" value="0"></div>
      <div class="field"><label>Note</label><input type="text" name="note" maxlength="255" placeholder="Reason for the change"></div>
    </div>
    <div class="alert info mb0"><?= icon('info', 'sm') ?> The hours count for salary and leave. Changes are recorded in the audit log with your name.</div>
    <div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary"><?= icon('check', 'sm') ?> Save record</button></div>
  </div>
</form></dialog>
<?php endif ?>
