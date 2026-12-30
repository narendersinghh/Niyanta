<?php
use Modules\Crm\Services\Portal;
/* The client's private page: the form, their requests, their folders. Only what Portal returns may be shown here. */
$pickFolders = array_filter($folders, static fn ($d) => !$d['is_inbox'] && isset($projects[$d['project_id']]));
$groups = []; foreach ($pickFolders as $d) { $groups[$d['project_id']][] = $d; }
$tones = ['new' => ['Received', 'sky'], 'accepted' => ['In progress', 'peach'], 'done' => ['Done', 'mint'], 'declined' => ['Declined', 'gray']];
$err = static fn (string $k) => isset($errors[$k]) ? '<div class="field-error" role="alert">'.e($errors[$k]).'</div>' : '';
$rows = array_filter($folders, static fn ($d) => $d['n'] > 0 || !$d['is_inbox']);
?>
<div class="cp-hello"><h1>Hello, <?= e($c['name']) ?></h1><p class="muted">Send us requests, photos, videos and files here. No account needed.</p></div>
<?php if ($sent): ?><div class="alert ok" id="sent" role="status"><?= icon('check-circle') ?><div><b>Thank you, we have it.</b> You can follow it below.</div></div><?php endif ?>
<?php if ($errors): ?><div class="alert error" role="alert"><?= icon('alert') ?><div><?php foreach ($errors as $m): ?><div><?= e($m) ?></div><?php endforeach ?></div></div><?php endif ?>
<section class="card" id="send">
  <h2>New request</h2>
  <form class="form" method="post" action="<?= e(url($base)) ?>" enctype="multipart/form-data" data-portal="<?= e(url($base)) ?>" data-max="<?= (int) $max ?>" data-ext="<?= e(implode(',', \Core\Storage::PROJECT)) ?>">
    <input type="hidden" name="once" value="<?= e(bin2hex(random_bytes(8))) ?>">
    <?php if ($projects): ?>
    <div class="field"><label for="cp-p">Project</label><select id="cp-p" name="project_id" required><?php if ($project === null): ?><option value="">Choose…</option><?php endif ?><?php foreach ($projects as $k => $l): ?><option value="<?= (int) $k ?>"<?= selected($k, $project ?? '') ?>><?= e($l) ?></option><?php endforeach ?><option value="0"<?= $project === 0 ? ' selected' : '' ?>>Something new</option></select><?= $err('project_id') ?></div>
    <?php endif ?>
    <div class="field"><label for="cp-t">What do you need?</label><textarea id="cp-t" name="text" rows="5" maxlength="<?= Portal::TEXT ?>" placeholder="Tell us in your own words"><?= e($text) ?></textarea><?= $err('text') ?></div>
    <div class="field"><span class="cp-lbl">Photos, videos or files</span>
      <label class="dropzone"><?= icon('camera', 'lg') ?><span class="b">Add photos, videos or files</span><span class="xs muted">Several at once is fine · up to <?= e(size_text($max)) ?> each</span><input type="file" name="files[]" multiple></label>
      <div class="up-list" data-up-list hidden></div><?= $err('file') ?></div>
    <?php if ($groups): ?>
    <div class="field" data-folder-field><label for="cp-f">Put the files in <span class="muted">(optional)</span></label><select id="cp-f" name="folder_id"><option value="0">No special folder</option><?php foreach ($groups as $pid => $list): ?><optgroup label="<?= e($projects[$pid]) ?>" data-project="<?= (int) $pid ?>"><?php foreach ($list as $d): ?><option value="<?= (int) $d['id'] ?>"<?= selected($d['id'], $folder) ?>><?= e($d['name']) ?></option><?php endforeach ?></optgroup><?php endforeach ?></select><?= $err('folder_id') ?></div>
    <?php endif ?>
    <p class="field-error" data-portal-error role="alert" hidden></p>
    <button class="btn primary cp-send"><?= icon('send', 'sm') ?> <span>Send</span></button>
  </form>
</section>
<?php if ($requests): ?>
<section class="card" id="requests">
  <h2>Your requests</h2>
  <div class="cp-reqs"><?php foreach ($requests as $r): [$label, $tone] = $tones[$r['state']]; ?>
    <article class="cp-req"><div class="cp-req-h"><span class="xs muted"><?= e(fdate($r['sent_at'])) ?><?= $r['project'] ? ' · '.e($r['project']) : '' ?></span><span class="pill pill-<?= $tone ?>"><?= $label ?></span></div>
      <?php if ((string) $r['body'] !== ''): ?><?php if (mb_strlen($r['body']) > 260): ?><details class="cp-long"><summary><?= e(mb_substr($r['body'], 0, 220)) ?>… <b>Show all</b></summary><p><?= nl2br(e($r['body'])) ?></p></details><?php else: ?><p><?= nl2br(e($r['body'])) ?></p><?php endif ?><?php endif ?>
      <?php if ($r['files']): ?><span class="xs muted"><?= icon('paperclip', 'sm') ?> <?= e(plural((int) $r['files'], 'file')) ?></span><?php endif ?>
      <?php if ($r['decline_note']): ?><p class="cp-answer"><b>Our answer:</b> <?= nl2br(e($r['decline_note'])) ?></p><?php endif ?></article>
  <?php endforeach ?></div>
  <?php if ($more): ?><a class="btn ghost sm mt" href="<?= e(url($base).'?all=1#requests') ?>">Show all requests</a><?php endif ?>
</section>
<?php endif ?>
<?php if ($rows): $many = count(array_unique(array_column($rows, 'project_id'))) > 1; ?>
<section class="card" id="folders">
  <h2>Shared files</h2>
  <div class="fl-folders mb0"><?php foreach ($rows as $d): ?>
    <a class="fl-folder" href="<?= e(url($base.'/folders/'.$d['id'])) ?>"><span class="fl-fic<?= $d['is_inbox'] ? ' in' : '' ?>"><?= icon($d['is_inbox'] ? 'upload' : 'folder') ?></span><span class="grow"><b class="truncate"><?= e(Portal::folderName($d)) ?></b><span class="xs muted truncate"><?= e(plural((int) $d['n'], 'file').($many ? ' · '.$d['project'] : '')) ?></span></span><?= icon('chevron-right', 'sm') ?></a>
  <?php endforeach ?></div>
</section>
<?php endif ?>
