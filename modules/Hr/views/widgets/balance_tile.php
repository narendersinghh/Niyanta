<?php $n = static fn ($v) => rtrim(rtrim(number_format((float) $v, 1, '.', ''), '0'), '.'); ?>
<?= kpi_tile('mint', 'umbrella', e($n($avail)).($alloc > 0 ? '<small class="tile-unit"> / '.e($n($alloc)).'</small>' : ''), 'Paid leave left', '/hr/leave', $alloc > 0 ? 'days' : 'None allocated yet') ?>
