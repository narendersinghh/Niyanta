<?php
use Modules\Admin\Controllers\AuditController;
$colorFor = static fn (string $a) => match (true) { str_starts_with($a, 'auth.failed'), str_starts_with($a, 'access.denied'), str_ends_with($a, 'delete'), str_contains($a, 'failed') => 'red', str_starts_with($a, 'auth.') => 'sky', str_starts_with($a, 'settings.'), str_starts_with($a, 'security.') => 'lav', str_starts_with($a, 'backup.'), str_starts_with($a, 'update.') => 'mint', str_ends_with($a, 'create') => 'lemon', default => 'gray' };
$hasFilter = (bool) array_filter(array_diff_key($f, ['kind' => 1]));
$kt = static fn (string $k, string $label, string $hint) => '<a class="'.($f['kind'] === $k ? 'active' : '').'" href="'.e(url('/admin/audit').query_merge(['kind' => $k === 'important' ? null : $k, 'page' => null])).'" title="'.e($hint).'">'.e($label).'</a>';
?>
<?= partial('partials/page_head', ['title' => 'Audit log', 'subtitle' => 'Who did what, when and from where. '.(($ad = (int) (setting('retention.audit_days') ?? setting('security.audit_retention_days', 365))) ? 'Entries older than '.$ad.' days are pruned nightly (Settings › Storage & clean-up).' : 'Entries are kept forever (Settings › Storage & clean-up).'), 'crumbs' => [['System'], ['Audit log']],
  'actions' => '<a class="btn ghost" href="'.e(url('/admin/audit').query_merge(['export' => 'csv', 'page' => null])).'">'.icon('download', 'sm').' Export CSV</a>']) ?>
<?= partial('admin::audit/_tabs', ['active' => 'activity']) ?>
<div class="grid g4 mb">
  <div class="tile dark"><span class="tile-ic"><?= icon('history') ?></span><div><div class="num"><?= number_format((int) $p['total']) ?></div><div class="lbl"><?= $hasFilter ? 'Matching entries' : 'Total entries' ?></div></div></div>
  <div class="tile bg-lav"><span class="tile-ic"><?= icon('activity') ?></span><div><div class="num"><?= (int) $today ?></div><div class="lbl">Events today</div></div></div>
  <div class="tile bg-mint"><span class="tile-ic"><?= icon('log-in') ?></span><div><div class="num"><?= (int) ($week['auth.login'] ?? 0) ?></div><div class="lbl">Sign-ins (7 days)</div></div></div>
  <div class="tile bg-peach"><span class="tile-ic"><?= icon('shield') ?></span><div><div class="num"><?= (int) ($week['auth.failed'] ?? 0) + (int) ($week['access.denied'] ?? 0) ?></div><div class="lbl">Failed sign-ins & denials (7 days)</div></div></div>
</div>
<nav class="tabs mb" aria-label="Activity type"><?= $kt('important', 'Important', 'What people did: records created, changed or deleted, approvals, leave, payroll, settings, users and roles, clock in and out, manual time') ?><?= $kt('other', 'Other', 'Background and tracking: timers, pauses and breaks, sign-ins, desktop app, backups, updates, scheduled jobs, connection and system issues') ?><?= $kt('all', 'All', 'Everything') ?></nav>
<div class="card">
  <form class="filters" method="get"><?php if ($f['kind'] !== 'important'): ?><input type="hidden" name="kind" value="<?= e($f['kind']) ?>"><?php endif ?>
    <select name="user" aria-label="User"><option value="">All users</option><?php foreach ($users as $id => $n): ?><option value="<?= (int) $id ?>"<?= selected($id, $f['user'] ?: '') ?>><?= e($n) ?></option><?php endforeach ?></select>
    <input type="text" name="action" list="audit-prefixes" value="<?= e($f['action']) ?>" placeholder="Action starts with… (e.g. auth.)" aria-label="Action prefix"><datalist id="audit-prefixes"><?php foreach ($prefixes as $px): ?><option value="<?= e($px) ?>."><?php endforeach ?></datalist>
    <select name="entity" aria-label="Entity"><option value="">Any entity</option><?php foreach ($entities as $en): ?><option<?= selected($en, $f['entity']) ?>><?= e($en) ?></option><?php endforeach ?></select>
    <input type="date" name="from" value="<?= e($f['from']) ?>" aria-label="From date"><input type="date" name="to" value="<?= e($f['to']) ?>" aria-label="To date">
    <button class="btn sm primary"><?= icon('filter', 'sm') ?> Filter</button><?php if ($hasFilter): ?><a class="btn sm ghost" href="<?= e(url('/admin/audit').($f['kind'] !== 'important' ? '?kind='.$f['kind'] : '')) ?>"><?= icon('x', 'sm') ?> Clear</a><?php endif ?>
  </form>
  <?php if (!$p['items']): ?><?= empty_state('No audit entries', $hasFilter ? 'Nothing matches these filters.' : 'Activity will appear here.', 'security-shield') ?><?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Action</th><th>User</th><th>Details</th><th>When</th></tr></thead>
    <tbody><?php foreach ($p['items'] as $a): $meta = AuditController::meta($a['meta']); ?><tr>
      <td class="nowrap"><span class="pill pill-<?= $colorFor($a['action']) ?> act"><?= e($a['action']) ?></span><span class="t-sub"><?= $a['entity_type'] ? e($a['entity_type']).($a['entity_id'] ? ' #'.(int) $a['entity_id'] : '') : '-' ?></span></td>
      <td><?php if ($a['user_name']): ?><div class="flex"><?= avatar($a['user_name'], null, 'sm') ?><div><div class="small b"><?= e($a['user_name']) ?></div><span class="t-sub"><?= e($a['user_email']) ?><?php if ($a['ip'] ?? ''): ?> · <span class="mono" title="<?= e($a['user_agent'] ?? '') ?>"><?= e($a['ip'] ?? '') ?></span><?php endif ?></span></div></div><?php else: ?><span class="muted small"><?= $a['user_id'] ? 'User #'.(int) $a['user_id'] : 'System' ?></span><?php if ($a['ip'] ?? ''): ?><span class="t-sub mono" title="<?= e($a['user_agent'] ?? '') ?>"><?= e($a['ip'] ?? '') ?></span><?php endif ?><?php endif ?></td>
      <td class="wrap"><?php if ($meta): ?><div class="meta-kv"><?php foreach (array_slice($meta, 0, 6, true) as $k => $v): ?><span title="<?= e($k.': '.$v) ?>"><i><?= e($k) ?></i><?= e(str_limit($v, 60)) ?></span><?php endforeach ?><?= count($meta) > 6 ? '<span>+'.(count($meta) - 6).'</span>' : '' ?></div><?php else: ?><span class="muted">-</span><?php endif ?></td>
      <td class="nowrap small"><?= e(fdatetime($a['created_at'])) ?><span class="t-sub"><?= e(ago($a['created_at'])) ?></span></td>
    </tr><?php endforeach ?></tbody>
  </table></div>
  <?= pager($p) ?><?php endif ?>
</div>
