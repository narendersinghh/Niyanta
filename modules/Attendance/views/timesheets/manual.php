<?php
/* Approvals: manual time over the monthly limit (Settings › Attendance › Manual time) waiting for the viewer's decision. Project managers
   see entries on their projects, reviewers their team, HR and super admins everyone; never their own. $p (page), $stats, $limit (seconds) */
use Modules\Attendance\Services\{Timesheets, TimeService};
$pj = feature_on('projects');
?>
<?= partial('attendance::partials/hub', ['tab' => 'approvals', 'title' => 'Time & Attendance', 'subtitle' => $limit ? 'Manual time beyond '.hours($limit).' per person per month waits here. It counts in timesheets and payroll only once approved.' : 'No monthly limit for manual time is set (Settings › Attendance › Manual time), so new manual time is approved as it is added.']) ?>
<section class="ta-stats" aria-label="Manual time awaiting approval">
  <div class="ta-stat c-red<?= (int) $stats['n'] ? ' is-alert' : ' is-zero' ?>"><span class="k"><i></i>Awaiting approval</span><span class="v"><?= (int) $stats['n'] ?></span><span class="s"><?= (int) $stats['n'] ? 'manual entr'.((int) $stats['n'] === 1 ? 'y' : 'ies') : 'nothing to decide' ?></span></div>
  <div class="ta-stat c-lav"><span class="k"><i></i>Manual time</span><span class="v"><?= e(hours((int) $stats['secs'])) ?></span><span class="s">not counted until approved</span></div>
  <div class="ta-stat c-sky"><span class="k"><i></i>People</span><span class="v"><?= (int) $stats['people'] ?></span><span class="s">monthly limit <?= $limit ? e(hours($limit)) : 'off' ?></span></div>
</section>
<section class="card">
  <?php if (!$p['items']): ?><?= empty_state('Nothing to approve', 'Manual time over the monthly limit shows up here.', 'celebrate') ?><?php else: ?>
  <div class="ap-filters"><p class="small muted mb0">Approve to count the time. Reject with a reason: the person is told and can fix the entry.</p><?= per_page_select(25, 'manual') ?></div>
  <div class="table-wrap"><table class="table ap-table rvw-table">
    <thead><tr><th>Person</th><th>Entry</th><th class="right">Time</th><th>Decision</th></tr></thead>
    <tbody><?php foreach ($p['items'] as $t): $d = substr($t['started_at'], 0, 10); $day = url('/time/daily?user='.$t['user_id'].'&date='.$d); $locked = Timesheets::payrollLocked($d); ?><tr>
      <td class="ap-p"><div class="flex"><?= avatar($t['name'], $t['avatar'], 'sm') ?><div class="grow"><b class="truncate d-block"><?= e($t['name']) ?></b><span class="t-sub truncate"><?= e($t['designation'] ?: '-') ?></span></div></div></td>
      <td class="rvw-e"><a href="<?= e($day) ?>"><b><?= e(fdate($d, 'D, d M')) ?></b> <span class="muted"><?= e(ftime($t['started_at'])) ?> - <?= e(ftime((string) $t['ended_at'])) ?></span></a><span class="t-sub truncate"><?= e(TimeService::label($t)) ?><?= $pj && $t['task_title'] ? ' · '.e(str_limit($t['task_title'], 50)) : '' ?><?= $t['description'] && !($pj && $t['description'] === $t['task_title']) ? ' · '.e(str_limit($t['description'], 80)) : '' ?></span><span class="t-sub">Added <?= e(fdatetime((string) $t['created_at'])) ?></span></td>
      <td class="right ap-t"><b><?= e(hours((int) $t['duration_seconds'])) ?></b></td>
      <td class="mt-dec"><?php if ($locked): ?><span class="muted" title="Payroll for this month is finalized"><?= icon('lock', 'sm') ?> Payroll finalized</span><?php else: ?>
        <form method="post" action="<?= e(url('/time/entries/'.$t['id'].'/decide')) ?>" class="mt-form"><?= csrf_field() ?>
          <label class="sr" for="mt-n<?= (int) $t['id'] ?>">Reason (needed to reject)</label><input id="mt-n<?= (int) $t['id'] ?>" name="note" maxlength="500" placeholder="Reason (needed to reject)">
          <button class="btn sm mint" name="decision" value="approved"><?= icon('check', 'sm') ?> Approve</button>
          <button class="btn sm ghost danger-text" name="decision" value="rejected"><?= icon('x', 'sm') ?> Reject</button></form><?php endif ?></td>
    </tr><?php endforeach ?></tbody>
  </table></div>
  <?= pager($p) ?>
  <?php endif ?>
</section>
