<?php
/* OAuth consent: $p (client, redirect_uri, challenge, state, resource) or $error; $u (signed-in user), $self (this URL, for "Not you?") */
?>
<div class="mx-wrap"><?= partial('partials/auth_tools') ?>
  <div class="card mx-card">
    <div class="mx-brand"><span class="brand-logo"><img src="<?= e(asset('img/logo.svg')) ?>" alt=""></span><b><?= e(company_name()) ?></b></div>
    <?php if (!empty($error)): ?>
      <span class="mx-ic mx-warn"><?= icon('alert') ?></span>
      <h1>This connection did not work</h1><p class="muted"><?= e($error) ?></p>
      <a class="btn ghost" href="<?= e(url('/account/ai-apps')) ?>"><?= icon('arrow-left', 'sm') ?> AI apps</a>
    <?php else: $host = parse_url($p['redirect_uri'], PHP_URL_HOST); ?>
      <span class="mx-ic"><?= icon('link') ?></span>
      <h1><?= e($p['client']['name']) ?> wants to access Niyanta as <?= e($u['name']) ?></h1>
      <p class="muted">It will be able to <?= Modules\Mcp\Services\Mcp::writable() ? 'read everything you can see and, when you ask it, create and update tasks, log your time and add client notes' : 'read everything you can see' ?>, with exactly your permissions. Allow it only if you just added Niyanta in this app.</p>
      <dl class="mx-facts">
        <div><dt>Signed in as</dt><dd><b><?= e($u['name']) ?></b><span class="xs muted"><?= e($u['email']) ?></span></dd></div>
        <div><dt>App</dt><dd><b><?= e($p['client']['name']) ?></b><span class="xs muted">returns to <?= e($host) ?></span></dd></div>
        <div><dt>Workspace</dt><dd><span class="mono xs"><?= e(absolute_url('/')) ?></span></dd></div>
      </dl>
      <form method="post" action="<?= e(url('/oauth/authorize')) ?>" class="mx-actions"><?= csrf_field() ?>
        <?php foreach (['client_id' => $p['client']['client_id'], 'redirect_uri' => $p['redirect_uri'], 'response_type' => 'code', 'code_challenge' => $p['challenge'], 'code_challenge_method' => 'S256', 'state' => $p['state'], 'resource' => $p['resource']] as $k => $v): if ($v === null) { continue; } ?><input type="hidden" name="<?= $k ?>" value="<?= e((string) $v) ?>"><?php endforeach ?>
        <button class="btn primary" name="decision" value="allow"><?= icon('check', 'sm') ?> Allow</button>
        <button class="btn ghost" name="decision" value="deny">Deny</button></form>
      <p class="xs muted mb0">You can disconnect it any time under <a href="<?= e(url('/account/ai-apps')) ?>">My profile › AI apps</a>.</p>
      <form method="post" action="<?= e(url('/logout')) ?>" class="mx-out"><?= csrf_field() ?><input type="hidden" name="next" value="<?= e($self) ?>"><span class="small muted">Not you?</span> <button type="submit" class="mx-link small">Sign out</button></form>
    <?php endif ?>
  </div>
</div>
