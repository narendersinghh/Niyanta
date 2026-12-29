<?php /* Salary section for someone who cannot change pay: $current, $slips, $self */ ?>
<div class="grid g2" data-fill="no">
  <div class="card">
    <div class="card-head"><h3><?= icon('wallet') ?> Current pay</h3></div>
    <?php if ($current): ?><div class="pay-hero-amt"><?= e(money($current['amount'])) ?> <span class="small muted">per <?= $current['pay_type'] === 'hourly' ? 'hour' : 'month' ?></span></div><p class="small muted mb0">Since <?= e(fdate($current['effective_from'])) ?>. <?= $self ? 'Ask HR if something looks wrong.' : '' ?></p><?php else: ?><p class="small muted mb0">No salary set yet.</p><?php endif ?>
  </div>
  <div class="card">
    <div class="card-head"><h3><?= icon('file-text') ?> Payslips</h3><?php if ($self && can('payroll.view_own')): ?><a class="small b" href="<?= e(url('/payslips')) ?>">See all <?= icon('arrow-right', 'sm') ?></a><?php endif ?></div>
    <?= partial('payroll::employees/_slips', ['slips' => $slips]) ?>
  </div>
</div>
