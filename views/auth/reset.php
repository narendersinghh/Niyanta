<div class="auth"><?= partial('partials/auth_tools') ?><div class="auth-art"><div class="flex"><span class="brand-logo"><img src="<?= e(asset('img/logo.svg')) ?>" alt=""></span><b style="font-size:1.2rem"><?= e(app_name()) ?></b></div><?= illus('security-shield') ?><h2>Choose a strong new password.</h2></div>
<div class="auth-form"><form class="auth-box form" method="post" action="<?= e(url('/reset-password')) ?>"><?= csrf_field() ?><input type="hidden" name="token" value="<?= e($token) ?>">
<div><h1>Reset password</h1><p class="muted">Use at least <?= $min = max(8, (int) setting('security.password_min_length', 10)) ?> characters with letters and numbers.</p></div>
<div class="field"><label for="password">New password</label><input id="password" type="password" name="password" required minlength="<?= $min ?>" autocomplete="new-password"></div>
<div class="field"><label for="password2">Confirm password</label><input id="password2" type="password" name="password_confirmation" required autocomplete="new-password"></div>
<button class="btn primary">Update password</button></form></div></div>
