<?php
/* Settings › Meeting notes: how to create the company's Google sign-in, with the exact redirect URL to copy. */
use Modules\Meetings\Services\Google;
$uri = Google::redirectUri(); $ok = Google::configured();
$n = $ok ? (int) \Core\DB::value("SELECT COUNT(*) FROM meeting_google WHERE state='ok'") : 0;
$a = static fn (string $u, string $t) => '<a href="'.e($u).'" target="_blank" rel="noopener noreferrer">'.e($t).'</a>';
?>
<div class="card info-card" id="google-setup"><span class="ic-chip" style="--c:var(--sky)"><?= icon('calendar') ?></span><div class="grow"><h4>Set up Google Calendar <?= $ok ? '<span class="pill pill-mint">Saved</span>' : '' ?></h4>
  <?php if ($ok): ?><p class="small muted"><?= $n === 1 ? '1 member has' : $n.' members have' ?> connected a calendar. Everyone connects their own under Meetings or My account.</p><?php endif ?>
  <details<?= $ok ? '' : ' open' ?>><summary class="small"><b>Steps, about 5 minutes</b></summary>
  <ol class="steps-list">
    <li>Open <?= $a('https://console.cloud.google.com/projectcreate', 'Google Cloud') ?>, create a project and <?= $a('https://console.cloud.google.com/apis/library/calendar-json.googleapis.com', 'enable the Google Calendar API') ?>.</li>
    <li>Open <?= $a('https://console.cloud.google.com/auth/overview', 'Google Auth Platform') ?> and fill in the app name. Audience: <b>Internal</b> if your team uses Google Workspace, otherwise <b>External</b>, then press <b>Publish app</b>. In testing mode Google disconnects everyone after 7 days.</li>
    <li>Under Clients create a client of the type <b>Web application</b> and add this redirect URL:<br><code><?= e($uri) ?></code> <button type="button" class="btn icon sm ghost" data-copy="<?= e($uri) ?>" title="Copy redirect URL" aria-label="Copy redirect URL"><?= icon('copy', 'sm') ?></button></li>
    <li>Copy the client ID and client secret into the two fields above and save.</li>
  </ol>
  <p class="xs muted mb0">For an External app Google may show "Google hasn't verified this app" until you verify it. Members can go on through Advanced.</p></details>
  <?php if (!str_starts_with($uri, 'https://')): ?><p class="xs mb0"><?= icon('alert', 'sm') ?> Google only accepts redirect URLs with https.</p><?php endif ?>
</div></div>
