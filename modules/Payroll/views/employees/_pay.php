<?php /* Salary of one person for payroll roles: $emp + PayProfile::data() */
use Modules\Payroll\Services\PayrollService;
$num = static fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
$dn = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun']; ?>
<?php if ($sched && $days && $days['own'] != $days['company']): ?><div class="alert info"><?= icon('info', 'sm') ?><div><?= e(explode(' ', $emp['name'])[0]) ?> has a personal work week (off <?= e($sched['off_days'] ? implode(', ', array_map(static fn ($d) => $dn[$d], $sched['off_days'])) : 'none') ?>): monthly salary is prorated on <b><?= e(rtrim(rtrim(number_format((float) $days['own'], 1, '.', ''), '0'), '.')) ?></b> working days this month instead of the company’s <?= e(rtrim(rtrim(number_format((float) $days['company'], 1, '.', ''), '0'), '.')) ?>.</div></div><?php endif ?>
<div class="grid g-side pay-top" data-fill="no">
  <div class="stack">
    <div class="card">
      <div class="card-head"><h3>Salary history</h3><?php if ($history): ?><button class="btn sm primary" type="button" data-modal="add-rev"><?= icon('plus', 'sm') ?> Change salary</button><?php endif ?></div>
      <?php if (!$history): ?><?= empty_state('No salary yet', 'Add a monthly salary or an hourly rate to include this person in payroll runs.', 'money-wallet', '<button class="btn primary" type="button" data-modal="add-rev">'.icon('plus', 'sm').' Add salary</button>') ?><?php else: ?>
      <div class="timeline">
        <?php foreach ($history as $h): $isCur = $current && (int) $current['id'] === (int) $h['id']; $future = $h['effective_from'] > date('Y-m-d'); ?>
        <div class="tl-item"><span class="tl-dot <?= $isCur ? 'bg-mint' : ($future ? 'bg-lemon' : 'bg-gray') ?>"><?= icon($future ? 'clock' : 'check') ?></span>
          <div class="tl-card flex between wrap"><div><b><?= e(money($h['amount'])) ?></b> <span class="muted small"><?= $h['pay_type'] === 'hourly' ? 'per hour' : 'per month' ?></span> <?= $isCur ? '<span class="pill pill-mint">Current</span>' : ($future ? '<span class="pill pill-lemon">Scheduled</span>' : '') ?>
            <div class="xs muted">Effective <?= e(fdate($h['effective_from'])) ?><?= $h['creator'] ? ' · by '.e($h['creator']) : '' ?><?= $h['note'] ? ' · '.e($h['note']) : '' ?></div></div>
            <form method="post" action="<?= e(url('/payroll/compensations/'.$h['id'].'/delete')) ?>" data-confirm="Delete this salary entry? Past payslips are not changed."><?= csrf_field() ?><button class="btn icon sm ghost" title="Delete salary entry" aria-label="Delete salary entry"><?= icon('trash', 'sm') ?></button></form></div></div>
        <?php endforeach ?>
      </div><?php endif ?>
    </div>
    <div class="card">
      <div class="card-head"><h3>Personal allowances & deductions</h3><button class="btn sm soft" type="button" data-modal="add-personal"><?= icon('plus', 'sm') ?> Add</button></div>
      <?= partial('payroll::components/_rows', ['rows' => $personal, 'empty' => 'No employee-specific items. Company-wide components still apply.']) ?>
    </div>
    <?php if ($global): ?>
    <div class="card">
      <div class="card-head"><h3>Company-wide components</h3><a class="small muted" href="<?= e(url('/payroll/components')) ?>">Manage <?= icon('arrow-right', 'sm') ?></a></div>
      <div class="chips"><?php foreach ($global as $g): ?><span class="chip"><span class="dotc <?= $g['kind'] === 'allowance' ? 'bg-mint' : 'bg-pink' ?>"></span><?= e($g['name']) ?> · <?= $g['calc'] === 'percent' ? e($num($g['value'])).'%' : e(money($g['value'])) ?></span><?php endforeach ?></div>
    </div>
    <?php endif ?>
  </div>
  <div class="stack">
    <?php if ($est): $hl = $est['expected_hours'] !== null; $hn = static fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.').' h'; $dn1 = static fn ($v) => rtrim(rtrim(number_format((float) $v, 1, '.', ''), '0'), '.'); ?>
    <div class="card">
      <div class="card-head"><h3>Pay calculation</h3><span class="muted small"><?= e(date('F Y')) ?> so far</span></div>
      <div class="pay-calc">
        <div class="pay-line"><span>Pay basis</span><span><?= $current['pay_type'] === 'hourly' ? 'Hourly rate × hours' : ($hl ? 'Salary from tracked time' : 'Monthly salary by days') ?></span></div>
        <?php if ($hl): ?>
        <div class="pay-line"><span>Flexible hours</span><span><?= e(PayrollService::FLEX_SHORT[$est['flex_mode']] ?? '') ?></span></div>
        <?php if ($current['pay_type'] === 'monthly'): ?><div class="pay-line"><span>Short days</span><span><?= e(PayrollService::dayGapLabel(date('Y-m-01'))) ?></span></div><div class="pay-line"><span>Grace time</span><span><?= e(PayrollService::graceLabel($grace)) ?></span></div><?php endif ?>
        <div class="pay-line"><span>Extra hours</span><span><?= e(($m = PayrollService::overtimeMultiplier()) ? 'Paid at '.PayrollService::multLabel($m) : PayrollService::EXTRA_SHORT[PayrollService::extraMode()]) ?></span></div>
        <div class="pay-line"><span>Expected hours</span><span><?= e($hn($est['expected_hours'])) ?></span></div>
        <div class="pay-line"><span><?= $current['pay_type'] === 'hourly' ? 'Hourly rate' : 'Hourly rate this month' ?></span><span><?= e(money(round((float) $est['hour_rate'], 2))) ?></span></div>
        <div class="pay-line"><span>Worked so far (approved)</span><span><?= e($hn($est['worked_hours'])) ?></span></div>
        <div class="pay-line"><span>Payable so far</span><span><?= e($hn($est['payable_hours'])) ?><?= (float) $est['overtime_hours'] > 0 ? ' + '.e($hn($est['overtime_hours'])).' OT' : '' ?></span></div>
        <?php else: ?>
        <div class="pay-line"><span>Working days</span><span><?= e($dn1($est['working_days'])) ?></span></div>
        <?php if ((float) $est['unpaid_leave_days'] > 0): ?><div class="pay-line"><span>Unpaid leave</span><span><?= e($dn1($est['unpaid_leave_days'])) ?> days</span></div><?php endif ?>
        <?php endif ?>
        <div class="pay-line total"><span>Base pay so far</span><span><?= e(money((float) $est['base_pay'] + (float) $est['overtime_pay'])) ?></span></div>
      </div>
      <p class="xs muted mt mb0"><?= $hl ? 'Expected hours: hours per day on the work schedule for each working day (Saturday rule and fixed holidays applied)'.(PayrollService::flexMode() === 'daily' ? ' minus approved paid leave' : '; with flexible hours, leave does not change them').'. Allowances and deductions are added in the payroll run.' : (PayrollService::hoursPay() ? 'Salary from tracked time is off in Payroll settings: the salary is paid in full minus unpaid leave days.' : 'Attendance & time tracking is switched off: the salary is paid in full minus unpaid leave days.') ?><?php if (can('__super_admin')): ?> <a href="<?= e(url('/admin/settings/payroll')) ?>">Payroll settings</a><?php endif ?></p>
    </div>
    <?php endif ?>
    <div class="card">
      <div class="card-head"><h3>Recent payslips</h3></div>
      <?= partial('payroll::employees/_slips', ['slips' => $slips]) ?>
    </div>
  </div>
</div>
<dialog class="modal" id="add-personal"><div class="modal-head"><h3>Add item for <?= e($emp['name']) ?></h3><button class="btn icon sm ghost" type="button" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div><div class="modal-body"><?= partial('payroll::components/_form', ['c' => null, 'uid' => (int) $emp['id']]) ?></div></dialog>
<dialog class="modal" id="add-rev"<?= errors() && old('amount', null) !== null ? ' data-open' : '' ?>><div class="modal-head"><h3><?= $history ? 'Change salary' : 'Add salary' ?></h3><button class="btn icon sm ghost" type="button" data-close aria-label="Close"><?= icon('x', 'sm') ?></button></div>
  <form class="modal-body form" method="post" action="<?= e(url('/payroll/employees/'.$emp['id'].'/compensation')) ?>"><?= csrf_field() ?>
        <?php $pt = old('pay_type', $current['pay_type'] ?? 'monthly') === 'hourly' ? 'hourly' : 'monthly'; $byHours = PayrollService::hoursPay(); ?>
        <div class="field"><label for="pay_type">Pay type</label><select id="pay_type" name="pay_type" data-pay-type><option value="monthly"<?= selected('monthly', $pt) ?>>Monthly salary</option><option value="hourly"<?= selected('hourly', $pt) ?>>Hourly rate</option></select><?= error_for('pay_type') ?></div>
        <div class="field"><label for="amount"><span data-pay-label="monthly"<?= $pt === 'hourly' ? ' class="hide"' : '' ?>>Monthly salary *</span><span data-pay-label="hourly"<?= $pt === 'monthly' ? ' class="hide"' : '' ?>>Hourly rate *</span></label><div class="pay-unit"><input id="amount" type="number" name="amount" step="0.01" min="0.01" value="<?= e(old('amount')) ?>" placeholder="<?= e($current ? $num($current['amount']) : '0.00') ?>" required><span data-pay-unit><?= $pt === 'hourly' ? 'per hour' : 'per month' ?></span></div>
          <div class="hint<?= $pt === 'hourly' ? ' hide' : '' ?>" data-pay-label="monthly">Gross salary for a full month.<?= $byHours && PayrollService::trackedSalary() ? ' Each month it becomes an hourly rate (salary ÷ that month\'s expected hours), paid for the hours worked.' : ' Unpaid leave days are deducted.' ?></div>
          <div class="hint<?= $pt === 'monthly' ? ' hide' : '' ?>" data-pay-label="hourly">Paid for each approved hour worked<?= $byHours ? ', up to the expected hours (overtime only when enabled in Payroll settings)' : '' ?>.</div><?= error_for('amount') ?></div>
        <div class="field"><label for="effective_from">Effective from *</label><input id="effective_from" type="date" name="effective_from" value="<?= e(old('effective_from', date('Y-m-01'))) ?>" required><?= error_for('effective_from') ?></div>
        <div class="field"><label for="note">Note</label><input id="note" type="text" name="note" value="<?= e(old('note')) ?>" maxlength="255" placeholder="e.g. Annual appraisal"><?= error_for('note') ?></div>
        <div data-pay-label="monthly"<?= $pt === 'hourly' ? ' class="hide"' : '' ?>><?= partial('payroll::employees/_grace', ['g' => $grace, 'id' => 'rev']) ?><p class="hint mt0">Missing minutes in a month up to this limit are counted as worked when salary is generated. Leave on Company setting unless <?= e(explode(' ', $emp['name'])[0]) ?> needs a different limit.</p></div>
        <div class="form-actions"><button class="btn ghost" type="button" data-close>Cancel</button><button class="btn primary"><?= icon('check', 'sm') ?> Save salary</button></div>
  </form>
</dialog>
