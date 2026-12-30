<?php
use Modules\Crm\Controllers\{ClientController, ClientPortalController, ClientRequestController, JourneyController, ProjectLogController, QuotationController, InvoiceController, ReportController};
use Modules\Crm\Services\{ClientAccess, ClientRequests, Hooks, Portal};

return [
  'key' => 'crm', 'name' => 'Client Management', 'icon' => 'briefcase', 'order' => 10, 'version' => '1.0.0',
  'description' => 'Client profiles, contacts, client journey, documents, quotations, invoices, payments and financial reports.',
  'permissions' => [
    'crm.clients.view' => ['label' => 'View assigned clients', 'roles' => ['manager']],
    'crm.clients.view_all' => ['label' => 'View all clients (not only assigned)', 'roles' => []],
    'crm.clients.manage' => ['label' => 'Create & edit clients, contacts, journey', 'roles' => ['manager']],
    'crm.clients.delete' => ['label' => 'Delete clients', 'roles' => []],
    'crm.documents.manage' => ['label' => 'Upload & delete client documents', 'roles' => ['manager']],
    'crm.quotations.view' => ['label' => 'View quotations', 'roles' => ['manager']],
    'crm.quotations.manage' => ['label' => 'Create & edit quotations', 'roles' => ['manager']],
    'crm.finance.view' => ['label' => 'View invoices & payments', 'roles' => ['manager']],
    'crm.finance.manage' => ['label' => 'Create invoices & record payments', 'roles' => ['manager']],
    'crm.reports.view' => ['label' => 'View client & project financial reports', 'roles' => ['manager']],
  ],
  'nav' => [
    ['label' => 'Clients', 'icon' => 'briefcase', 'color' => '#FE8A29', 'url' => '/clients', 'perm' => 'crm.clients.view', 'section' => 'clients', 'order' => 1],
    ['label' => 'Client requests', 'icon' => 'message', 'color' => '#0966F4', 'url' => '/client-requests', 'perm' => ClientRequests::PERMS, 'feature' => 'client_links', 'section' => 'clients', 'order' => 1, 'badge' => static fn (): int => ClientRequests::waiting(user())],
    ['label' => 'Quotations', 'icon' => 'file-text', 'color' => '#FE8A29', 'url' => '/quotations', 'perm' => 'crm.quotations.view', 'section' => 'clients', 'order' => 2],
    ['label' => 'Invoices', 'icon' => 'receipt', 'color' => '#12B5A0', 'url' => '/invoices', 'perm' => 'crm.finance.view', 'section' => 'clients', 'order' => 3],
    ['label' => 'Financial Reports', 'icon' => 'chart', 'color' => '#0966F4', 'url' => '/crm/reports', 'perm' => 'crm.reports.view', 'feature' => 'invoices', 'section' => 'clients', 'order' => 4],
  ],
  'routes' => function (Core\Router $r): void {
    $v = 'crm.clients.view'; $m = 'crm.clients.manage'; $fv = 'crm.finance.view'; $fm = 'crm.finance.manage';
    $r->get('/clients', [ClientController::class, 'index'], $v);
    $r->get('/clients/create', [ClientController::class, 'create'], $m);
    $r->post('/clients', [ClientController::class, 'store'], $m);
    $r->get('/clients/{id}', [ClientController::class, 'show'], $v);
    $r->get('/clients/{id}/edit', [ClientController::class, 'edit'], $m);
    $r->post('/clients/{id}', [ClientController::class, 'update'], $m);
    $r->post('/clients/{id}/status', [ClientController::class, 'status'], $m);
    $r->post('/clients/{id}/logo', [ClientController::class, 'logo'], ['perm' => $m, 'throttle' => [20, 300]]);
    $r->post('/clients/{id}/delete', [ClientController::class, 'destroy'], 'crm.clients.delete');
    $r->post('/clients/{id}/contacts', [JourneyController::class, 'saveContact'], $m);
    $r->post('/clients/{id}/contacts/{contact_id}', [JourneyController::class, 'saveContact'], $m);
    $r->post('/clients/{id}/contacts/{contact_id}/delete', [JourneyController::class, 'deleteContact'], $m);
    $r->post('/clients/{id}/activities', [JourneyController::class, 'saveActivity'], $m);
    $r->post('/clients/{id}/activities/{activity_id}', [JourneyController::class, 'saveActivity'], $m);
    $r->post('/clients/{id}/activities/{activity_id}/delete', [JourneyController::class, 'deleteActivity'], $m);
    $r->post('/clients/{id}/activities/{activity_id}/done', [JourneyController::class, 'followUpDone'], $m);
    $r->post('/clients/{id}/documents', [JourneyController::class, 'upload'], 'crm.documents.manage');
    /* Private client link: the page of the client (no login, the secret is the key; see ClientPortalController) and its requests for the team */
    $r->post('/clients/{id}/link', [ClientRequestController::class, 'renew'], ['perm' => $m, 'feature' => 'client_links']);
    $r->post('/clients/{id}/link/switch', [ClientRequestController::class, 'toggle'], ['perm' => $m, 'feature' => 'client_links']);
    $cr = ['perm' => ClientRequests::PERMS, 'feature' => 'client_links'];
    $r->get('/client-requests', [ClientRequestController::class, 'index'], $cr);
    $r->post('/client-requests/{id}/task', [ClientRequestController::class, 'task'], ['perm' => 'projects.tasks.manage', 'feature' => 'client_links']);
    $r->post('/client-requests/{id}/decline', [ClientRequestController::class, 'decline'], $cr);
    $r->post('/client-requests/{id}/done', [ClientRequestController::class, 'done'], $cr);
    $pub = ['auth' => false, 'csrf' => false];
    $r->get('/c/{secret}', [ClientPortalController::class, 'show'], $pub);
    $r->post('/c/{secret}', [ClientPortalController::class, 'submit'], $pub);
    $r->get('/c/{secret}/folders/{folder_id}', [ClientPortalController::class, 'folder'], $pub);
    $r->get('/c/{secret}/files/{file_id}', [ClientPortalController::class, 'file'], $pub);
    $r->post('/c/{secret}/requests', [ClientPortalController::class, 'start'], $pub);
    $r->post('/c/{secret}/requests/{id}/files', [ClientPortalController::class, 'upload'], $pub);
    $r->post('/c/{secret}/requests/{id}/send', [ClientPortalController::class, 'send'], $pub);
    /* Client log written from the project page (also for internal projects without a client); needs the projects feature too. */
    $pl = ['perm' => $m, 'feature' => 'projects'];
    $r->post('/projects/{id}/activities', [ProjectLogController::class, 'save'], $pl);
    $r->post('/projects/{id}/activities/{activity_id}', [ProjectLogController::class, 'save'], $pl);
    $r->post('/projects/{id}/activities/{activity_id}/delete', [ProjectLogController::class, 'delete'], $pl);
    $r->post('/projects/{id}/activities/{activity_id}/done', [ProjectLogController::class, 'done'], $pl);
    $r->get('/quotations', [QuotationController::class, 'index'], 'crm.quotations.view');
    $r->get('/quotations/create', [QuotationController::class, 'create'], 'crm.quotations.manage');
    $r->post('/quotations', [QuotationController::class, 'store'], 'crm.quotations.manage');
    $r->get('/quotations/{id}', [QuotationController::class, 'show'], 'crm.quotations.view');
    $r->get('/quotations/{id}/edit', [QuotationController::class, 'edit'], 'crm.quotations.manage');
    $r->get('/quotations/{id}/pdf', [QuotationController::class, 'pdf'], 'crm.quotations.view');
    $r->post('/quotations/{id}', [QuotationController::class, 'update'], 'crm.quotations.manage');
    $r->post('/quotations/{id}/status', [QuotationController::class, 'status'], 'crm.quotations.manage');
    $r->post('/quotations/{id}/convert', [QuotationController::class, 'convert'], 'crm.quotations.manage');
    $r->post('/quotations/{id}/delete', [QuotationController::class, 'destroy'], 'crm.quotations.manage');
    $r->get('/invoices', [InvoiceController::class, 'index'], $fv);
    $r->get('/invoices/create', [InvoiceController::class, 'create'], $fm);
    $r->post('/invoices', [InvoiceController::class, 'store'], $fm);
    $r->get('/invoices/{id}', [InvoiceController::class, 'show'], $fv);
    $r->get('/invoices/{id}/edit', [InvoiceController::class, 'edit'], $fm);
    $r->get('/invoices/{id}/pdf', [InvoiceController::class, 'pdf'], $fv);
    $r->post('/invoices/{id}', [InvoiceController::class, 'update'], $fm);
    $r->post('/invoices/{id}/send', [InvoiceController::class, 'markSent'], $fm);
    $r->post('/invoices/{id}/cancel', [InvoiceController::class, 'cancel'], $fm);
    $r->post('/invoices/{id}/delete', [InvoiceController::class, 'destroy'], $fm);
    $r->post('/invoices/{id}/email', [InvoiceController::class, 'email'], ['perm' => $fm, 'throttle' => [10, 300]]);
    $r->post('/invoices/{id}/payments', [InvoiceController::class, 'recordPayment'], $fm);
    $r->post('/invoices/{id}/payments/{payment_id}/delete', [InvoiceController::class, 'deletePayment'], $fm);
    // Signed, read-only PDF link e-mailed to the client (no login); the HMAC token is the authorisation.
    $r->get('/shared/invoice/{id}/{token}', [InvoiceController::class, 'sharedPdf'], ['auth' => false, 'throttle' => [30, 300]]);
    /* Financial reports are built from invoices and payments: they need the invoices feature too. */
    $r->get('/crm/reports', [ReportController::class, 'index'], ['perm' => 'crm.reports.view', 'feature' => 'invoices']);
    $r->get('/crm/reports/outstanding.csv', [ReportController::class, 'outstandingCsv'], ['perm' => 'crm.reports.view', 'feature' => 'invoices']);
  },
  'widgets' => [
    ['zone' => 'side', 'order' => 5, 'perm' => ClientRequests::PERMS, 'feature' => 'client_links', 'render' => static fn (array $u): array => ['html' => '', 'attention' => attention(ClientRequests::waiting($u), 'New client request', 'New client requests', '/client-requests', 'message', 'Make a task or answer')]],
    ['zone' => 'kpis', 'order' => 31, 'perm' => 'crm.clients.view', 'feature' => 'clients', 'render' => fn (array $u): string => Hooks::activeClientsTile($u)],
    ['zone' => 'kpis', 'order' => 10, 'perm' => 'crm.finance.view', 'feature' => 'invoices', 'render' => fn (array $u): string => Hooks::outstandingTile($u)],
    ['zone' => 'main', 'order' => 20, 'perm' => 'crm.clients.view', 'feature' => 'clients', 'render' => fn (array $u): array => Hooks::followUpsWidget($u)],
    ['zone' => 'side', 'order' => 20, 'perm' => 'crm.finance.view', 'feature' => 'invoices', 'render' => fn (array $u): array => Hooks::overdueWidget($u)],
    ['zone' => 'side', 'order' => 32, 'perm' => 'crm.quotations.view', 'feature' => 'quotations', 'render' => fn (array $u): string|array => Hooks::quotationsWidget($u)],
  ],
  'search' => fn (string $q, array $u): array => Hooks::search($q, $u),
  'cron' => [
    'client_requests_finish' => ['feature' => 'client_links', 'every' => 15, 'run' => [Portal::class, 'finishOpen']],
    'mark_overdue' => ['feature' => 'invoices', 'daily' => '00:20', 'run' => fn (): string => Hooks::markOverdue()],
    'payment_reminders' => ['feature' => ['invoices', 'clients'], 'daily' => '09:10', 'run' => fn (): string => Hooks::reminders()],
  ],
  'file_access' => [
    /* sent by a client without a project: whoever sees the request */
    'client_request' => static fn (array $u, int $id, array $file, string $mode = 'view'): bool => feature_on('client_links') && ($q = ClientRequests::find($u, $id)) && ($mode !== 'delete' || ClientRequests::canAnswer($u, $q)),
    'client' => fn (array $u, int $id, array $file, string $mode = 'view'): bool => ClientAccess::canSee($u, $id) && Core\Gate::allows($mode === 'delete' ? 'crm.documents.manage' : 'crm.clients.view', $u),
  ],
];
