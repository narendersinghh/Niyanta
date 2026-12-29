<?php
use Core\{DB, Gate, View};
use Modules\Hr\Controllers\{EmployeeController, ChecklistController, CompanyDocController, LeaveController, HolidayController};
use Modules\Hr\Services\{HrAccess, LeaveService};
use Modules\Hr\Controllers\{ProcessController, ProcessTemplateController};
use Modules\Hr\Services\ProcessService;
use Modules\Hr\Controllers\{DocEditorController, DocWriterController};
use Modules\Hr\Services\{CompanyDocs, DocWriter};

return [
  'key' => 'hr', 'name' => 'HR Management', 'icon' => 'users', 'order' => 30, 'version' => '1.0.0',
  'description' => 'Employee profiles & work schedules, onboarding/offboarding, secure documents, leave balances & approvals, holidays and company documents.',
  'permissions' => [
    'hr.directory.view' => ['label' => 'View team directory', 'roles' => ['manager', 'hr', 'employee']],
    'hr.employees.view' => ['label' => 'View employee HR records', 'roles' => ['hr']],
    'hr.employees.manage' => ['label' => 'Edit employee records & checklists', 'roles' => ['hr']],
    'hr.documents.manage' => ['label' => 'Upload & view ID proofs and agreements', 'roles' => ['hr']],
    'hr.leave.request' => ['label' => 'Request leave', 'roles' => ['manager', 'hr', 'employee']],
    'hr.leave.approve' => ['label' => 'Approve leave (HR and Super Admins; reporting managers do not approve)', 'roles' => ['hr']],
    'hr.company_docs.view' => ['label' => 'View company documents', 'roles' => ['manager', 'hr', 'employee']],
    'hr.company_docs.manage' => ['label' => 'Publish & manage company documents', 'roles' => ['hr']],
    'hr.leave.manage' => ['label' => 'Manage leave types, balances & holidays', 'roles' => ['hr']],
    'hr.employees.review_team' => ['label' => 'Review onboarding & exit of direct reports (files, manager tasks, deletion requests)', 'roles' => ['manager']],
  ],
  'nav' => [
    ['label' => 'Leave', 'icon' => 'umbrella', 'color' => '#12B5A0', 'url' => '/hr/leave', 'also' => ['/hr/holidays'], 'perm' => 'hr.leave.request', 'section' => 'me', 'order' => 3],
    ['label' => 'Holidays', 'icon' => 'calendar', 'color' => '#FE8A29', 'url' => '/hr/holidays', 'perm' => ['hr.leave.request', 'hr.leave.manage'], 'hide_if' => 'hr.leave.request', 'section' => 'me', 'order' => 4],
    ['label' => 'Company Docs', 'icon' => 'book', 'color' => '#0966F4', 'url' => '/hr/documents', 'perm' => 'hr.company_docs.view', 'section' => 'me', 'order' => 7],
    ['label' => 'Team Directory', 'icon' => 'users', 'color' => '#FE8A29', 'url' => '/hr/employees', 'perm' => 'hr.directory.view', 'hide_if' => 'hr.employees.view', 'section' => 'me', 'order' => 8],
    ['label' => 'Employees', 'icon' => 'id-card', 'color' => '#12B5A0', 'url' => '/hr/employees', 'also' => ['/hr/processes', '/hr/process-templates'], 'perm' => 'hr.employees.view', 'section' => 'hr', 'order' => 1],
    /* managers who only review their team's onboarding & exit (no employee directory admin) keep a direct link */
    ['label' => 'Onboarding & exit', 'icon' => 'clipboard', 'color' => '#0966F4', 'url' => '/hr/processes', 'also' => ['/hr/process-templates'], 'perm' => ['hr.employees.manage', 'hr.employees.review_team'], 'hide_if' => 'hr.employees.view', 'section' => 'hr', 'order' => 2],
    /* approvers (managers, HR) also request leave themselves: the approvals list keeps its own entry with the number waiting */
    ['label' => 'Leave approvals', 'icon' => 'check-circle', 'color' => '#FE8A29', 'url' => '/hr/leave/approvals', 'perm' => 'hr.leave.approve', 'feature' => 'leave', 'section' => 'hr', 'order' => 3, 'badge' => static fn (): int => LeaveService::pendingForReviewer()],
  ],
  'routes' => function (Core\Router $r): void {
    $self = ['hr.employees.view', 'hr.directory.view', 'hr.leave.request'];
    $leave = ['hr.leave.request', 'hr.leave.approve'];
    $r->get('/hr/employees', [EmployeeController::class, 'index'], ['hr.employees.view', 'hr.directory.view']);
    $r->get('/hr/me', [EmployeeController::class, 'me'], ['perm' => $self, 'feature' => 'employees']);
    $r->get('/hr/employees/{id}', [EmployeeController::class, 'show'], ['perm' => $self, 'feature' => 'employees']);
    $r->get('/hr/employees/create', [EmployeeController::class, 'create'], 'hr.employees.manage');
    $r->post('/hr/employees', [EmployeeController::class, 'store'], 'hr.employees.manage');
    $r->get('/hr/employees/{id}/edit', [EmployeeController::class, 'edit'], 'hr.employees.manage');
    $r->post('/hr/employees/{id}', [EmployeeController::class, 'update'], 'hr.employees.manage');
    $r->post('/hr/employees/{id}/self', [EmployeeController::class, 'updateSelf'], ['perm' => $self, 'feature' => 'employees']);
    $r->post('/hr/employees/{id}/photo', [EmployeeController::class, 'avatar'], ['perm' => 'hr.employees.manage', 'throttle' => [20, 300]]);
    $r->post('/hr/employees/{id}/reveal', [EmployeeController::class, 'reveal'], ['perm' => 'hr.employees.manage', 'throttle' => [30, 300]]);
    $r->post('/hr/employees/{id}/documents', [EmployeeController::class, 'upload'], ['perm' => 'hr.documents.manage', 'throttle' => [40, 300]]);
    $r->post('/hr/employees/{id}/checklists/{type}', [EmployeeController::class, 'generateChecklist'], 'hr.employees.manage');
    $r->post('/hr/employees/{id}/checklists/{type}/delete', [EmployeeController::class, 'deleteChecklist'], 'hr.employees.manage');
    $r->post('/hr/checklist-items/{id}/toggle', [EmployeeController::class, 'toggleItem'], 'hr.employees.manage');
    $r->post('/hr/employees/{id}/offboard', [EmployeeController::class, 'offboard'], 'hr.employees.manage');
    $r->post('/hr/employees/{id}/deactivate', [EmployeeController::class, 'deactivate'], 'hr.employees.manage');
    $r->get('/hr/checklists', [ChecklistController::class, 'index'], 'hr.employees.manage');
    $r->post('/hr/checklists', [ChecklistController::class, 'store'], 'hr.employees.manage');
    $r->post('/hr/checklists/{id}/move', [ChecklistController::class, 'move'], 'hr.employees.manage');
    $r->post('/hr/checklists/{id}/delete', [ChecklistController::class, 'destroy'], 'hr.employees.manage');
    $r->get('/hr/leave', [LeaveController::class, 'index'], $leave);
    $r->get('/hr/leave/preview', [LeaveController::class, 'preview'], $leave);
    $r->post('/hr/leave', [LeaveController::class, 'store'], ['perm' => 'hr.leave.request', 'throttle' => [20, 300]]);
    $r->post('/hr/leave/{id}/cancel', [LeaveController::class, 'cancel'], 'hr.leave.request');
    $r->get('/hr/leave/approvals', [LeaveController::class, 'approvals'], 'hr.leave.approve');
    $r->get('/hr/leave/requests/{id}', [LeaveController::class, 'show'], $leave);
    $r->post('/hr/leave/bulk-review', [LeaveController::class, 'bulkReview'], ['perm' => 'hr.leave.approve', 'throttle' => [30, 300]]);
    $r->post('/hr/leave/{id}/review', [LeaveController::class, 'review'], 'hr.leave.approve');
    $r->post('/hr/leave/{id}/edit', [LeaveController::class, 'edit'], 'hr.leave.approve');
    $r->post('/hr/leave/{id}/revoke', [LeaveController::class, 'revoke'], 'hr.leave.approve');
    $r->post('/hr/leave/{id}/cancellation', [LeaveController::class, 'cancellation'], 'hr.leave.approve');
    $r->post('/hr/leave/{id}/cancel-request', [LeaveController::class, 'requestCancel'], ['perm' => 'hr.leave.request', 'throttle' => [20, 300]]);
    $r->post('/hr/leave/on-behalf', [LeaveController::class, 'onBehalf'], ['perm' => 'hr.leave.approve', 'throttle' => [40, 300]]);
    $r->get('/hr/leave/approvals/export', [LeaveController::class, 'export'], 'hr.leave.approve');
    $r->get('/hr/leave/calendar', [LeaveController::class, 'calendar'], $leave);
    $r->get('/hr/leave/balances', [LeaveController::class, 'balances'], 'hr.leave.manage');
    $r->post('/hr/leave/balances/allocate', [LeaveController::class, 'allocate'], 'hr.leave.manage');
    $r->post('/hr/leave/balances/adjust', [LeaveController::class, 'adjust'], 'hr.leave.manage');
    $r->get('/hr/leave/types', [LeaveController::class, 'types'], 'hr.leave.manage');
    $r->post('/hr/leave/optional-quota', [LeaveController::class, 'optionalQuota'], 'hr.leave.manage');
    $r->post('/hr/leave/types', [LeaveController::class, 'storeType'], 'hr.leave.manage');
    $r->post('/hr/leave/types/{id}', [LeaveController::class, 'updateType'], 'hr.leave.manage');
    $r->post('/hr/leave/types/{id}/delete', [LeaveController::class, 'destroyType'], 'hr.leave.manage');
    $r->get('/hr/leave/ledger', [LeaveController::class, 'ledger'], ['hr.leave.request', 'hr.leave.manage']);
    $r->post('/hr/leave/balances/accrue', [LeaveController::class, 'accrue'], 'hr.leave.manage');
    $r->post('/hr/leave/balances/carry', [LeaveController::class, 'carry'], 'hr.leave.manage');
    $r->get('/hr/holidays', [HolidayController::class, 'index'], ['perm' => ['hr.directory.view', 'hr.leave.manage', 'hr.leave.request'], 'feature' => 'leave']);
    $r->post('/hr/holidays', [HolidayController::class, 'store'], 'hr.leave.manage');
    $r->post('/hr/holidays/{id}', [HolidayController::class, 'update'], 'hr.leave.manage');
    $r->post('/hr/holidays/{id}/delete', [HolidayController::class, 'destroy'], 'hr.leave.manage');
    $r->post('/hr/holidays/next-year', [HolidayController::class, 'nextYear'], 'hr.leave.manage');
    $r->post('/hr/holidays/ai-fix', [HolidayController::class, 'aiFix'], ['perm' => 'hr.leave.manage', 'throttle' => [10, 300]]);
    $r->post('/hr/holidays/ai-apply', [HolidayController::class, 'aiApply'], 'hr.leave.manage');
    $r->get('/hr/documents', [CompanyDocController::class, 'index'], 'hr.company_docs.view');
    $r->post('/hr/documents', [CompanyDocController::class, 'store'], ['perm' => 'hr.company_docs.manage', 'throttle' => [30, 300]]);
    $r->post('/hr/documents/{id}', [CompanyDocController::class, 'update'], ['perm' => 'hr.company_docs.manage', 'throttle' => [30, 300]]);
    $r->post('/hr/documents/{id}/delete', [CompanyDocController::class, 'destroy'], 'hr.company_docs.manage');
    $r->get('/hr/documents/{id}', [CompanyDocController::class, 'show'], 'hr.company_docs.view');
    $r->get('/hr/documents/{id}/pdf', [CompanyDocController::class, 'pdf'], ['perm' => 'hr.company_docs.view', 'throttle' => [60, 60]]);
    /* written in Niyanta: a working copy that saves itself, then publish */
    $docs = 'hr.company_docs.manage';
    $r->get('/hr/documents/write', [DocEditorController::class, 'create'], $docs);
    $r->post('/hr/documents/write', [DocEditorController::class, 'store'], ['perm' => $docs, 'throttle' => [30, 300]]);
    $r->get('/hr/documents/{id}/edit', [DocEditorController::class, 'edit'], $docs);
    $r->post('/hr/documents/{id}/draft', [DocEditorController::class, 'draft'], $docs);
    $r->post('/hr/documents/{id}/images', [DocEditorController::class, 'image'], ['perm' => $docs, 'throttle' => [60, 300]]);
    $r->post('/hr/documents/{id}/publish', [DocEditorController::class, 'publish'], $docs);
    $r->post('/hr/documents/{id}/discard', [DocEditorController::class, 'discard'], $docs);
    $r->post('/hr/documents/{id}/unpublish', [DocEditorController::class, 'unpublish'], $docs);
    $r->get('/hr/documents/{id}/versions', [DocEditorController::class, 'versions'], $docs);
    $r->post('/hr/documents/{id}/versions/{version_id}/restore', [DocEditorController::class, 'restore'], $docs);
    /* Create with Goraiya: super admins only (checked in the controller) */
    $r->get('/hr/documents/goraiya', [DocWriterController::class, 'index'], $docs);
    $r->post('/hr/documents/goraiya', [DocWriterController::class, 'store'], ['perm' => $docs, 'throttle' => [20, 300]]);
    $r->get('/hr/documents/goraiya/status', [DocWriterController::class, 'status'], $docs);
    $r->post('/hr/documents/goraiya/run', [DocWriterController::class, 'run'], ['perm' => $docs, 'throttle' => [60, 300]]);
    $r->post('/hr/documents/goraiya/{id}/retry', [DocWriterController::class, 'retry'], $docs);
    $r->post('/hr/documents/goraiya/{id}/dismiss', [DocWriterController::class, 'dismiss'], $docs);
    $proc = ['perm' => ['hr.directory.view', 'hr.employees.view', 'hr.employees.manage', 'hr.employees.review_team'], 'feature' => 'employees'];
    $files = ['hr.directory.view', 'hr.employees.view', 'hr.employees.manage', 'hr.employees.review_team', 'hr.company_docs.view', 'hr.company_docs.manage'];
    $mod = ['hr.employees.manage', 'hr.employees.review_team', 'hr.company_docs.manage'];
    $r->get('/hr/processes', [ProcessController::class, 'index'], ['hr.employees.manage', 'hr.employees.review_team', 'hr.employees.view']);
    $r->get('/hr/processes/{id}', [ProcessController::class, 'show'], $proc);
    $r->post('/hr/employees/{id}/process/{kind}', [ProcessController::class, 'start'], 'hr.employees.manage');
    $r->post('/hr/processes/{id}/status', [ProcessController::class, 'transition'], 'hr.employees.manage');
    $r->post('/hr/processes/{id}/remove', [ProcessController::class, 'remove'], 'hr.employees.manage');
    $r->post('/hr/processes/{id}/exit', [ProcessController::class, 'updateExit'], 'hr.employees.manage');
    $r->post('/hr/processes/{id}/tasks', [ProcessController::class, 'addTask'], 'hr.employees.manage');
    $r->post('/hr/process-tasks/{id}', [ProcessController::class, 'updateTask'], 'hr.employees.manage');
    $r->post('/hr/process-tasks/{id}/delete', [ProcessController::class, 'destroyTask'], 'hr.employees.manage');
    $r->post('/hr/process-tasks/{id}/upload', [ProcessController::class, 'upload'], $proc + ['throttle' => [30, 300]]);
    $r->post('/hr/process-tasks/{id}/ack', [ProcessController::class, 'acknowledge'], $proc);
    $r->post('/hr/process-tasks/{id}/toggle', [ProcessController::class, 'toggle'], $proc);
    $r->post('/hr/process-tasks/{id}/skip', [ProcessController::class, 'skip'], 'hr.employees.manage');
    $r->post('/hr/uploads/{id}/review', [ProcessController::class, 'review'], $mod);
    $r->post('/hr/uploads/{id}/delete', [ProcessController::class, 'deleteUpload'], $files);
    $r->post('/hr/uploads/{id}/delete-request', [ProcessController::class, 'requestDeletion'], ['perm' => $files, 'throttle' => [20, 300]]);
    $r->post('/hr/delete-requests/{id}/decide', [ProcessController::class, 'decide'], $mod);
    $r->post('/hr/documents/{id}/contact', [CompanyDocController::class, 'contact'], ['perm' => 'hr.company_docs.view', 'throttle' => [10, 300]]);
    $r->get('/hr/process-templates', [ProcessTemplateController::class, 'index'], 'hr.employees.manage');
    $r->post('/hr/process-templates', [ProcessTemplateController::class, 'store'], 'hr.employees.manage');
    $r->post('/hr/process-templates/{id}', [ProcessTemplateController::class, 'update'], 'hr.employees.manage');
    $r->post('/hr/process-templates/{id}/delete', [ProcessTemplateController::class, 'destroy'], 'hr.employees.manage');
    $r->post('/hr/process-templates/{id}/tasks', [ProcessTemplateController::class, 'storeTask'], 'hr.employees.manage');
    $r->post('/hr/template-tasks/{id}', [ProcessTemplateController::class, 'updateTask'], 'hr.employees.manage');
    $r->post('/hr/template-tasks/{id}/delete', [ProcessTemplateController::class, 'destroyTask'], 'hr.employees.manage');
    $r->post('/hr/template-tasks/{id}/move', [ProcessTemplateController::class, 'moveTask'], 'hr.employees.manage'); },
  'widgets' => [
    ['zone' => 'main', 'order' => 12, 'perm' => ['hr.directory.view', 'hr.employees.view', 'hr.leave.request'], 'feature' => 'employees', 'render' => static function (array $u): string|array {
      $procs = ProcessService::openFor((int) $u['id']);
      if (!$procs) { return ''; }
      $today = date('Y-m-d'); $late = array_filter(array_merge(...array_column($procs, 'mine')), static fn ($t) => $t['due_date'] && $t['due_date'] < $today && $t['status'] !== 'submitted');
      return ['html' => View::partial('hr::widgets/my_process', ['procs' => $procs]), 'attention' => attention(count($late), 'Joining or exit task overdue', 'Joining or exit tasks overdue', '/hr/processes/'.$procs[0]['id'], 'flag', $late ? (string) reset($late)['title'] : '', true)]; }],
    ['zone' => 'side', 'order' => 22, 'perm' => ['hr.employees.manage', 'hr.employees.review_team'], 'feature' => 'employees', 'render' => static function (array $u): string|array {
      $c = ProcessService::reviewCounts();
      return array_sum($c) ? ['html' => View::partial('hr::widgets/process_review', ['c' => $c]), 'attention' => [...attention($c['due'], 'Onboarding or exit task due', 'Onboarding or exit tasks due', '/hr/processes?view=due', 'flag', 'Due today or overdue', true), ...attention($c['review'], 'Employee file to review', 'Employee files to review', '/hr/processes?view=review', 'file-text'), ...attention($c['requests'], 'Deletion request to decide', 'Deletion requests to decide', '/hr/processes?view=requests', 'trash')]] : ''; }],
    ['zone' => 'kpis', 'order' => 40, 'perm' => 'hr.leave.request', 'feature' => 'leave', 'render' => static function (array $u): string {
      $b = array_filter(LeaveService::balances((int) $u['id'], (int) date('Y')), static fn ($r) => (int) $r['paid'] === 1);
      $avail = array_sum(array_map(static fn ($r) => max(0, (float) $r['available']), $b));
      $alloc = array_sum(array_column($b, 'allocated'));
      return View::partial('hr::widgets/balance_tile', ['avail' => $avail, 'alloc' => (float) $alloc]); }],
    ['zone' => 'main', 'order' => 10, 'perm' => 'hr.leave.approve', 'feature' => 'leave', 'render' => static function (array $u): array {
      [$w, $p] = HrAccess::reviewScope();
      $sql = "SELECT lr.id, lr.start_date, lr.end_date, lr.days, lr.half_day, lr.created_at, lr.cancel_requested_at, lr.status, u.name, u.avatar, u.designation, u.department, t.name AS type_name, t.color FROM leave_requests lr JOIN users u ON u.id=lr.user_id JOIN leave_types t ON t.id=lr.leave_type_id WHERE (lr.status='pending' OR (lr.status='approved' AND lr.cancel_requested_at IS NOT NULL)) AND $w";
      $c = DB::first("SELECT SUM(lr.status='pending') AS pending, SUM(lr.status='approved' AND lr.cancel_requested_at IS NOT NULL) AS cxl FROM leave_requests lr JOIN users u ON u.id=lr.user_id WHERE (lr.status='pending' OR lr.cancel_requested_at IS NOT NULL) AND $w", $p);
      $count = (int) ($c['pending'] ?? 0); $cxl = (int) ($c['cxl'] ?? 0);
      $rows = $count + $cxl ? DB::all($sql.' ORDER BY lr.status=\'pending\' DESC, lr.start_date LIMIT 5', $p) : [];
      return ['html' => View::partial('hr::widgets/approvals', ['count' => $count, 'cxl' => $cxl, 'rows' => $rows]), 'order' => $rows ? 10 : 90,
        'attention' => [...attention($count, 'Leave request to decide', 'Leave requests to decide', '/hr/leave/approvals', 'umbrella', $count ? 'First one starts '.fdate($rows[0]['start_date']) : '', $count && $rows[0]['start_date'] <= date('Y-m-d', strtotime('+2 days'))), ...attention($cxl, 'Leave cancellation to decide', 'Leave cancellations to decide', '/hr/leave/approvals?status=cancel', 'umbrella')]]; }],
    ['zone' => 'side', 'order' => 45, 'perm' => ['hr.directory.view', 'hr.leave.request'], 'feature' => 'leave', 'render' => static function (array $u): string {
      $today = date('Y-m-d');
      return View::partial('hr::widgets/out_today', ['out' => LeaveService::onLeaveOn($today, 6), 'types' => Gate::any(['hr.leave.approve', 'hr.employees.view'], $u), 'holidays' => DB::all('SELECT holiday_date, name, optional FROM holidays WHERE holiday_date>=? ORDER BY holiday_date LIMIT 4', [$today])]); }],
  ],
  'search' => static function (string $q, array $u): array {
    $found = [];
    if (feature_on('company_docs') && Gate::allows('hr.company_docs.view', $u)) { foreach (DB::all("SELECT id, title, category, source FROM company_documents WHERE status='published' AND (title LIKE ? OR description LIKE ? OR body_text LIKE ?) ORDER BY title LIKE ? DESC, title LIMIT 5", array_fill(0, 4, DB::like($q))) as $d) { $found['Company documents'][] = ['title' => $d['title'], 'meta' => CompanyDocController::CATS[$d['category']][0] ?? 'Document', 'icon' => 'book', 'url' => $d['source'] === 'written' ? '/hr/documents/'.$d['id'] : '/hr/documents#doc-'.$d['id']]; } }
    $full = Gate::allows('hr.employees.view', $u);
    if (!$full && !Gate::allows('hr.directory.view', $u)) { return $found; }
    $like = DB::like($q);
    $rows = DB::all('SELECT id, name, email, designation, department, employee_code, status FROM users WHERE (name LIKE ? OR email LIKE ? OR employee_code LIKE ?)'.($full ? '' : " AND status='active'").' ORDER BY status=\'active\' DESC, name LIMIT 8', [$like, $like, $like]);
    $out = [];
    foreach ($rows as $r) {
      $own = (int) $r['id'] === (int) $u['id'];
      $meta = implode(' · ', array_filter($full ? [$r['employee_code'], $r['designation'], $r['department'], $r['status'] !== 'active' ? ucfirst($r['status']) : null] : [$r['designation'], $r['department'], $r['email']]));
      $out[] = ['title' => $r['name'], 'meta' => $meta, 'icon' => 'id-card', 'url' => $full || $own ? '/hr/employees/'.$r['id'] : '/hr/employees?q='.rawurlencode($r['name'])]; }
    return ($out ? ['Employees' => $out] : []) + $found; },
  'cron' => [
    'hr_process_reminders' => ['feature' => 'employees', 'daily' => '09:10', 'run' => [ProcessService::class, 'reminders']],
    'hr_exit_deactivate' => ['feature' => 'employees', 'daily' => '23:50', 'run' => [ProcessService::class, 'autoDeactivate']],
    'leave_year_rollover' => ['feature' => 'leave', 'monthly' => '1 00:20', 'run' => [LeaveService::class, 'yearRollover']],
    'leave_accrual' => ['feature' => 'leave', 'daily' => '00:35', 'run' => [LeaveService::class, 'accrualCron']],
    'leave_extra_hours' => ['feature' => 'leave', 'daily' => '01:25', 'run' => [LeaveService::class, 'extraHoursCron']],
    'leave_worked' => ['feature' => 'leave', 'every' => 15, 'run' => [Modules\Hr\Services\LeaveChanges::class, 'discardWorkedCron']],
    'leave_settle' => ['feature' => 'leave', 'daily' => '01:35', 'run' => [LeaveService::class, 'settleCron']],
    'leave_pending_reminders' => ['feature' => 'leave', 'daily' => '09:20', 'run' => [Modules\Hr\Services\LeaveChanges::class, 'remindPending']],
    'company_doc_writer' => ['feature' => 'company_docs', 'every' => 1, 'run' => [DocWriter::class, 'cron']],
    'holidays_next_year' => ['feature' => 'leave', 'daily' => '01:15', 'run' => [Modules\Hr\Services\HolidayService::class, 'cronNextYear']],
  ],
  'file_access' => [
    'employee' => static fn (array $user, int $entityId, array $file, string $mode = 'view'): bool => $mode === 'delete' ? Gate::allows('hr.documents.manage', $user) : HrAccess::canViewDocuments($entityId, $user),
    'company_doc' => static fn (array $user, int $entityId, array $file, string $mode = 'view'): bool => CompanyDocs::fileVisible($entityId, $file, $user, $mode),
    'hr_upload' => static fn (array $user, int $entityId, array $file, string $mode = 'view'): bool => $mode !== 'delete' && ProcessService::canViewUpload($entityId, $user),
  ],
];
