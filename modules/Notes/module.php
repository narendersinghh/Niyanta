<?php
use Modules\Notes\Controllers\{NoteController as N, NoteShareController as S};
use Modules\Notes\Services\{Notes, NoteStore};

return [
  'key' => 'notes', 'name' => 'Notes', 'icon' => 'file-text', 'order' => 18, 'version' => '1.0.0',
  'description' => 'Private notes for everyone: text, lists and checklists that save themselves, in folders, with reminders, version history and sharing with chosen team members.',
  /* only for the person: a Super Admin logged in as somebody has no notes.* permission (menu, top bar, dashboard, search, images) */
  'own_only' => true,
  'permissions' => ['notes.use' => ['label' => 'Write private notes and share them with team members', 'roles' => ['manager', 'hr', 'employee']]],
  'nav' => [['label' => 'Notes', 'icon' => 'file-text', 'color' => '#0966F4', 'url' => '/notes', 'perm' => 'notes.use', 'section' => 'main', 'order' => 4, 'badge' => [Notes::class, 'badge']]],
  'routes' => function (Core\Router $r): void {
    $p = 'notes.use';
    $r->get('/notes', [N::class, 'index'], $p);
    $r->post('/notes', [N::class, 'store'], $p);
    $r->get('/notes/options', [N::class, 'options'], $p);
    $r->post('/notes/trash/empty', [N::class, 'emptyTrash'], $p);
    $r->post('/notes/folders', [S::class, 'addFolder'], $p);
    $r->post('/notes/folders/{id}', [S::class, 'editFolder'], $p);
    $r->post('/notes/folders/{id}/delete', [S::class, 'deleteFolder'], $p);
    $r->post('/notes/folders/{id}/notes', [S::class, 'fillFolder'], $p);
    $r->get('/notes/{id}', [N::class, 'show'], $p);
    $r->post('/notes/{id}', [N::class, 'save'], $p);
    $r->post('/notes/{id}/meta', [N::class, 'meta'], $p);
    $r->post('/notes/{id}/state', [N::class, 'state'], $p);
    $r->post('/notes/{id}/duplicate', [N::class, 'duplicate'], $p);
    $r->post('/notes/{id}/files', [N::class, 'upload'], $p);
    $r->post('/notes/{id}/task', [N::class, 'task'], $p);
    $r->get('/notes/{id}/versions', [N::class, 'versions'], $p);
    $r->get('/notes/{id}/versions/{version_id}', [N::class, 'version'], $p);
    $r->post('/notes/{id}/versions/{version_id}/restore', [N::class, 'restoreVersion'], $p);
    $r->post('/notes/{id}/share', [S::class, 'share'], $p);
    $r->post('/notes/{id}/share/{user_id}', [S::class, 'person'], $p);
    $r->post('/notes/{id}/leave', [S::class, 'leave'], $p); },
  'widgets' => [
    ['zone' => 'side', 'order' => 18, 'perm' => 'notes.use', 'render' => [Notes::class, 'sharedWidget']],
    ['zone' => 'side', 'order' => 60, 'perm' => 'notes.use', 'render' => [Notes::class, 'pinnedWidget']]],
  'search' => [Notes::class, 'search'],
  'notices' => [Notes::class, 'notices'],
  'topbar' => static fn (array $user): string => Core\Gate::allows('notes.use', $user) ? '<style>@media(max-width:560px){.nt-quick{display:none}}</style><a class="icon-btn nt-quick" href="'.e(url('/notes?new=1')).'" title="New note (Alt+N)" aria-label="New note" accesskey="n">'.Notes::icon('note-plus', '').'</a>' : '',
  'cron' => [
    'reminders' => ['feature' => 'notes', 'every' => 5, 'run' => [Notes::class, 'remind']],
    'cleanup' => ['feature' => 'notes', 'daily' => '03:40', 'run' => [NoteStore::class, 'cleanup']]],
  'file_access' => ['note' => [Notes::class, 'fileAccess']],
  /* these files obey file_access for Super Admins too */
  'file_private' => ['note'],
];
