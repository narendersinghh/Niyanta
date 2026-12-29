<?php
use Modules\Meetings\Controllers\{GoogleController, MeetingController, PlanController};
use Modules\Meetings\Services\{GoogleCalendar, Inbox, MeetingAccess, MeetingService, Notetakers, Schedule, Summarizer, Upcoming};

return [
  'key' => 'meetings', 'name' => 'Meeting notes & AI summaries', 'icon' => 'message', 'order' => 12, 'version' => '1.0.0', 'requires' => ['crm'],
  'description' => 'Meeting transcripts and notes from any platform (upload, notes inbox, Fireflies, Fathom, tl;dv) become client logs, summarised by Goraiya. Never records audio.',
  'permissions' => [
    'meetings.use' => ['label' => 'Schedule meetings, upload transcripts, sort them and see meetings of their clients, projects and team', 'roles' => ['manager']],
    'meetings.manage' => ['label' => 'See every meeting incl. the unmatched notes inbox and check the inbox', 'roles' => []],
  ],
  'nav' => [
    ['label' => 'Meetings', 'icon' => 'message', 'color' => '#0966F4', 'url' => '/meetings', 'perm' => 'meetings.use', 'feature' => 'meetings', 'section' => 'clients', 'order' => 2],
    ['label' => 'My meetings', 'icon' => 'calendar', 'color' => '#0966F4', 'url' => '/meetings/my', 'hide_if' => 'meetings.use', 'feature' => 'meetings', 'section' => 'work', 'order' => 60],
  ],
  'routes' => function (Core\Router $r): void {
    $u = 'meetings.use';
    $r->get('/meetings', [MeetingController::class, 'index'], $u);
    $r->post('/meetings/preview', [MeetingController::class, 'preview'], ['perm' => $u, 'throttle' => [60, 300]]);
    $r->post('/meetings/upload', [MeetingController::class, 'upload'], ['perm' => $u, 'throttle' => [30, 300]]);
    $r->get('/meetings/fireflies/recent', [MeetingController::class, 'fireflyRecent'], ['perm' => $u, 'throttle' => [20, 300]]);
    /* note-takers (fireflies, fathom, tldv): connect an account (provider in the form or the URL), fetch / disconnect all of a provider; one account: test, fetch, disconnect */
    $r->post('/meetings/connections', [MeetingController::class, 'connect'], ['perm' => $u, 'throttle' => [10, 300]]);
    $r->post('/meetings/connections/{provider}', [MeetingController::class, 'saveConnection'], ['perm' => $u, 'throttle' => [10, 300]]);
    $r->post('/meetings/connections/{provider}/delete', [MeetingController::class, 'deleteProvider'], $u);
    $r->post('/meetings/connections/{provider}/fetch', [MeetingController::class, 'fetchProvider'], ['perm' => $u, 'throttle' => [6, 300]]);
    $r->post('/meetings/connection/{id}/test', [MeetingController::class, 'testConnection'], ['perm' => $u, 'throttle' => [10, 300]]);
    $r->post('/meetings/connection/{id}/fetch', [MeetingController::class, 'fetchConnection'], ['perm' => $u, 'throttle' => [6, 300]]);
    $r->post('/meetings/connection/{id}/delete', [MeetingController::class, 'deleteConnection'], $u);
    $r->post('/meetings/inbox/check', [MeetingController::class, 'checkInbox'], ['perm' => 'meetings.manage', 'throttle' => [6, 300]]);
    $r->post('/meetings/new', [PlanController::class, 'store'], ['perm' => $u, 'throttle' => [40, 300]]);
    /* attendees without meetings.use still open the meeting they were invited to (checked in the controller) */
    $r->get('/meetings/event/{id}', [PlanController::class, 'show'], ['feature' => 'meetings']);
    /* invitations, own meetings and the own Google Calendar are for every member (record checks in the controllers) */
    $r->get('/meetings/my', [PlanController::class, 'mine'], ['feature' => 'meetings']);
    $r->post('/meetings/event/{id}/respond', [PlanController::class, 'respond'], ['feature' => 'meetings', 'throttle' => [60, 300]]);
    $r->get('/meetings/google/connect', [GoogleController::class, 'connect'], ['feature' => 'meetings', 'throttle' => [40, 300]]);
    $r->get('/meetings/google/callback', [GoogleController::class, 'callback'], ['feature' => 'meetings', 'throttle' => [40, 300]]);
    $r->post('/meetings/google/refresh', [GoogleController::class, 'refresh'], ['feature' => 'meetings', 'throttle' => [20, 300]]);
    $r->post('/meetings/google/disconnect', [GoogleController::class, 'disconnect'], ['feature' => 'meetings', 'throttle' => [40, 300]]);
    $r->post('/meetings/event/{id}/google', [PlanController::class, 'google'], ['perm' => $u, 'throttle' => [20, 300]]);
    $r->post('/meetings/event/{id}', [PlanController::class, 'update'], $u);
    $r->post('/meetings/event/{id}/cancel', [PlanController::class, 'cancel'], $u);
    $r->post('/meetings/event/{id}/notes', [PlanController::class, 'notes'], ['perm' => $u, 'throttle' => [30, 300]]);
    $r->get('/meetings/{id}', [MeetingController::class, 'show'], $u);
    $r->post('/meetings/{id}/assign', [MeetingController::class, 'assign'], $u);
    $r->post('/meetings/{id}/dismiss', [MeetingController::class, 'dismiss'], $u);
    $r->post('/meetings/{id}/summarise', [MeetingController::class, 'summarise'], ['perm' => $u, 'throttle' => [10, 300]]);
    $r->post('/meetings/{id}/actions', [MeetingController::class, 'actions'], $u);
    $r->post('/meetings/event/{id}/delete', [PlanController::class, 'destroy'], $u);
    $r->post('/meetings/{id}/delete', [MeetingController::class, 'destroy'], $u);
  },
  'widgets' => [
    /* the next meeting above everything else; without one a quiet line further down */
    ['zone' => 'side', 'order' => 1, 'feature' => 'meetings', 'render' => static fn (array $u): string|array => Upcoming::widget($u, true)],
    ['zone' => 'main', 'order' => 60, 'feature' => 'meetings', 'render' => static fn (array $u): string|array => Upcoming::widget($u, false)],
    ['zone' => 'side', 'order' => 26, 'perm' => 'meetings.use', 'feature' => 'meetings', 'render' => static function (array $u): string|array {
      [$w, $p] = MeetingAccess::scope($u, 'mt');
      $n = (int) Core\DB::value("SELECT COUNT(*) FROM meeting_transcripts mt WHERE mt.status='to_sort' AND $w", $p);
      if (!$n) { return ''; }
      return ['attention' => attention($n, 'Meeting note to sort', 'Meeting notes to sort', '/meetings?tab=all#to-sort', 'message', 'Pick the client or project'), 'html' => '<div class="card"><div class="card-head"><h3>Meeting notes to sort</h3><span class="pill pill-lemon">'.$n.'</span></div><p class="small muted">Notes arrived without a clear client or project. Pick where they belong.</p><a class="btn sm soft" href="'.e(url('/meetings?tab=all#to-sort')).'">'.icon('message', 'sm').' Open meetings</a></div>']; }],
  ],
  'search' => static function (string $q, array $u): array {
    if (!feature_on('meetings') || !Core\Gate::allows('meetings.use', $u)) { return []; }
    [$w, $p] = MeetingAccess::scope($u, 'mt');
    $rows = Core\DB::all("SELECT mt.id, mt.title, mt.meeting_at, mt.created_at FROM meeting_transcripts mt WHERE $w AND mt.title LIKE ? ORDER BY mt.id DESC LIMIT 8", [...$p, Core\DB::like($q)]);
    return ['Meetings' => array_map(static fn ($r) => ['title' => $r['title'], 'meta' => fdate($r['meeting_at'] ?: $r['created_at']), 'url' => '/meetings/'.$r['id'], 'icon' => 'message'], $rows)]; },
  'cron' => [
    'inbox' => ['feature' => 'meetings', 'every' => 5, 'run' => static fn (): string => Inbox::configured() ? Inbox::run() : 'inbox not configured'],
    'notetakers' => ['feature' => 'meetings', 'every' => 5, 'run' => static fn (): string => Notetakers::syncAll()],
    'reminders' => ['feature' => 'meetings', 'every' => 5, 'run' => static fn (): string => Schedule::remind()],
    'google' => ['feature' => 'meetings', 'every' => 5, 'run' => static fn (): string => GoogleCalendar::run()],
    'summaries' => ['feature' => 'meetings', 'every' => 1, 'run' => static fn (): string => Summarizer::runQueue()],
    'retention' => ['feature' => 'meetings', 'daily' => '03:40', 'run' => static fn (): string => MeetingService::retention()],
  ],
];
