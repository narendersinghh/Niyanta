<?= partial('partials/page_head', ['title' => 'Notifications', 'actions' => '<form method="post" action="'.e(url('/notifications/read')).'">'.csrf_field().'<button class="btn ghost sm">'.icon('check', 'sm').' Mark all read</button></form>']) ?>
<div class="card">
<?php if (!$p['items']): ?><?= empty_state('No notifications yet', 'Approvals, reminders and mentions will appear here.', 'mail-envelope') ?><?php else: ?>
  <div class="notif-list"><?php foreach ($p['items'] as $n): ?>
    <a class="notif<?= $n['read_at'] ? '' : ' unread' ?>" href="<?= e($n['url'] ? url($n['url']) : '#') ?>"><span class="notif-ic"><?= icon($n['icon'] ?: 'bell', 'sm') ?></span><span class="grow"><span class="notif-t"><?= e($n['title']) ?></span><?php if ($n['body'] !== ''): ?><span class="notif-b"><?= e($n['body']) ?></span><?php endif ?></span><span class="notif-b nowrap"><?= e(ago($n['created_at'])) ?></span><?= $n['read_at'] ? '' : '<i class="notif-dot" role="img" aria-label="Unread"></i>' ?></a>
  <?php endforeach ?></div><?= pager($p) ?>
<?php endif ?>
</div>
