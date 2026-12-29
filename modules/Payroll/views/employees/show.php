<?= partial('partials/page_head', ['title' => $emp['name'], 'subtitle' => trim(($emp['designation'] ?? '').($emp['department'] ? ' · '.$emp['department'] : ''), ' ·') ?: 'Compensation & pay components', 'crumbs' => [['HR Admin'], ['Compensation', '/payroll/employees'], [$emp['name']]]]) ?>
<div class="card pf mb">
  <div class="pf-cover"></div>
  <div class="pf-main">
    <?= avatar($emp['name'], $emp['avatar'], 'xl') ?>
    <div class="pf-id"><h2><?= e($emp['name']) ?></h2><div class="muted small"><?= e($emp['email']) ?><?= $emp['employee_code'] ? ' · '.e($emp['employee_code']) : '' ?> · <?= e(\Core\Gate::roleNames($emp)) ?></div></div>
    <div class="pay-current <?= $current ? '' : 'none' ?>"><?php if ($current): ?><span class="xs muted">Current <?= $current['pay_type'] === 'hourly' ? 'hourly rate' : 'monthly salary' ?></span><b><?= e(money($current['amount'])) ?></b><span class="xs muted">since <?= e(fdate($current['effective_from'])) ?></span><?php else: ?><span class="xs muted">Not on payroll yet</span><b>-</b><span class="xs muted">Add a salary to start</span><?php endif ?></div>
  </div>
  <div class="pay-facts">
    <div><span class="xs">Status</span><b><?= badge($emp['status']) ?></b></div>
    <div><span class="xs">Joined</span><b><?= e(fdate($emp['joined_on'])) ?></b></div>
    <div><span class="xs">Bank</span><b><?= $emp['bank_name'] ? e($emp['bank_name']).($emp['has_account'] ? '' : ' · no acc. no.') : '<span class="muted">Not provided</span>' ?></b></div>
    <div><span class="xs">Work week</span><b><?php if ($sched): ?><?= e(rtrim(rtrim(number_format((float) $sched['hours_per_day'], 2, '.', ''), '0'), '.')) ?> h/day · <?= e(rtrim(rtrim(number_format((float) $days['own'], 1, '.', ''), '0'), '.')) ?> days in <?= e(date('M')) ?><?php else: ?>-<?php endif ?></b></div>
  </div>
</div>
<?= partial('payroll::employees/_pay', get_defined_vars()) ?>
