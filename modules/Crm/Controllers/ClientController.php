<?php
namespace Modules\Crm\Controllers;
use Core\{Audit, DB, Response, Storage, ValidationException};
use Modules\Crm\Services\{ClientAccess, ClientLink, ClientRequests, Clients, Finance, Journey};
use Modules\Projects\Services\ProjectAccess as PA;

/** Clients: list with KPIs & filters, create/edit (managers, tags), profile with journey/documents/finance, delete. */
final class ClientController extends CrmController {
  public const STATUSES = ['lead' => 'Lead', 'active' => 'Active', 'on_hold' => 'On hold', 'inactive' => 'Inactive'];

  public function index(): Response {
    $q = mb_substr($this->request->str('q'), 0, 100); $status = $this->request->str('status'); $tag = $this->request->int('tag'); $mgr = $this->request->int('manager');
    $view = ui_pref('clients', 'view', ['table', 'cards'], 'table');
    $sort = $this->request->str('sort');
    /* one tab per status, Active first (the default); ?status= from older links opens that tab */
    $tab = $this->request->str('tab') ?: $status;
    if (!isset(self::STATUSES[$tab])) { $tab = 'active'; }
    [$w, $p] = $this->scope();
    $sql = "SELECT c.id, c.name, c.company, c.logo, c.email, c.phone, c.whatsapp, c.industry, c.status, c.city, c.country, c.created_at FROM clients c WHERE $w AND c.status=?";
    $p[] = $tab;
    if ($q !== '') { $sql .= ' AND (c.name LIKE ? OR c.company LIKE ? OR c.email LIKE ? OR c.phone LIKE ?)'; array_push($p, DB::like($q), DB::like($q), DB::like($q), DB::like($q)); }
    if ($tag) { $sql .= ' AND EXISTS (SELECT 1 FROM client_tags ct WHERE ct.client_id=c.id AND ct.tag_id=?)'; $p[] = $tag; }
    if ($mgr) { $sql .= ' AND EXISTS (SELECT 1 FROM client_managers cmf WHERE cmf.client_id=c.id AND cmf.user_id=?)'; $p[] = $mgr; }
    $order = match ($sort) { 'name' => 'COALESCE(NULLIF(c.company,\'\'), c.name)', 'oldest' => 'c.id', default => 'c.id DESC' };
    $page = DB::paginate($sql.' ORDER BY '.$order, $p, per_page($view === 'cards' ? 18 : 20, 'clients'));
    $ids = array_map(static fn ($r) => (int) $r['id'], $page['items']);
    $tags = $managers = $due = [];
    if ($ids) {
      foreach (DB::all('SELECT ct.client_id, t.id, t.name, t.color FROM client_tags ct JOIN tags t ON t.id=ct.tag_id WHERE ct.client_id IN '.DB::in($ids).' ORDER BY t.name', $ids) as $r) { $tags[$r['client_id']][] = $r; }
      foreach (DB::all('SELECT cm.client_id, u.id, u.name, u.avatar FROM client_managers cm JOIN users u ON u.id=cm.user_id WHERE cm.client_id IN '.DB::in($ids).' ORDER BY u.name', $ids) as $r) { $managers[$r['client_id']][] = $r; }
      if ($this->can('crm.finance.view')) { $due = DB::pairs('SELECT client_id, SUM(total-amount_paid) FROM invoices WHERE client_id IN '.DB::in($ids).' AND status IN '.Finance::OPEN.' GROUP BY client_id', $ids); } }
    [$w2, $p2] = $this->scope();
    $k = DB::first("SELECT COUNT(*) AS total, COALESCE(SUM(c.status='active'),0) AS active, COALESCE(SUM(c.status='lead'),0) AS leads, COALESCE(SUM(c.status='on_hold'),0) AS on_hold, COALESCE(SUM(c.status='inactive'),0) AS inactive FROM clients c WHERE $w2", $p2);
    if ($this->can('crm.finance.view')) {
      [$w3, $p3] = $this->scope('i.client_id');
      $k['outstanding'] = (float) DB::value('SELECT COALESCE(SUM(i.total-i.amount_paid),0) FROM invoices i WHERE i.status IN '.Finance::OPEN." AND $w3", $p3);
      [$w4, $p4] = $this->scope('py.client_id');
      $k['collected'] = (float) DB::value("SELECT COALESCE(SUM(py.amount),0) FROM payments py WHERE py.paid_on>=? AND $w4", [date('Y-m-01'), ...$p4]); }
    return $this->view('crm::clients/index', ['title' => 'Clients', 'p' => $page, 'tags' => $tags, 'managers' => $managers, 'due' => $due, 'k' => $k, 'view' => $view, 'tab' => $tab, 'open' => $this->openProjects($ids),
      'tagOptions' => DB::pairs('SELECT t.id, t.name FROM tags t WHERE EXISTS (SELECT 1 FROM client_tags ct WHERE ct.tag_id=t.id) ORDER BY t.name'), 'managerOptions' => Clients::managerCandidates(), 'styles' => ['css/crm.css'], 'scripts' => ['js/crm.js']]); }

  public function create(): Response {
    $c = ['id' => null, 'status' => 'lead', 'country' => '', 'currency' => setting('general.currency_code', 'INR')];
    return $this->view('crm::clients/form', ['title' => 'New client', 'c' => $c, 'tagStr' => '', 'selected' => [$this->uid()], 'candidates' => Clients::managerCandidates(), 'styles' => ['css/crm.css'], 'scripts' => ['js/crm.js']]); }

  public function edit(int $id): Response {
    $c = $this->client($id);
    $tagStr = implode(', ', DB::column('SELECT t.name FROM client_tags ct JOIN tags t ON t.id=ct.tag_id WHERE ct.client_id=? ORDER BY t.name', [$id]));
    $sel = array_map('intval', DB::column('SELECT user_id FROM client_managers WHERE client_id=?', [$id]));
    return $this->view('crm::clients/form', ['title' => 'Edit '.$c['name'], 'c' => $c, 'tagStr' => $tagStr, 'selected' => $sel, 'candidates' => Clients::managerCandidates(), 'styles' => ['css/crm.css'], 'scripts' => ['js/crm.js']]); }

  public function store(): Response {
    $id = Clients::create($this->user(), $this->request->all());
    $this->flash('Client created.');
    return $this->redirect('/clients/'.$id); }

  public function update(int $id): Response {
    Clients::update($this->user(), $this->client($id), $this->request->all());
    $this->flash('Client updated.');
    return $this->redirect('/clients/'.$id); }

  public function destroy(int $id): Response {
    $c = $this->client($id);
    if (DB::value('SELECT 1 FROM invoices WHERE client_id=? LIMIT 1', [$id])) { $this->flash('This client has invoices and cannot be deleted. Mark the client inactive instead.', 'error'); return $this->redirect('/clients/'.$id); }
    $files = DB::column("SELECT id FROM files WHERE module='crm' AND ((entity_type='client' AND entity_id=?) OR (entity_type='client_request' AND entity_id IN (SELECT id FROM client_requests WHERE client_id=?)))", [$id, $id]);
    $logo = $c['logo'] ?? null;
    DB::transaction(static function () use ($id) {
      DB::delete('quotations', 'client_id=?', [$id]);
      DB::delete('clients', 'id=?', [$id]); });
    foreach ($files as $f) { Storage::remove((int) $f); }
    if ($logo) { @unlink(Storage::path($logo)); }
    ClientAccess::flush();
    Audit::log('crm.client.delete', 'client', $id, ['name' => $c['name'], 'company' => $c['company']]);
    $this->flash('Client deleted.');
    return $this->redirect('/clients'); }

  /** Upload, replace or remove the client's logo or photo. */
  public function logo(int $id): Response {
    $c = $this->client($id);
    $old = $c['logo'] ?? null;
    if ($this->request->str('remove') === '1') { $path = null; }
    else { $f = $this->request->file('photo') ?? throw new ValidationException(['photo' => 'Choose an image.']); $path = Storage::avatar($f); }
    DB::update('clients', ['logo' => $path, 'updated_at' => $this->now()], 'id=?', [$id]);
    if ($old && $old !== $path) { @unlink(Storage::path($old)); }
    Audit::log('crm.client.logo', 'client', $id, ['removed' => $path === null]);
    $this->flash($path ? 'Logo updated.' : 'Logo removed.');
    return $this->redirect('/clients/'.$id); }

  /** Quick status change from the profile header or the list; projects of an inactive client are inactive too (derived, see ProjectService::activeSql). */
  public function status(int $id): Response {
    $c = $this->client($id);
    $to = $this->request->str('status');
    if (!isset(self::STATUSES[$to])) { throw new ValidationException(['status' => 'Choose a valid status.']); }
    $ret = $this->request->str('return');
    $back = preg_match('#^/clients(?:[/?][^\s]*)?$#', $ret) && !str_contains($ret, '//') ? $ret : '/clients/'.$id;
    if ($to === $c['status']) { return $this->redirect($back); }
    DB::update('clients', ['status' => $to, 'updated_at' => $this->now()], 'id=?', [$id]);
    $n = in_array('inactive', [$to, $c['status']], true) ? ($this->openProjects([$id])[$id] ?? 0) : 0;
    Audit::log('crm.client.status', 'client', $id, ['before' => $c['status'], 'after' => $to] + ($n ? ['projects' => $n] : []));
    $pl = $n === 1 ? '1 project is' : $n.' projects are';
    $this->flash(($c['company'] ?: $c['name']).' is now '.self::STATUSES[$to].'.'.($n ? ' '.$pl.($to === 'inactive' ? ' inactive too.' : ' active again.') : ''));
    return $this->redirect($back); }

  /** Projects that follow the client's active/inactive state (projects feature on): [client_id => n]. */
  private function openProjects(array $ids): array { return feature_on('projects') && class_exists(\Modules\Projects\Services\ProjectService::class) ? \Modules\Projects\Services\ProjectService::openForClients($ids) : []; }

  public function show(int $id): Response {
    $c = $this->client($id);
    // Quotations and invoices are separate features: each part of the Finance tab follows its own permission.
    $fin = $this->can('crm.finance.view'); $qv = $this->can('crm.quotations.view');
    $projOn = feature_on('projects');
    $mt = feature_on('meetings') && $this->can('meetings.use');
    $data = ['title' => $c['company'] ?: $c['name'], 'c' => $c, 'fin' => $fin, 'qv' => $qv, 'projOn' => $projOn, 'styles' => ['css/crm.css', ...($mt ? ['css/meetings.css'] : [])], 'scripts' => ['js/crm.js', ...($projOn ? ['js/projects.js'] : []), ...($mt ? ['js/meetings.js'] : [])]];
    $data['tags'] = DB::all('SELECT t.id, t.name, t.color FROM client_tags ct JOIN tags t ON t.id=ct.tag_id WHERE ct.client_id=? ORDER BY t.name', [$id]);
    $data['managers'] = DB::all('SELECT u.id, u.name, u.avatar, u.email, u.designation FROM client_managers cm JOIN users u ON u.id=cm.user_id WHERE cm.client_id=? ORDER BY u.name', [$id]);
    $data['contacts'] = DB::all('SELECT * FROM client_contacts WHERE client_id=? ORDER BY is_primary DESC, name', [$id]);
    [$pw, $pp] = $projOn ? PA::clientScope($this->user(), 'id') : ['1=1', []];
    $data['projects'] = $projOn ? DB::all("SELECT id, name, code, status, progress, deadline, budget, service_id FROM projects WHERE client_id=? AND $pw ORDER BY FIELD(status,'active','on_hold','inactive','completed'), id DESC LIMIT 50", [$id, ...$pp]) : [];
    $data += Journey::clientData($id, $data['projects'], $projOn, $this->request, $this->user());
    $data['followUps'] = DB::all('SELECT id, title, follow_up_at, type FROM client_activities WHERE client_id=? AND follow_up_at IS NOT NULL AND follow_up_done=0 ORDER BY follow_up_at LIMIT 10', [$id]);
    $data['docs'] = DB::all("SELECT f.id, f.original_name, f.mime, f.size, f.created_at, u.name AS uploader FROM files f LEFT JOIN users u ON u.id=f.uploaded_by WHERE f.module='crm' AND f.entity_type='client' AND f.entity_id=? ORDER BY f.id DESC", [$id]);
    if (ClientLink::on()) {
      $data['styles'][] = 'css/files.css'; $data['scripts'][] = 'js/files.js';
      $data['requests'] = ClientRequests::page($this->user(), ['client' => $id, 'recent' => true], 3);
      if ($this->can('crm.clients.manage')) { try { $data['link'] = ClientLink::get($id, $this->uid()); } catch (\RuntimeException) { $data['link'] = ['url' => null, 'enabled' => false, 'created_at' => null]; } } } /* no sodium on the server: the card says so */
    $data['sum'] = ['invoiced' => 0, 'paid' => 0, 'outstanding' => 0, 'overdue' => 0];
    $data['quotes'] = $data['invoices'] = $data['payments'] = [];
    if ($qv) { $data['quotes'] = DB::all('SELECT id, number, title, issue_date, valid_until, status, total, invoice_id FROM quotations WHERE client_id=? ORDER BY id DESC LIMIT 50', [$id]); }
    if ($fin) {
      $data['sum'] = DB::first("SELECT COALESCE(SUM(CASE WHEN status NOT IN ('draft','cancelled') THEN total END),0) AS invoiced, COALESCE(SUM(CASE WHEN status<>'cancelled' THEN amount_paid END),0) AS paid, COALESCE(SUM(CASE WHEN status IN ".Finance::OPEN." THEN total-amount_paid END),0) AS outstanding, COALESCE(SUM(status='overdue'),0) AS overdue FROM invoices WHERE client_id=?", [$id]);
      $data['invoices'] = DB::all('SELECT id, number, title, issue_date, due_date, status, total, amount_paid FROM invoices WHERE client_id=? ORDER BY id DESC LIMIT 50', [$id]);
      $data['payments'] = DB::all('SELECT py.*, i.number FROM payments py JOIN invoices i ON i.id=py.invoice_id WHERE py.client_id=? ORDER BY py.paid_on DESC, py.id DESC LIMIT 50', [$id]); }
    $data['projectOptions'] = array_column($data['projects'], 'name', 'id');
    /* Create projects from services for this client (Projects module): active services, those with an open project marked done */
    $data['np'] = $projOn && $c['status'] !== 'inactive' && $this->can('projects.manage') && class_exists(\Modules\Projects\Services\ServiceCatalog::class) ? \Modules\Projects\Services\ServiceCatalog::newProject(null, ['id' => $id, 'name' => $c['name'], 'label' => $c['name'].($c['company'] ? ', '.$c['company'] : '')]) : null;
    $data['open'] = count(array_filter($data['projects'], static fn ($r) => !in_array($r['status'], ['completed', 'inactive'], true)));
    return $this->view('crm::clients/show', $data); } }
