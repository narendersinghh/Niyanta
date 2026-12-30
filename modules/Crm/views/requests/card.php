<?php
/* "Client requests" on a client or project page: $p (first page of ClientRequests), $filter ('client=1' / 'project=1'). Nothing when there are none. */
if (!$p['items']) { return; }
?>
<section class="card" id="requests"><div class="card-head"><h3>Client requests</h3><a class="btn sm ghost" href="<?= e(url('/client-requests?'.$filter)) ?>">Show all <?= icon('arrow-right', 'sm') ?></a></div>
  <div class="rq-list"><?php foreach ($p['items'] as $r): ?><?= partial('crm::requests/item', ['r' => $r, 'who' => str_starts_with($filter, 'project') ? 'date' : 'project']) ?><?php endforeach ?></div></section>
