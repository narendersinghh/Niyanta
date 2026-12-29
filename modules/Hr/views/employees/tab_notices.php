<?php $first = explode(' ', $emp['name'])[0]; $id = (int) $emp['id']; ?>
<div class="nc-head"><p class="small muted mb0"><?= $self ? 'Notes for your reference: a notice, an SOP, guidelines or anything else.' : 'Notes '.e($first).' can look up. Notes for everyone are listed too.' ?></p><?php if ($canAdd && !$self): ?><a class="btn sm primary" href="<?= e(url('/notices/create?person='.$id)) ?>"><?= icon('plus', 'sm') ?> Add note for <?= e($first) ?></a><?php endif ?></div>
<?php if (!$notices): ?><div class="card"><?= empty_state('No team notes yet', $self ? 'Notes for you appear here.' : $first.' has no team notes yet.', 'company-docs') ?></div><?php else: ?>
<?= partial('notices::partials/cards', ['rows' => $notices, 'me' => (int) user()['id'], 'who' => $id]) ?><?php endif ?>
