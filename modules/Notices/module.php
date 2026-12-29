<?php
use Modules\Notices\Controllers\NoticeController as C;
use Modules\Notices\Services\Notices;

return [
  'key' => 'notices', 'name' => 'Team notes', 'icon' => 'megaphone', 'order' => 19, 'version' => '1.0.0',
  'description' => 'Notes for everyone, a team or chosen people: a notice, an SOP, guidelines or anything else they may need.',
  'permissions' => [
    'notices.view' => ['label' => 'Read the team notes meant for them', 'roles' => ['manager', 'hr', 'employee']],
    'notices.team' => ['label' => 'Add team notes for their own team members', 'roles' => ['manager']],
    'notices.manage' => ['label' => 'Add team notes for everyone, and change those of others', 'roles' => []]],
  'nav' => [['label' => 'Team Notes', 'icon' => 'megaphone', 'color' => '#FE8A29', 'url' => '/notices', 'perm' => 'notices.view', 'section' => 'main', 'order' => 5, 'badge' => [Notices::class, 'badge']]],
  'routes' => function (Core\Router $r): void {
    $p = 'notices.view'; $w = ['notices.team', 'notices.manage'];
    $r->get('/notices', [C::class, 'index'], $p);
    $r->get('/notices/create', [C::class, 'create'], $w);
    $r->post('/notices', [C::class, 'store'], $w);
    $r->get('/notices/{id}', [C::class, 'show'], $p);
    $r->get('/notices/{id}/edit', [C::class, 'edit'], $w);
    $r->post('/notices/{id}', [C::class, 'update'], $w);
    $r->post('/notices/{id}/delete', [C::class, 'destroy'], $w); },
  'widgets' => [['zone' => 'side', 'order' => 12, 'perm' => 'notices.view', 'render' => [Notices::class, 'widget']]],
  'search' => [Notices::class, 'search'],
  'file_access' => ['notice' => [Notices::class, 'fileAccess']],
];
