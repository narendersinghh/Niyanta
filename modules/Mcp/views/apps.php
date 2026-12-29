<?php
use Modules\Mcp\Services\Tokens;
/* My AI apps: $pats, $apps, $fresh (new token shown once), $on, $writable, $url */
$cmd = 'claude mcp add --transport http niyanta '.$url.' --header "Authorization: Bearer '.($fresh['token'] ?? '<your token>').'"';
$code = static fn (string $v, string $label): string => '<div class="mx-code"><code>'.e($v).'</code><button type="button" class="btn sm" data-copy="'.e($v).'" aria-label="'.e($label).'">'.icon('copy', 'sm').' Copy</button></div>';
?>
<?= partial('partials/page_head', ['title' => 'AI apps (MCP)', 'subtitle' => 'Use Niyanta from Claude, ChatGPT and other AI apps, with exactly your own access. Salary, payslips, bank details and tax or ID numbers are never shared with them.', 'crumbs' => [['My profile', '/account'], ['AI apps']]]) ?>
<?php if (!$on): ?><div class="alert warn"><?= icon('alert', 'sm') ?> Connecting AI apps is switched off in this workspace. Existing tokens and apps do not work until an administrator switches it on.</div><?php endif ?>
<?php if ($fresh): ?><section class="card mx-fresh mb" id="new-token"><div class="card-head"><div><h3>Your new token: <?= e($fresh['name']) ?></h3><p class="small muted mb0">Copy it now and keep it secret like a password: it is shown only once. Anyone with it can act as you.</p></div></div><?= $code($fresh['token'], 'Copy token') ?></section><?php endif ?>
<div class="grid g-side">
  <div class="stack">
    <section class="card">
      <div class="card-head"><div><h3>Connect an app</h3><p class="small muted mb0"><?= $writable ? 'Apps can read what you can see and, when you ask them, create and change what you may change here, such as tasks or your time.' : 'Apps can read what you can see. This workspace does not let them change anything.' ?></p></div></div>
      <p class="small mb0"><b>Server URL</b></p><?= $code($url, 'Copy server URL') ?>
      <ol class="mx-steps">
        <li><b>Claude (claude.ai, Claude Desktop, mobile):</b> Settings › Connectors › <i>Add custom connector</i>, paste the server URL and click <i>Connect</i>. Sign in to Niyanta and click <i>Allow</i>. No token needed.</li>
        <li><b>ChatGPT:</b> Settings › Apps &amp; Connectors › Advanced › turn on <i>Developer mode</i>, then <i>Create</i> a connector with the server URL and OAuth authentication, and allow it in Niyanta.</li>
        <li><b>Claude Code</b> (or Claude Desktop through a config file): create a token below, then run<?= $code($cmd, 'Copy command') ?></li>
        <li><b>Other MCP apps:</b> use the server URL with OAuth, or send the header <code>Authorization: Bearer &lt;token&gt;</code> (Streamable HTTP transport).</li>
      </ol>
    </section>
    <section class="card">
      <div class="card-head"><div><h3>Connected apps</h3><p class="small muted mb0">Apps you allowed with <i>Connect</i>. Disconnect one to sign it out immediately.</p></div></div>
      <?php if (!$apps): ?><p class="small muted mb0">No apps connected yet.</p><?php else: ?>
      <div class="table-wrap"><table class="table"><thead><tr><th>App</th><th><span class="sr">Actions</span></th></tr></thead><tbody>
      <?php foreach ($apps as $a): $host = parse_url((string) (json_decode((string) $a['redirect_uris'], true)[0] ?? ''), PHP_URL_HOST) ?: ''; ?><tr><td class="wrap"><b><?= e($a['client_name']) ?></b><span class="t-sub"><?php if ($host): ?><span class="mono"><?= e($host) ?></span> · <?php endif ?>Connected <?= e(fdate($a['created_at'])) ?> · <?= e($a['last_used_at'] ? 'used '.ago($a['last_used_at']) : 'never used') ?></span></td>
        <td class="right"><form method="post" action="<?= e(url('/account/ai-apps/apps/'.$a['id'].'/revoke')) ?>" data-confirm="Disconnect <?= e($a['client_name']) ?>?"><?= csrf_field() ?><button class="btn sm ghost">Disconnect</button></form></td></tr><?php endforeach ?>
      </tbody></table></div><?php endif ?>
    </section>
  </div>
  <div class="stack">
    <form class="card form" method="post" action="<?= e(url('/account/ai-apps/tokens')) ?>"><?= csrf_field() ?>
      <div class="card-head"><div><h3>Personal access tokens</h3><p class="small muted mb0">For apps without a sign-in button, such as Claude Code.</p></div></div>
      <div class="field"><label for="mx-name">Name</label><input id="mx-name" name="name" maxlength="100" required placeholder="Claude Code on my laptop"></div>
      <div class="field"><label for="mx-days">Expires after</label><select id="mx-days" name="days"><?php foreach (Tokens::EXPIRY as $d => $l): ?><option value="<?= e($d) ?>"<?= selected($d, '90') ?>><?= e($l) ?></option><?php endforeach ?></select></div>
      <div class="form-actions"><button class="btn primary"<?= $on ? '' : ' disabled' ?>><?= icon('key', 'sm') ?> Create token</button></div>
    </form>
    <section class="card">
      <h4>Your tokens</h4>
      <?php if (!$pats): ?><p class="small muted mb0">No tokens yet.</p><?php endif ?>
      <ul class="mx-list"><?php foreach ($pats as $t): ?><li><div class="grow"><b><?= e($t['name']) ?></b><div class="xs muted">Created <?= e(fdate($t['created_at'])) ?> · <?= e($t['last_used_at'] ? 'used '.ago($t['last_used_at']) : 'never used') ?> · <?= e($t['expires_at'] ? 'expires '.fdate($t['expires_at']) : 'no expiry') ?></div></div>
        <form method="post" action="<?= e(url('/account/ai-apps/tokens/'.$t['id'].'/revoke')) ?>" data-confirm="Revoke <?= e($t['name']) ?>? Apps using it stop working."><?= csrf_field() ?><button class="btn sm ghost">Revoke</button></form></li><?php endforeach ?></ul>
    </section>
  </div>
</div>
