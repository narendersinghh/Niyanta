<?php $id = (int) $emp['id']; $on = $emp['status'] === 'active'; $lockedNow = $emp['locked_until'] && strtotime($emp['locked_until']) > time();
$act = static fn (string $to, string $ic, string $label, string $hint, string $btn, string $confirm = '', string $cls = 'ghost'): string => '<div class="list-item"><div class="grow"><b class="small">'.e($label).'</b><div class="meta">'.e($hint).'</div></div><form method="post" action="'.e(url('/admin/users/'.$id.$to)).'"'.($confirm ? ' data-confirm="'.e($confirm).'"' : '').'>'.csrf_field().'<button class="btn sm '.$cls.'">'.icon($ic, 'sm').' '.e($btn).'</button></form></div>'; ?>
<div class="grid g2" data-fill="no">
  <div class="card">
    <div class="card-head"><h3><?= icon('lock') ?> Login</h3><?php if (can('hr.employees.manage')): ?><a class="btn sm ghost" href="<?= e(url('/hr/employees/'.$id.'/edit#login')) ?>"><?= icon('edit', 'sm') ?> Edit</a><?php endif ?></div>
    <dl class="kv">
      <dt>Status</dt><dd><?= badge($emp['status']) ?><?= $lockedNow ? ' <span class="pill pill-red">Locked</span>' : '' ?></dd>
      <dt>Sign-in email</dt><dd><?= e($emp['email']) ?></dd>
      <dt>Role</dt><dd><?= e(\Core\Gate::roleNames($emp)) ?></dd>
      <dt>Last sign-in</dt><dd><?= $emp['last_login_at'] ? e(fdatetime($emp['last_login_at'])) : '<span class="muted">Never signed in</span>' ?></dd>
      <dt>Account since</dt><dd><?= e(fdate($emp['created_at'])) ?></dd>
    </dl>
  </div>
  <div class="card">
    <div class="card-head"><h3><?= icon('shield') ?> Access</h3></div>
    <div class="list">
      <?php if ((int) $emp['failed_logins'] || $emp['locked_until']): ?><?= $act('/unlock', 'key', 'Unlock sign-in', 'After too many wrong passwords.', 'Unlock') ?><?php endif ?>
      <?= $act('/sessions', 'log-out', 'Sign out everywhere', 'Ends every open session, the desktop app too.', 'Sign out', 'Sign '.$emp['name'].' out on every device?') ?>
      <?= $act('/status', $on ? 'lock' : 'check', $on ? 'Deactivate this account' : 'Activate this account', $on ? 'They can no longer sign in; their data is kept.' : 'They can sign in again.', $on ? 'Deactivate' : 'Activate', $on ? 'Deactivate '.$emp['name'].'? They are signed out and can no longer sign in.' : 'Activate '.$emp['name'].'?', $on ? 'danger' : 'primary') ?>
    </div>
  </div>
</div>
