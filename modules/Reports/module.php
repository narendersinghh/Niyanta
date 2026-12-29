<?php
use Modules\Reports\Controllers\{NoteController, ReportController};
use Modules\Reports\Services\Notes;

return [
  'key' => 'reports', 'name' => 'Company Reports', 'icon' => 'trend-up', 'order' => 25, 'version' => '1.1.0',
  'description' => 'Performance of reporting managers and their teams, every team member, projects and clients (on time, paid on time) for any day, week, month or date range, with charts, downloads and notes about a person, a result, a project, a client, a task or a meeting.',
  'permissions' => [
    /* a role named Admin gets it when it exists; super admins always hold it */
    'reports.view' => ['label' => 'See Company Reports for the whole company, download them and write notes to people', 'roles' => ['admin']],
  ],
  'nav' => [
    ['label' => 'Company Reports', 'icon' => 'trend-up', 'color' => '#0966F4', 'url' => '/reports', 'perm' => 'reports.view', 'section' => 'main', 'order' => 6],
  ],
  'routes' => function (Core\Router $r): void {
    $v = 'reports.view'; $dl = ['perm' => $v, 'throttle' => [30, 60]];
    /* the person a note is about needs no permission: these three only ever touch their own notes */
    $r->get('/reports/my-notes', [NoteController::class, 'mine']);
    $r->post('/reports/my-notes/{id}/read', [NoteController::class, 'read']);
    $r->post('/reports/my-notes/{id}/reply', [NoteController::class, 'reply'], ['throttle' => [30, 300]]);
    $r->post('/reports/notes', [NoteController::class, 'store'], ['perm' => $v, 'throttle' => [40, 300]]);
    $r->post('/reports/notes/{id}/delete', [NoteController::class, 'destroy'], $v);
    $r->get('/reports', [ReportController::class, 'index'], $v);
    foreach (['managers', 'members', 'projects', 'clients'] as $t) {
      $r->get('/reports/'.$t, static fn ($q) => (new ReportController($q))->tab($t), $v);
      $r->get('/reports/'.$t.'/csv', static fn ($q) => (new ReportController($q))->csv($t), $dl);
      $r->get('/reports/'.$t.'/pdf', static fn ($q) => (new ReportController($q))->pdf($t), $dl);
      $r->get('/reports/'.$t.'/{id}', static fn ($q, $id) => (new ReportController($q))->show($t, (int) $id), $v);
      $r->get('/reports/'.$t.'/{id}/pdf', static fn ($q, $id) => (new ReportController($q))->showPdf($t, (int) $id), $dl); } },
  'widgets' => [
    ['zone' => 'side', 'order' => 8, 'render' => [Notes::class, 'widget']],
  ],
];
