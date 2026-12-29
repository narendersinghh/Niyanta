<?php
use Modules\Notices\Controllers\NoticeController as C;
use Modules\Notices\Services\Notices;

return [
  'key' => 'notices', 'name' => 'Notices & guides', 'icon' => 'megaphone', 'order' => 19, 'version' => '1.0.0',
  'description' => 'Notices, work SOPs and guidelines for everyone, a team or chosen people, kept in one place for reference.',
  'permissions' => [
    'notices.view' => ['label' => 'Read the notices, SOPs and guidelines meant for them', 'roles' => ['manager', 'hr', 'employee']],
    'notices.team' => ['label' => 'Add notices, SOPs and guidelines for their own team members', 'roles' => ['manager']],
    'notices.manage' => ['label' => 'Add notices, SOPs and guidelines for everyone, and change those of others', 'roles' => []]],
  'nav' => [['label' => 'Notices & Guides', 'icon' => 'megaphone', 'color' => '#FE8A29', 'url' => '/notices', 'perm' => 'notices.view', 'section' => 'main', 'order' => 5, 'badge' => [Notices::class, 'badge']]],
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
