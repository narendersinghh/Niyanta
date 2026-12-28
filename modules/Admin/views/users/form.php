<?php $id = $u['id']; $v = static fn (string $k, $d = '') => old($k, $u[$k] ?? $d); $err = errors(); $cls = static fn (string $k) => 'field'.(isset($err[$k]) ? ' has-error' : ''); ?>
<?php $hrLinks = $id ? ($hrLinks ?? []) : []; $workLabel = feature_on('payroll') && can('payroll.compensation.manage') ? 'Work & pay' : 'Work hours'; ?>
<?= partial('partials/page_head', ['title' => $id ? 'Edit '.$u['name'] : 'Add user', 'subtitle' => $id ? 'Update account, role and reporting line.' : 'Create an account. Leave the password empty to email an invitation link.', 'crumbs' => [['System'], ['Users', '/admin/users'], [$id ? 'Edit' : 'New']], 'actions' => isset($hrLinks['hr']) ? '<a class="btn ghost" href="'.e(url($hrLinks['hr'])).'">'.icon('id-card', 'sm').' HR profile</a>' : '']) ?>
<?php if ($hrLinks): ?><nav class="tabs mb" aria-label="Employee pages"><a class="active" aria-current="page" href="<?= e(url('/admin/users/'.$id.'/edit')) ?>"><?= icon('settings', 'sm') ?> Account, role &amp; manager</a><?php if (isset($hrLinks['hr'])): ?><a href="<?= e(url($hrLinks['hr'])) ?>"><?= icon('id-card', 'sm') ?> HR profile</a><a href="<?= e(url($hrLinks['work'])) ?>"><?= icon('clock', 'sm') ?> <?= e($workLabel) ?></a><?php endif ?><?php if (isset($hrLinks['view'])): ?><a href="<?= e(url($hrLinks['view'])) ?>"><?= icon('user', 'sm') ?> View profile</a><?php endif ?></nav><?php endif ?>
<form method="post" action="<?= e(url($id ? '/admin/users/'.$id : '/admin/users')) ?>"><?= csrf_field() ?>
  <div class="form-split">
  <div class="set-form">
    <section class="card set-card"><header class="set-card-head"><h3>Account</h3><p>Name, sign-in email and access level.</p></header>
      <div class="form-grid">
        <div class="<?= $cls('name') ?>"><label for="u-name">Full name *</label><input id="u-name" name="name" value="<?= e($v('name')) ?>" required autocomplete="off"><?= error_for('name') ?></div>
        <div class="<?= $cls('email') ?>"><label for="u-email">Email *</label><input id="u-email" type="email" name="email" value="<?= e($v('email')) ?>" required autocomplete="off"><?= error_for('email') ?></div>
        <div class="<?= $cls('phone') ?>"><label for="u-phone">Contact number</label><input id="u-phone" type="tel" name="phone" value="<?= e($v('phone')) ?>"><?= error_for('phone') ?></div>
        <div class="<?= $cls('whatsapp') ?>"><label for="u-wa">WhatsApp number</label><input id="u-wa" type="tel" name="whatsapp" value="<?= e($v('whatsapp')) ?>" placeholder="Same as contact number"><?= error_for('whatsapp') ?></div>
        <?php $has = array_map('intval', (array) old('roles', $has)); ?><div class="<?= $cls('roles') ?>"><label id="u-roles">Roles *</label><input type="hidden" name="roles[]" value="0">
          <div class="rf" data-roles role="group" aria-labelledby="u-roles"><?php foreach ($roles as $rid => $rn): $on = in_array((int) $rid, $has, true); ?><span class="rf-chip" data-role="<?= (int) $rid ?>"<?= $on ? '' : ' hidden' ?>><input type="hidden" name="roles[]" value="<?= (int) $rid ?>"<?= $on ? '' : ' disabled' ?>><?= e($rn) ?><button type="button" data-role-off aria-label="Remove <?= e($rn) ?>"><?= icon('x', 'sm') ?></button></span><?php endforeach ?><span class="rf-none" hidden>No role yet</span>
            <details class="dd rf-add"><summary aria-label="Add a role" title="Add a role"><?= icon('plus', 'sm') ?></summary><div class="dd-menu"><?php foreach ($roles as $rid => $rn): ?><button type="button" data-role-on="<?= (int) $rid ?>"<?= in_array((int) $rid, $has, true) ? ' hidden' : '' ?>><?= e($rn) ?></button><?php endforeach ?></div></details></div>
          <?= error_for('roles') ?></div>
        <div class="field"><label for="u-status">Status</label><select id="u-status" name="status"><option value="active"<?= selected('active', $v('status')) ?>>Active</option><option value="inactive"<?= selected('inactive', $v('status')) ?>>Inactive</option></select><div class="hint">Inactive users cannot sign in; their data is kept.</div></div>
        <div class="<?= $cls('password') ?>"><label for="u-pass"><?= $id ? 'New password' : 'Password' ?></label><input id="u-pass" type="password" name="password" autocomplete="new-password" minlength="<?= (int) setting('security.password_min_length', 10) ?>"><div class="hint"><?= $id ? 'Leave blank to keep the current password. Changing it signs the user out everywhere.' : 'Leave blank to email an invitation link (valid 7 days).' ?></div><?= error_for('password') ?></div>
      </div></section>
    <section class="card set-card"><header class="set-card-head"><h3>Work details</h3><p>Used by HR, approvals and reports.</p></header>
      <div class="form-grid">
        <div class="<?= $cls('employee_code') ?>"><label for="u-code">Employee code</label><input id="u-code" name="employee_code" value="<?= e($v('employee_code')) ?>"><?= error_for('employee_code') ?></div>
        <div class="field"><label for="u-joined">Joined on</label><input id="u-joined" type="date" name="joined_on" value="<?= e($v('joined_on')) ?>"></div>
        <div class="field"><label for="u-desig">Designation</label><input id="u-desig" name="designation" value="<?= e($v('designation')) ?>" placeholder="e.g. UI/UX Designer"></div>
        <div class="field"><label for="u-dept">Department</label><input id="u-dept" name="department" value="<?= e($v('department')) ?>" placeholder="e.g. Design"></div>
        <div class="field full"><label for="u-mgr">Reporting manager</label><select id="u-mgr" name="manager_id"><option value="">None</option><?php foreach ($managers as $mid => $mn): if ((int) $mid === (int) $id) { continue; } ?><option value="<?= $mid ?>"<?= selected($mid, $v('manager_id')) ?>><?= e($mn) ?></option><?php endforeach ?></select><?php if ($apr = \Modules\Admin\Services\SettingsSchema::join([feature_on('leave') ? 'leave' : null, feature_on('attendance') ? 'timesheets' : null, feature_on('work_reports') ? 'work reports' : null])): ?><div class="hint">Managers approve <?= e($apr) ?> of their direct reports.</div><?php endif ?></div>
      </div></section>
  </div>
  <aside class="side">
    <div class="card soft-lav" style="border:0"><?= illus('security-shield') ?><h4 class="mt">Roles at a glance</h4>
      <ul class="steps-list small"><li><b>Super Admin</b> controls everything, including settings.</li><li><b>Manager</b> runs <?= e(\Modules\Admin\Services\SettingsSchema::join([feature_on('clients') ? 'clients' : null, feature_on('projects') ? 'projects' : null, 'approvals'])) ?>.</li><li><b>HR</b> handles <?= e(\Modules\Admin\Services\SettingsSchema::join(['people', feature_on('leave') ? 'leave' : null, feature_on('payroll') ? 'payroll' : null])) ?>.</li><li><b>Employee</b> works on <?= feature_on('projects') ? 'assigned tasks' : 'their own work' ?>.</li></ul>
      <?php if ((user()['role_slug'] ?? '') === 'super_admin'): ?><a class="btn ghost sm mt" href="<?= e(url('/admin/roles')) ?>"><?= icon('key', 'sm') ?> Fine-tune permissions</a><?php endif ?></div>
  </aside>
  </div>
  <div class="save-bar"><span class="sb-note"><?= icon('shield', 'sm') ?> Changes are audit-logged</span><span class="sb-sub"></span><a class="btn ghost" href="<?= e(url('/admin/users')) ?>">Cancel</a><button class="btn primary"><?= icon('check', 'sm') ?> <?= $id ? 'Save changes' : 'Create user' ?></button></div>
</form>
