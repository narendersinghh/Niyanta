<?php use Modules\Hr\Services\LeaveService as LS;
/* Everything about one person on one form, for a new one ($emp null) and for changes. $acct: account choices, or null when the signed-in user may not change the account. */
$id = (int) ($emp['id'] ?? 0); $err = errors(); $first = $emp ? explode(' ', $emp['name'])[0] : 'this person';
$v = static fn (string $k) => old($k, $prof[$k] ?? ''); $u = static fn (string $k, $d = '') => old($k, $emp[$k] ?? $d);
$locked = $acct['locked'] ?? []; $daysMode = old('days_mode', $schedule['custom_days'] ? 'custom' : 'default'); $offSel = array_map('intval', (array) old('off_days', $schedule['off_days']));
$secs = array_filter(['personal' => ['Personal', 'user', 'Who they are and how to reach them.'], 'job' => ['Job & role', 'briefcase', 'Position, access and who they report to.'], 'work' => ['Working hours', 'clock', 'Used for attendance'.($leaveOn ? ', leave' : '').(feature_on('payroll') ? ' and pay' : '').'. Leave the hours empty for the company default.'],
  'leave' => $leaveOn && $quotas ? ['Leave', 'umbrella', 'Leave the quota empty for the default.'.($leaveEdit && $id ? ' The balance is what '.$first.' has for '.$year.' before used days.' : '')] : null,
  'salary' => $payEdit ? ['Salary', 'wallet', $pay ? 'Now '.money($pay['amount']).' per '.($pay['pay_type'] === 'hourly' ? 'hour' : 'month').' since '.fdate($pay['effective_from']).'. A change applies from the date you choose; older payslips stay as they are.' : 'Can be added later. Payslips are calculated from it.'] : null,
  'bank' => ['Bank & tax', 'lock', 'Stored encrypted and shown masked. Every reveal is logged.'], 'login' => $acct ? ['Login', 'key', $id ? 'Status and password.' : 'Leave the password empty to email an invitation.'] : null, 'notes' => ['HR notes', 'file-text', 'Only HR sees these, never the person.']]);
$n = 0; $open = static function (string $k) use ($secs, &$n): string { [$t, $ic, $p] = $secs[$k]; return '<div class="hr-sec" id="'.$k.'"><div class="hr-sec-t"><h3><span class="sn-ic" style="--c:'.menu_color($n++).'">'.icon($ic, 'sm').'</span> '.e($t).'</h3><p>'.e($p).'</p></div>'; };
$in = static fn (string $name, string $label, $val, string $type = 'text', string $attr = '', string $hint = ''): string => '<div class="field'.(isset($err[$name]) ? ' has-error' : '').'"><label for="f-'.$name.'">'.e($label).'</label><input id="f-'.$name.'" type="'.$type.'" name="'.$name.'" value="'.e($val).'"'.($attr ? ' '.$attr : '').'>'.($hint ? '<div class="hint">'.e($hint).'</div>' : '').error_for($name).'</div>'; ?>
<?= partial('partials/page_head', ['title' => $id ? 'Edit '.$emp['name'] : 'Add employee', 'subtitle' => $id ? 'Everything about '.$first.' on one page.' : 'Only name, work email and role are needed now. The rest can follow later.', 'crumbs' => [['HR Admin'], ['Employees', '/hr/employees'], ...($id ? [[$emp['name'], '/hr/employees/'.$id], ['Edit']] : [['New']])]]) ?>
<nav class="tabs mb hr-tabs" aria-label="Sections"><?php foreach ($secs as $k => [$t, $ic]): ?><a href="#<?= $k ?>"><?= icon($ic, 'sm') ?> <?= e($t) ?></a><?php endforeach ?></nav>
<form class="hr-form" method="post" action="<?= e(url('/hr/employees'.($id ? '/'.$id : ''))) ?>" autocomplete="off"><?= csrf_field() ?>
  <div class="card pad0">
    <?= $open('personal') ?>
      <div class="form-grid g3">
        <?php if ($acct): ?><?= $in('name', 'Full name *', $u('name'), 'text', 'required') ?><?= $in('phone', 'Contact number', $u('phone'), 'tel') ?><?= $in('whatsapp', 'WhatsApp number', $u('whatsapp'), 'tel', 'placeholder="Same as contact number"') ?><?php endif ?>
        <?= $in('personal_email', 'Personal email', $v('personal_email'), 'email') ?>
        <?= $in('date_of_birth', 'Date of birth', $v('date_of_birth'), 'date', 'max="'.date('Y-m-d').'"') ?>
        <div class="field"><label for="f-gender">Gender</label><select id="f-gender" name="gender"><option value="">Prefer not to say</option><?php foreach (['Female', 'Male', 'Non-binary', 'Other'] as $g): ?><option<?= selected($g, $v('gender')) ?>><?= $g ?></option><?php endforeach ?></select></div>
        <?= $in('emergency_name', 'Emergency contact', $v('emergency_name'), 'text', 'placeholder="Name and relation"') ?><?= $in('emergency_phone', 'Emergency phone', $v('emergency_phone'), 'tel') ?>
        <div class="field full"><label for="f-address">Address</label><textarea id="f-address" name="address" rows="2"><?= e($v('address')) ?></textarea><?= error_for('address') ?></div>
      </div></div>
    <?= $open('job') ?>
      <div class="form-grid g3">
        <?php if ($acct): ?>
        <?= $in('email', 'Work email *', $u('email'), 'email', 'required'.($locked ? ' readonly' : ''), $locked ? 'Only a Super Admin can change this: '.$emp['name'].' has more access than you.' : 'Used to sign in.') ?>
        <?= partial('admin::users/_roles', ['roles' => $acct['roles'], 'has' => $acct['has'], 'locked' => $locked]) ?>
        <div class="field"><label for="f-manager">Reports to</label><select id="f-manager" name="manager_id"><option value="">Nobody</option><?php foreach ($acct['managers'] as $mid => $mn): if ((int) $mid === $id) { continue; } ?><option value="<?= (int) $mid ?>"<?= selected($mid, $u('manager_id')) ?>><?= e($mn) ?></option><?php endforeach ?></select><?= error_for('manager_id') ?></div>
        <?= $in('designation', 'Designation', $u('designation'), 'text', 'placeholder="e.g. UI/UX Designer"') ?><?= $in('department', 'Department', $u('department'), 'text', 'placeholder="e.g. Design"') ?><?= $in('employee_code', 'Employee code', $u('employee_code')) ?>
        <?= $in('joined_on', 'Joined on', $u('joined_on', $id ? '' : date('Y-m-d')), 'date') ?>
        <?php else: ?><p class="field full small muted mb0">Name, email, role and manager of a Super Admin can only be changed by a Super Admin.</p><?php endif ?>
        <div class="field"><label for="f-type">Employment type *</label><select id="f-type" name="employment_type" required><?php foreach ($types as $k => $l): ?><option value="<?= e($k) ?>"<?= selected($k, $v('employment_type') ?: 'full_time') ?>><?= e($l) ?></option><?php endforeach ?></select><?= error_for('employment_type') ?></div>
        <?= $in('probation_end', 'Probation ends', $v('probation_end'), 'date') ?>
      </div></div>
    <?= $open('work') ?>
      <div class="form-grid">
        <?= $in('work_hours_per_day', 'Hours per day', old('work_hours_per_day', $schedule['custom_hours'] ? LS::num($schedule['hours_per_day']) : ''), 'number', 'step="0.25" min="0.5" max="16" placeholder="Company default: '.e(LS::num($companyHours)).' h"') ?>
        <div class="field"><label for="f-dm">Weekly days off</label><select id="f-dm" name="days_mode" data-days-mode><option value="default"<?= selected('default', $daysMode) ?>>Company default (<?= e(LS::daysLabel($companyDays, \Core\WorkWeek::companyRule())) ?>)</option><option value="custom"<?= selected('custom', $daysMode) ?>>Own days off</option></select></div>
        <div class="field full" data-days-custom<?= $daysMode === 'custom' ? '' : ' hidden' ?>><span class="lbl">Days off</span><div class="hr-days" role="group" aria-label="Weekly days off"><?php foreach (LS::DAY_NAMES as $dk => $dn): ?><label><input type="checkbox" name="off_days[]" value="<?= $dk ?>"<?= checked(in_array($dk, $offSel, true)) ?>><span><?= e($dn) ?></span></label><?php endforeach ?></div><?= error_for('off_days') ?>
          <div class="field mt"><label for="f-sat">Saturdays</label><select id="f-sat" name="saturday_rule"><?php foreach (\Core\WorkWeek::RULES as $rk => $rl): ?><option value="<?= e($rk) ?>"<?= selected($rk, old('saturday_rule', $schedule['saturday'] ?? 'full')) ?>><?= e($rl) ?></option><?php endforeach ?></select><div class="hint">Applies when Saturday is not ticked as a day off.</div><?= error_for('saturday_rule') ?></div></div>
      </div></div>
    <?php if (isset($secs['leave'])): $balOn = $leaveEdit && $id; ?><?= $open('leave') ?>
      <div class="table-wrap"><table class="table">
        <thead><tr><th>Leave type</th><th class="num">Yearly quota</th><?php if ($balOn): ?><th class="num">Balance <?= (int) $year ?></th><th class="num">Used</th><?php endif ?></tr></thead>
        <tbody><?php foreach ($quotas as $q): $tid = (int) $q['id']; $b = $bal[$tid] ?? null; $was = LS::num($b['allocated'] ?? 0); ?><tr>
          <td><span class="pill pill-<?= e($q['color']) ?>"><?= e($q['name']) ?></span><?= (int) $q['paid'] ? '' : ' <span class="xs muted">unpaid</span>' ?></td>
          <td class="num"><input class="hr-quota-in" type="number" step="0.5" min="0" max="365" name="quota[<?= $tid ?>]" value="<?= e(old('quota', [])[$tid] ?? ($q['override'] !== null ? LS::num($q['override']) : '')) ?>" placeholder="<?= e(LS::num($q['default'])) ?>" aria-label="Yearly quota <?= e($q['name']) ?>"><?= error_for('quota_'.$tid) ?></td>
          <?php if ($balOn): ?><td class="num"><input type="hidden" name="leave_was[<?= $tid ?>]" value="<?= e($was) ?>"><input class="hr-quota-in" type="number" step="any" min="0" max="999" name="leave_alloc[<?= $tid ?>]" value="<?= e(old('leave_alloc', [])[$tid] ?? $was) ?>" aria-label="Balance <?= e($q['name']) ?>"><?= error_for('leave_alloc_'.$tid) ?></td><td class="num"><?= e(LS::num($b['used'] ?? 0)) ?></td><?php endif ?>
        </tr><?php endforeach ?></tbody>
      </table></div></div>
    <?php endif ?>
    <?php if ($payEdit): ?><?= $open('salary') ?>
      <div class="form-grid g3">
        <div class="field"><label for="f-pt">Pay type</label><select id="f-pt" name="pay_type"><option value="monthly"<?= selected('monthly', old('pay_type', $pay['pay_type'] ?? 'monthly')) ?>>Monthly salary</option><option value="hourly"<?= selected('hourly', old('pay_type', $pay['pay_type'] ?? 'monthly')) ?>>Hourly rate</option></select><?= error_for('pay_type') ?></div>
        <?= $in('pay_amount', 'Amount', old('pay_amount', $pay ? rtrim(rtrim(number_format((float) $pay['amount'], 2, '.', ''), '0'), '.') : ''), 'number', 'step="0.01" min="0" placeholder="e.g. 25000"') ?>
        <?= $in('pay_effective', 'Applies from', old('pay_effective', date('Y-m-01')), 'date') ?>
        <?php if ($id): ?><p class="field full small muted mb0">Salary history, allowances, deductions and grace time are in the <a href="<?= e(url('/hr/employees/'.$id.'?tab=salary')) ?>">Salary section</a>.</p><?php endif ?>
      </div></div>
    <?php endif ?>
    <?= $open('bank') ?>
      <div class="form-grid">
        <div class="field"><label for="f-bn">Bank name</label><input id="f-bn" type="text" name="bank_name" value="<?= e($v('bank_name')) ?>"><?= error_for('bank_name') ?></div>
        <div class="field"><label for="f-ifsc">IFSC / routing code</label><input id="f-ifsc" type="text" name="bank_ifsc" value="<?= e($v('bank_ifsc')) ?>" class="mono"><?= error_for('bank_ifsc') ?></div>
        <div class="field"><label for="f-acc">Account number</label><input id="f-acc" type="text" name="bank_account" value="" class="mono" autocomplete="off" placeholder="<?= e($masked['bank'] ?: 'Not set') ?>"><div class="hint"><?= $masked['bank'] ? 'Current: '.e($masked['bank']).'. Leave blank to keep it.' : 'Stored encrypted; shown masked afterwards.' ?></div><?php if ($masked['bank']): ?><label class="check xs mt"><input type="checkbox" name="clear_bank" value="1"> Remove saved account number</label><?php endif ?><?= error_for('bank_account') ?></div>
        <div class="field"><label for="f-tax">Tax ID (PAN / SSN)</label><input id="f-tax" type="text" name="tax_id" value="" class="mono" autocomplete="off" placeholder="<?= e($masked['tax'] ?: 'Not set') ?>"><div class="hint"><?= $masked['tax'] ? 'Current: '.e($masked['tax']).'. Leave blank to keep it.' : 'Stored encrypted; shown masked afterwards.' ?></div><?php if ($masked['tax']): ?><label class="check xs mt"><input type="checkbox" name="clear_tax" value="1"> Remove saved tax ID</label><?php endif ?><?= error_for('tax_id') ?></div>
      </div></div>
    <?php if ($acct): ?><?= $open('login') ?>
      <div class="form-grid">
        <div class="field"><label for="f-status">Status</label><select id="f-status" name="status"><option value="active"<?= selected('active', $u('status', 'active')) ?>>Active</option><option value="inactive"<?= selected('inactive', $u('status', 'active')) ?>>Inactive</option></select><div class="hint">Inactive people cannot sign in; their data is kept.</div></div>
        <?php if (!$locked): ?><?= $in('password', $id ? 'New password' : 'Password', '', 'password', 'autocomplete="new-password" minlength="'.(int) setting('security.password_min_length', 10).'"', $id ? 'Leave empty to keep the current one. A new one signs them out everywhere.' : 'Empty: an invitation link is emailed (valid 7 days).') ?><?php endif ?>
      </div></div>
    <?php endif ?>
    <?= $open('notes') ?>
      <div class="field"><label class="sr" for="f-notes">HR notes</label><textarea id="f-notes" name="notes" rows="3" placeholder="Visible to HR only"><?= e($v('notes')) ?></textarea><?= error_for('notes') ?></div></div>
  </div>
  <div class="hr-sticky"><span class="hr-sticky-note"><?= icon('shield', 'sm') ?> Every save is recorded in the audit log.</span><a class="btn ghost" href="<?= e(url('/hr/employees'.($id ? '/'.$id : ''))) ?>">Cancel</a><button class="btn primary"><?= icon('check', 'sm') ?> <?= $id ? 'Save changes' : 'Add employee' ?></button></div>
</form>
