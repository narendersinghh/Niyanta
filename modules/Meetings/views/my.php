<?php use Modules\Meetings\Services\Upcoming; ?>
<div class="mt">
<?= partial('partials/page_head', ['title' => 'My meetings', 'subtitle' => 'Meetings you are invited to. Answer, open or join them from here.', 'crumbs' => [['My meetings', null]]]) ?>
<?php if ($f->active() || count($rows) > 1) { echo partial('meetings::partials/filters', ['f' => $f, 'options' => $options, 'action' => '/meetings/my']); } ?>
<?= partial('meetings::partials/upcoming', ['rows' => $rows, 'plan' => false, 'compact' => false, 'merged' => true, 'filtered' => $f->active()]) ?>
</div>
