<?php
/* Super Admin: every active personal token and connected app. $pats, $apps, $on, $writable, $url */
?>
<?= partial('partials/page_head', ['title' => 'AI apps (MCP)', 'subtitle' => 'Personal tokens and connected AI apps of everyone in the workspace. Each acts with its owner\'s permissions.', 'crumbs' => [['System'], ['AI apps (MCP)']], 'actions' => '<a class="btn ghost" href="'.e(url('/admin/settings/users')).'">'.icon('settings', 'sm').' Settings</a>']) ?>
<div class="alert <?= $on ? 'info' : 'warn' ?>"><?= icon($on ? 'info' : 'alert', 'sm') ?> <span>The MCP server at <span class="mono"><?= e($url) ?></span> is <?= $on ? 'on, '.($writable ? 'read and write' : 'read only') : 'switched off' ?>. Change it under Settings › Users &amp; security.</span></div>
<section class="card mb">
  <div class="card-head"><h3>Connected apps (<?= count($apps) ?>)</h3></div>
  <?php if (!$apps): ?><p class="small muted mb0">No apps connected.</p><?php else: ?>
  <div class="table-wrap"><table class="table"><thead><tr><th>Person</th><th>App</th><th>Connected</th><th>Last used</th><th></th></tr></thead><tbody>
  <?php foreach ($apps as $a): ?><tr><td><b><?= e($a['user_name']) ?></b><div class="xs muted"><?= e($a['email']) ?></div></td><td><?= e($a['client_name']) ?></td><td><?= e(fdate($a['created_at'])) ?></td><td><?= e($a['last_used_at'] ? ago($a['last_used_at']) : 'Never') ?></td>
    <td class="right"><form method="post" action="<?= e(url('/admin/ai-apps/apps/'.$a['id'].'/revoke')) ?>" data-confirm="Disconnect <?= e($a['client_name']) ?> for <?= e($a['user_name']) ?>?"><?= csrf_field() ?><button class="btn sm ghost">Disconnect</button></form></td></tr><?php endforeach ?>
  </tbody></table></div><?php endif ?>
</section>
<section class="card">
  <div class="card-head"><h3>Personal access tokens (<?= count($pats) ?>)</h3></div>
  <?php if (!$pats): ?><p class="small muted mb0">No active tokens.</p><?php else: ?>
  <div class="table-wrap"><table class="table"><thead><tr><th>Person</th><th>Token</th><th>Created</th><th>Last used</th><th>Expires</th><th></th></tr></thead><tbody>
  <?php foreach ($pats as $t): ?><tr><td><b><?= e($t['user_name']) ?></b><div class="xs muted"><?= e($t['email']) ?></div></td><td><?= e($t['name']) ?></td><td><?= e(fdate($t['created_at'])) ?></td><td><?= e($t['last_used_at'] ? ago($t['last_used_at']) : 'Never') ?><?php if ($t['last_ip']): ?><div class="xs muted mono"><?= e($t['last_ip']) ?></div><?php endif ?></td><td><?= e($t['expires_at'] ? fdate($t['expires_at']) : 'Never') ?></td>
    <td class="right"><form method="post" action="<?= e(url('/admin/ai-apps/tokens/'.$t['id'].'/revoke')) ?>" data-confirm="Revoke <?= e($t['name']) ?> of <?= e($t['user_name']) ?>?"><?= csrf_field() ?><button class="btn sm ghost">Revoke</button></form></td></tr><?php endforeach ?>
  </tbody></table></div><?php endif ?>
</section>
