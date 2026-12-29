<?php
$line = '* * * * * '.$php.' '.$path.' >/dev/null 2>&1';
$state = ['healthy' => ['mint', 'Healthy', 'check-circle'], 'stale' => ['peach', 'Stale', 'alert'], 'never' => ['lemon', 'Never ran', 'alert']][$health['state']];
?>
<div class="set-shell">
<?= partial('admin::settings/_nav', ['tabs' => $tabs, 'tab' => 'cron']) ?>
<div class="set-main">
<?= partial('admin::settings/_head', ['tabs' => $tabs, 'tab' => 'cron', 'actions' => '<form method="post" action="'.e(url('/admin/cron/run')).'">'.csrf_field().'<button class="btn primary">'.icon('play', 'sm').' Run all due jobs</button></form>']) ?>
  <div class="grid g4 mini-stats">
    <div class="tile bg-<?= $state[0] ?>"><span class="tile-ic"><?= icon($state[2]) ?></span><div><div class="num" style="font-size:1.6rem"><?= e($state[1]) ?></div><div class="lbl">Last run <?= $health['heartbeat'] ? e(ago($health['heartbeat'])) : '-' ?></div></div></div>
    <div class="tile dark"><span class="tile-ic"><?= icon('list') ?></span><div><div class="num"><?= count($jobs) ?></div><div class="lbl">Automatic jobs</div></div></div>
    <div class="tile bg-<?= $failed24 ? 'pink' : 'sky' ?>"><span class="tile-ic"><?= icon('activity') ?></span><div><div class="num"><?= (int) $failed24 ?></div><div class="lbl">Failed runs (24 h)</div></div></div>
    <div class="tile bg-lav"><span class="tile-ic"><?= icon('lock') ?></span><div><div class="num" style="font-size:1.6rem">On</div><div class="lbl">Never run twice at once</div></div></div>
  </div>
  <div class="alert ok"><?= icon('check-circle', 'sm') ?><div><b>Jobs run by themselves.</b> No set-up is needed. <details class="hint-more"><summary>More</summary> Due jobs run in the background after someone opens a page, at most once a minute, so pages stay fast. To run them at quiet hours too, add the system cron at the bottom of this page.</details></div></div>
  <div class="card"><div class="card-head"><h3>Scheduled jobs</h3></div>
    <div class="table-wrap"><table class="table"><thead><tr><th>Job</th><th>Last run</th><th>Status</th><th><span class="sr">Actions</span></th></tr></thead><tbody>
    <?php foreach ($jobs as $name => $j): $l = $j['last']; ?><tr>
      <td class="nowrap"><span class="b mono small"><?= e($name) ?></span><span class="t-sub"><?= e($j['schedule']) ?></span></td>
      <td class="small"><?= $l && $l['last_run_at'] ? e(fdatetime($l['last_run_at'])).' <span class="xs muted">· '.e(ago($l['last_run_at'])).'</span>' : '<span class="muted">Never</span>' ?><?php if ($l['last_output'] ?? ''): ?><span class="t-sub truncate" style="max-width:260px" title="<?= e($l['last_output'] ?? '') ?>"><?= e($l['last_output'] ?? '') ?></span><?php endif ?></td>
      <td><?= $l ? badge($l['last_status']) : badge('draft', 'Waiting') ?></td>
      <td class="actions"><form method="post" action="<?= e(url('/admin/cron/run')) ?>"><?= csrf_field() ?><input type="hidden" name="job" value="<?= e($name) ?>"><button class="btn sm soft"><?= icon('play', 'sm') ?> Run now</button></form></td>
    </tr><?php endforeach ?></tbody></table></div></div>
  <div class="card"><div class="card-head"><h3>Recent runs</h3>
    <form method="get" class="filters" style="margin:0"><select name="job" data-autosubmit aria-label="Filter by job"><option value="">All jobs</option><?php foreach (array_keys($jobs) as $n): ?><option value="<?= e($n) ?>"<?= selected($n, $jobFilter) ?>><?= e($n) ?></option><?php endforeach ?></select></form></div>
    <?php if (!$logs['items']): ?><?= empty_state('No runs recorded yet', 'Runs appear here once cron starts.', 'clock-worker') ?><?php else: ?>
    <div class="table-wrap"><table class="table"><thead><tr><th>Run</th><th>Output</th><th>Status</th></tr></thead><tbody>
    <?php foreach ($logs['items'] as $r): ?><tr><td class="nowrap"><span class="mono small b"><?= e($r['job']) ?></span><span class="t-sub"><?= e(fdatetime($r['ran_at'])) ?> · <?= number_format((int) $r['duration_ms']) ?> ms</span></td><td class="xs muted wrap" style="max-width:340px;overflow-wrap:anywhere"><?= e(str_limit($r['output'], 200)) ?></td><td><?= badge($r['status']) ?></td></tr><?php endforeach ?>
    </tbody></table></div><?= pager($logs) ?><?php endif ?></div>
  <div class="grid g2">
    <div class="card"><div class="card-head"><h3>Web cron fallback</h3><?= $webOn ? badge('active', 'Enabled') : badge('inactive', 'Disabled') ?></div>
      <p class="small muted">No crontab? Ask a free uptime/cron service to request this secret URL every 1–5 minutes. Requests are rate-limited and share the same lock.</p>
      <?php if ($webUrl): ?><div class="codebox"><code><?= e($webUrl) ?></code><button class="btn sm" data-copy="<?= e($webUrl) ?>"><?= icon('copy', 'sm') ?> Copy</button></div><?php endif ?>
      <form method="post" action="<?= e(url('/admin/cron/token')) ?>" data-confirm="Generate a new URL? The current URL stops working immediately." class="mt"><?= csrf_field() ?><button class="btn ghost sm"><?= icon('refresh', 'sm') ?> Regenerate secret URL</button></form></div>
    <?= partial('admin::settings/_form', ['tab' => 'cron', 'fields' => $fields, 'title' => 'Web cron access', 'bar' => false]) ?>
  </div>
  <details class="card fold"><summary><h3>System cron</h3><span class="small muted">Optional, runs jobs also when nobody uses Niyanta</span><?= icon('chevron-down', 'sm') ?></summary><div class="mt"><p class="small muted">Add this single line to your crontab (runs every minute; every 5 minutes also works):</p>
    <div class="codebox"><code><?= e($line) ?></code><button class="btn sm" data-copy="<?= e($line) ?>"><?= icon('copy', 'sm') ?> Copy</button></div>
    <div class="grid g2 mt"><div><h4>cPanel</h4><ol class="steps-list small prose"><li>Open <b>Advanced → Cron Jobs</b>.</li><li>Common settings: <b>Once Per Minute</b> (<code>* * * * *</code>).</li><li>Command: <code><?= e($php.' '.$path) ?></code></li><li>Click <b>Add New Cron Job</b> and check this page after a minute.</li></ol></div>
      <div><h4>Plesk / VPS</h4><ol class="steps-list small prose"><li>Plesk: <b>Scheduled Tasks → Add Task → Run a PHP script</b>.</li><li>VPS: run <code>crontab -e</code> as the web user and paste the line.</li><li>If your host uses a different PHP path, run <code>which php</code> to find it.</li></ol></div></div></div></details>
</div>
</div>
