<?php
/* Layout of the client's private page: no menu, no sign-in, no app scripts. Light or dark follows the device. */
$font = (string) setting('appearance.font_family', 'Plus Jakarta Sans');
$primary = preg_match('/^#[0-9a-f]{6}$/i', (string) setting('appearance.primary_color')) ? (string) setting('appearance.primary_color') : '';
$fav = setting('branding.favicon'); $logo = company_logo_url();
?><!doctype html>
<html lang="en" data-theme="light">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive"><meta name="referrer" content="no-referrer">
<title><?= e($title.' · '.company_name()) ?></title>
<link rel="icon" href="<?= e($fav ? url('assets/uploads/branding/'.basename((string) $fav)) : asset('img/favicon.svg')) ?>">
<?php if ($font && !in_array($font, ['system-ui', 'System'], true)): ?><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=<?= e(str_replace(' ', '+', $font)) ?>:wght@400;500;600;700;800&display=swap"><?php endif ?>
<?php foreach (['css/app.css', 'css/projects.css', 'css/files.css', 'css/portal.css'] as $s): ?><link rel="stylesheet" href="<?= e(asset($s)) ?>"><?php endforeach ?>
<style>:root{<?= $primary ? '--primary:'.e($primary).';' : '' ?>--font:"<?= e(preg_replace('/[^\w ]/', '', $font)) ?>",system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}</style>
<script nonce="<?= e(nonce()) ?>">(function(){var m=matchMedia('(prefers-color-scheme: dark)'),f=function(){document.documentElement.dataset.theme=m.matches?'dark':'light'};f();m.addEventListener('change',f)})();</script>
<?php foreach ($scripts ?? [] as $s): ?><script src="<?= e(asset($s)) ?>" defer></script><?php endforeach ?>
</head>
<body class="cp">
<header class="cp-top"><div class="cp-w"><?php if ($logo): ?><img class="cp-logo" src="<?= e($logo) ?>" alt=""><?php else: ?><span class="cp-mark" aria-hidden="true"><?= e(mb_strtoupper(mb_substr(company_name(), 0, 1))) ?></span><?php endif ?><b><?= e(company_name()) ?></b></div></header>
<main class="cp-w"><?= $content ?></main>
</body>
</html>
