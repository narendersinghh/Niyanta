<?php if (!$slips): ?><p class="muted small mb0">No payslips yet.</p><?php else: ?><div class="list"><?php foreach ($slips as $s): ?>
        <a class="list-item" href="<?= e(url('/payslips/'.$s['id'])) ?>"><span class="pay-ic peach"><?= icon('file-text', 'sm') ?></span><div class="grow"><b class="small"><?= e(date('F Y', strtotime($s['period_month']))) ?></b><div class="meta">Gross <?= e(money($s['gross'])) ?></div></div><div class="right"><b class="small"><?= e(money($s['net'])) ?></b><div><?= badge($s['status']) ?></div></div></a>
      <?php endforeach ?></div><?php endif ?>
