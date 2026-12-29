<div class="auth"><?= partial('partials/auth_tools') ?><div class="auth-art"><div class="flex"><span class="brand-logo"><img src="<?= e(asset('img/logo.svg')) ?>" alt=""></span><b style="font-size:1.2rem"><?= e(app_name()) ?></b></div><?= illus('mail-envelope') ?><h2>We'll send you a secure reset link.</h2></div>
<div class="auth-form"><form class="auth-box form" method="post" action="<?= e(url('/forgot-password')) ?>"><?= csrf_field() ?>
<div><h1>Forgot password</h1><p class="muted">Enter your account email.</p></div>
<div class="field"><label for="email">Email</label><input id="email" type="email" name="email" required autofocus></div>
<button class="btn primary">Send reset link</button><a class="small muted center" href="<?= e(url('/login')) ?>">Back to sign in</a></form></div></div>
